<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionLog;
use App\Models\LandfillDelivery;
use App\Models\Truck;
use App\Services\CollectionDssSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LandfillDeliveryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = LandfillDelivery::with([
            'truck:id,truck_number,plate_number,driver_id',
            'driver:id,name,employee_code',
            'route:id,route_name,collection_date,status',
            'barangay:id,name,code',
            'recorder:id,name',
        ])->orderByDesc('delivery_date')->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('delivery_date', '>=', $request->query('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('delivery_date', '<=', $request->query('date_to'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('truck_id')) {
            $query->where('truck_id', (int) $request->query('truck_id'));
        }

        $items = $query->paginate((int) $request->query('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'truck_id' => 'nullable|exists:trucks,id',
            'driver_id' => 'nullable|exists:users,id',
            'collection_route_id' => 'nullable|exists:collection_routes,id',
            'barangay_id' => 'nullable|exists:barangays,id',
            'delivery_date' => 'required|date',
            'arrival_time' => 'nullable|string|max:20',
            'landfill_site' => 'nullable|string|max:160',
            'weighbridge_ticket_no' => 'nullable|string|max:80|unique:landfill_deliveries,weighbridge_ticket_no',
            'gross_weight_tons' => 'nullable|numeric|min:0',
            'tare_weight_tons' => 'nullable|numeric|min:0',
            'net_weight_tons' => 'required|numeric|min:0.01',
            'waste_category' => 'nullable|string|max:60',
            'status' => 'nullable|in:recorded,verified,discrepancy',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (empty($validated['driver_id']) && !empty($validated['truck_id'])) {
            $validated['driver_id'] = Truck::where('id', $validated['truck_id'])->value('driver_id');
        }

        $validated['landfill_site'] = ($validated['landfill_site'] ?? '') ?: 'Pagalungan Sanitary Landfill Facility';
        $validated['waste_category'] = ($validated['waste_category'] ?? '') ?: 'Residual';
        $validated['status'] = ($validated['status'] ?? '') ?: 'recorded';
        $validated['recorded_by'] = $request->user()?->id;

        $delivery = LandfillDelivery::create($validated);
        $delivery->load(['truck:id,truck_number,plate_number', 'driver:id,name', 'barangay:id,name', 'route:id,route_name']);

        ActivityLog::record('landfill_delivery_created', "Recorded landfill delivery #{$delivery->id} ({$delivery->net_weight_tons} tons)", $delivery);

        return response()->json([
            'success' => true,
            'message' => 'Landfill delivery recorded successfully.',
            'data' => $delivery,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $delivery = LandfillDelivery::findOrFail($id);

        $validated = $request->validate([
            'truck_id' => 'nullable|exists:trucks,id',
            'driver_id' => 'nullable|exists:users,id',
            'collection_route_id' => 'nullable|exists:collection_routes,id',
            'barangay_id' => 'nullable|exists:barangays,id',
            'delivery_date' => 'sometimes|date',
            'arrival_time' => 'nullable|string|max:20',
            'landfill_site' => 'nullable|string|max:160',
            'weighbridge_ticket_no' => "nullable|string|max:80|unique:landfill_deliveries,weighbridge_ticket_no,{$id}",
            'gross_weight_tons' => 'nullable|numeric|min:0',
            'tare_weight_tons' => 'nullable|numeric|min:0',
            'net_weight_tons' => 'sometimes|numeric|min:0.01',
            'waste_category' => 'nullable|string|max:60',
            'status' => 'nullable|in:recorded,verified,discrepancy',
            'notes' => 'nullable|string|max:1000',
        ]);

        $delivery->update($validated);
        $delivery->load(['truck:id,truck_number,plate_number', 'driver:id,name', 'barangay:id,name', 'route:id,route_name']);

        ActivityLog::record('landfill_delivery_updated', "Updated landfill delivery #{$delivery->id}", $delivery);

        return response()->json([
            'success' => true,
            'message' => 'Landfill delivery updated.',
            'data' => $delivery,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $delivery = LandfillDelivery::findOrFail($id);
        $delivery->delete();

        ActivityLog::record('landfill_delivery_deleted', "Deleted landfill delivery #{$id}");

        return response()->json([
            'success' => true,
            'message' => 'Landfill delivery deleted.',
        ]);
    }

    /**
     * Compare collected waste weights (CollectionLog) against recorded landfill deliveries.
     */
    public function reconciliation(Request $request): JsonResponse
    {
        $dateFrom = $request->query('date_from', now()->subDays(30)->toDateString());
        $dateTo = $request->query('date_to', now()->toDateString());

        $logs = CollectionLog::whereDate('created_at', '>=', $dateFrom)
            ->whereDate('created_at', '<=', $dateTo)
            ->get(['amount_collected', 'unit', 'created_at']);

        $collectedTons = $logs->reduce(
            fn (float $sum, CollectionLog $l) => $sum + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
            0.0
        );

        $deliveries = LandfillDelivery::whereDate('delivery_date', '>=', $dateFrom)
            ->whereDate('delivery_date', '<=', $dateTo)
            ->get(['net_weight_tons', 'status', 'delivery_date']);

        $deliveredTons = (float) $deliveries->sum('net_weight_tons');
        $varianceTons = round($deliveredTons - $collectedTons, 2);
        $variancePct = $collectedTons > 0 ? round(($varianceTons / $collectedTons) * 100, 1) : 0.0;

        return response()->json([
            'success' => true,
            'data' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'collection_logs_count' => $logs->count(),
                'collected_tons' => round($collectedTons, 2),
                'landfill_deliveries_count' => $deliveries->count(),
                'delivered_tons' => round($deliveredTons, 2),
                'variance_tons' => $varianceTons,
                'variance_percent' => $variancePct,
                'discrepancy_count' => $deliveries->where('status', 'discrepancy')->count(),
                'verified_count' => $deliveries->where('status', 'verified')->count(),
            ],
        ]);
    }
}
