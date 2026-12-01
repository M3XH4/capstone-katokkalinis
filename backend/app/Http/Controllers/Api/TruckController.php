<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionTrip;
use App\Models\Truck;
use App\Models\VehicleMaintenanceRecord;
use App\Services\DssNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class TruckController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL TRUCKS (with latest known location)
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $query = Truck::with([
            'driver:id,name,email',
            'contractor:id,company_name',
            'locations' => function ($q) {
                $q->latest('recorded_at')->limit(1);
            },
        ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('maintenance_status')) {
            $query->where('maintenance_status', $request->maintenance_status);
        }

        if (!$request->boolean('include_inactive', false)) {
            $query->where('is_active', true);
        }

        // Strict Barangay Admin isolation: only see trucks operating in their barangay
        $user = $request->user();
        if ($user && $user->isBarangayAdmin() && $user->barangay_id) {
            $barangayId = $user->barangay_id;
            $tripTruckIds = CollectionTrip::where('barangay_id', $barangayId)->pluck('truck_id')->toArray();
            $routeTruckIds = \App\Models\CollectionRoute::where('barangay_id', $barangayId)->pluck('truck_id')->toArray();
            $allowedTruckIds = array_values(array_unique(array_merge($tripTruckIds, $routeTruckIds)));
            $query->whereIn('id', $allowedTruckIds ?: [0]);
        }

        $trucks = $query
            ->orderBy('truck_number')
            ->get()
            ->map(function ($truck) {
                $truck->latest_location = $truck->locations->first();
                unset($truck->locations);

                // Driver weights & logs for this truck
                $truck->total_weight_collected = (float) \App\Models\CollectionLog::where('truck_id', $truck->id)->sum('amount_collected');
                $truck->today_weight_collected = (float) \App\Models\CollectionLog::where('truck_id', $truck->id)
                    ->whereDate('created_at', now()->toDateString())
                    ->sum('amount_collected');
                $truck->collection_logs_count = \App\Models\CollectionLog::where('truck_id', $truck->id)->count();

                return $truck;
            });

        return response()->json([
            'success' => true,
            'message' => 'Trucks retrieved successfully.',
            'count' => $trucks->count(),
            'trucks' => $trucks,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DRIVER TRUCK STATUS UPDATE (from mobile app)
    |--------------------------------------------------------------------------
    */

    public function updateDriverTruckStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:available,on_route,maintenance,inactive',
            'truck_id' => 'nullable|integer',
            'plate_number' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid truck status parameter.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $status = $request->input('status');
        $truckId = $request->input('truck_id');
        $plate = $request->input('plate_number');

        $truck = null;
        if ($truckId) {
            $truck = Truck::find($truckId);
        } elseif ($plate) {
            $truck = Truck::where('plate_number', $plate)->first();
        } elseif ($user) {
            $truck = Truck::where('driver_id', $user->id)->first();
        }

        if (!$truck) {
            // Fallback to first available truck
            $truck = Truck::first();
        }

        if ($truck) {
            $truck->status = $status;
            $truck->save();

            try {
                ActivityLog::record(
                    'truck.driver_status_update',
                    "Driver updated truck {$truck->truck_number} ({$truck->plate_number}) status to {$status}.",
                    $truck
                );
            } catch (\Throwable) {}

            return response()->json([
                'success' => true,
                'message' => "Truck status updated to {$status}.",
                'truck' => $truck->load(['driver:id,name,email', 'contractor:id,company_name']),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No truck found to update.',
        ], 404);
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE TRUCK
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $normalizedTruckNumber = strtoupper(preg_replace('/\s+/', '', (string) $request->input('truck_number', '')));
        $normalizedPlate = strtoupper(preg_replace('/\s+/', ' ', trim((string) $request->input('plate_number', ''))));

        $dupTruck = Truck::whereRaw("REPLACE(UPPER(truck_number), ' ', '') = ?", [$normalizedTruckNumber])
            ->orWhereRaw("REPLACE(UPPER(plate_number), ' ', '') = ?", [str_replace(' ', '', $normalizedPlate)])
            ->first();
        if ($dupTruck) {
            return response()->json([
                'success' => false,
                'message' => "Duplicate truck detected: {$dupTruck->truck_number} ({$dupTruck->plate_number}) is already registered.",
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'truck_number' => 'required|string|max:255|unique:trucks,truck_number',
            'plate_number' => 'required|string|max:255|unique:trucks,plate_number',
            'driver_id' => 'nullable|exists:users,id',
            'contractor_id' => 'nullable|exists:contractors,id',
            'truck_type' => 'nullable|string|max:255',
            'size' => 'nullable|in:small,medium,large',
            'capacity_tons' => 'nullable|numeric|min:0.5|max:50',
            'status' => 'nullable|in:available,on_route,maintenance,inactive',
            'maintenance_status' => 'nullable|in:in_maintenance,maintenance_needed,no_maintenance_needed',
            'is_clenro_owned' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the truck information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $maintStatus = $request->input('maintenance_status', 'no_maintenance_needed');
        $status = $request->input('status', 'available');
        if ($maintStatus === 'in_maintenance') {
            $status = 'maintenance';
        }

        $truck = Truck::create([
            'truck_number' => $request->truck_number,
            'plate_number' => $request->plate_number,
            'qr_code' => Truck::generateQrCode($request->truck_number, $request->plate_number),
            'driver_id' => $request->driver_id,
            'contractor_id' => $request->contractor_id,
            'truck_type' => $request->truck_type,
            'size' => $request->input('size', 'medium'),
            'capacity_tons' => $request->input('capacity_tons', 5.00),
            'status' => $status,
            'maintenance_status' => $maintStatus,
            'is_clenro_owned' => $request->boolean('is_clenro_owned', true),
            'is_active' => true,
            'notes' => $request->notes,
        ]);

        $truck->load(['driver:id,name,email', 'contractor:id,company_name']);

        ActivityLog::record(
            'truck.created',
            "Added truck {$truck->truck_number} ({$truck->plate_number}) with QR {$truck->qr_code}.",
            $truck
        );

        return response()->json([
            'success' => true,
            'message' => 'Truck created successfully.',
            'truck' => $truck,
        ], 201);
    }


    /*
    |--------------------------------------------------------------------------
    | GET SINGLE TRUCK
    |--------------------------------------------------------------------------
    */

    public function show($id)
    {
        $truck = Truck::with([
            'driver:id,name,email',
            'contractor:id,company_name',
            'locations' => function ($q) {
                $q->latest('recorded_at')->limit(20);
            },
        ])->find($id);

        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'Truck not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'truck' => $truck,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE TRUCK
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $truck = Truck::find($id);

        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'Truck not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'truck_number' => 'sometimes|required|string|max:255|unique:trucks,truck_number,' . $id,
            'plate_number' => 'sometimes|required|string|max:255|unique:trucks,plate_number,' . $id,
            'driver_id' => 'nullable|exists:users,id',
            'contractor_id' => 'nullable|exists:contractors,id',
            'truck_type' => 'nullable|string|max:255',
            'size' => 'nullable|in:small,medium,large',
            'capacity_tons' => 'nullable|numeric|min:0.5|max:50',
            'status' => 'sometimes|required|in:available,on_route,maintenance,inactive',
            'maintenance_status' => 'nullable|in:in_maintenance,maintenance_needed,no_maintenance_needed',
            'is_clenro_owned' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the truck information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $request->only([
            'truck_number',
            'plate_number',
            'driver_id',
            'contractor_id',
            'truck_type',
            'size',
            'capacity_tons',
            'status',
            'maintenance_status',
            'is_clenro_owned',
            'is_active',
            'notes',
        ]);

        if (($data['maintenance_status'] ?? null) === 'in_maintenance') {
            $data['status'] = 'maintenance';
        }

        $truck->update($data);

        $truck->load(['driver:id,name,email', 'contractor:id,company_name']);

        ActivityLog::record(
            'truck.updated',
            "Updated truck {$truck->truck_number}.",
            $truck
        );

        return response()->json([
            'success' => true,
            'message' => 'Truck updated successfully.',
            'truck' => $truck,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE TRUCK STATUS
    |--------------------------------------------------------------------------
    */

    public function updateStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:available,on_route,maintenance,inactive',
            'expected_updated_at' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid truck status.',
                'errors' => $validator->errors(),
            ], 422);
        }

        return DB::transaction(function () use ($request, $id) {
            $truck = Truck::where('id', $id)->lockForUpdate()->first();

            if (!$truck) {
                return response()->json([
                    'success' => false,
                    'message' => 'Truck not found.',
                ], 404);
            }

            // Optimistic concurrency control: if the client provided expected_updated_at, verify no another admin modified it
            if ($request->filled('expected_updated_at') && $truck->updated_at) {
                $expected = \Carbon\Carbon::parse($request->expected_updated_at)->timestamp;
                $current = $truck->updated_at->timestamp;
                if ($expected !== $current) {
                    return response()->json([
                        'success' => false,
                        'is_conflict' => true,
                        'message' => "Concurrent edit conflict: Truck {$truck->truck_number} was modified by another administrator or dispatcher. Please refresh your view.",
                        'current_status' => $truck->status,
                        'current_updated_at' => $truck->updated_at->toIso8601String(),
                    ], 409);
                }
            }

            $truck->status = $request->status;
            $truck->save();

            ActivityLog::record(
                'truck.status_updated',
                "Set truck {$truck->truck_number} status to {$truck->status}.",
                $truck
            );

            return response()->json([
                'success' => true,
                'message' => 'Truck status updated successfully.',
                'truck' => $truck,
            ]);
        });
    }


    /*
    |--------------------------------------------------------------------------
    | DEACTIVATE OR REMOVE TRUCK (PRESERVING HISTORICAL RECORDS)
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $truck = Truck::find($id);

        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'Truck not found.',
            ], 404);
        }

        $hasHistory = CollectionTrip::where('truck_id', $truck->id)->exists()
            || \App\Models\CollectionLog::where('truck_id', $truck->id)->exists();

        $number = $truck->truck_number;
        if ($hasHistory) {
            $truck->update([
                'is_active' => false,
                'status' => 'inactive',
            ]);

            ActivityLog::record(
                'truck.deactivated',
                "Deactivated truck {$number} while preserving historical records.",
                $truck
            );

            return response()->json([
                'success' => true,
                'message' => 'Truck deactivated successfully (historical records preserved).',
                'truck' => $truck,
            ]);
        }

        $truck->delete();

        ActivityLog::record(
            'truck.deleted',
            "Deleted truck {$number}."
        );

        return response()->json([
            'success' => true,
            'message' => 'Truck deleted successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GENERATE / REGENERATE UNIQUE TRUCK QR CODE (SUPER ADMIN)
    |--------------------------------------------------------------------------
    */

    public function regenerateQr($id)
    {
        $truck = Truck::find($id);
        if (!$truck) {
            return response()->json(['success' => false, 'message' => 'Truck not found.'], 404);
        }

        $truck->qr_code = Truck::generateQrCode($truck->truck_number, $truck->plate_number);
        $truck->save();

        ActivityLog::record(
            'truck.qr_regenerated',
            "Generated new QR code ({$truck->qr_code}) for truck {$truck->truck_number}.",
            $truck
        );

        return response()->json([
            'success' => true,
            'message' => 'Truck QR code regenerated successfully.',
            'qr_code' => $truck->qr_code,
            'truck' => $truck,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE VEHICLE MAINTENANCE STATUS & RECORD LOG (SUPER ADMIN)
    |--------------------------------------------------------------------------
    */

    public function updateMaintenanceStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'maintenance_status' => 'required|in:in_maintenance,maintenance_needed,no_maintenance_needed',
            'issue_type' => 'nullable|string|max:120',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid maintenance status payload.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $truck = Truck::find($id);
        if (!$truck) {
            return response()->json(['success' => false, 'message' => 'Truck not found.'], 404);
        }

        return DB::transaction(function () use ($request, $truck) {
            $newMaintStatus = $request->maintenance_status;
            $truck->maintenance_status = $newMaintStatus;

            if ($newMaintStatus === 'in_maintenance') {
                $truck->status = 'maintenance';
                $truck->last_maintenance_date = now()->toDateString();
            } elseif ($newMaintStatus === 'no_maintenance_needed') {
                if ($truck->status === 'maintenance') {
                    $truck->status = 'available';
                }
                $truck->last_maintenance_date = now()->toDateString();
            }
            if ($request->filled('next_maintenance_due')) {
                $truck->next_maintenance_due = $request->next_maintenance_due;
            }
            $truck->save();

            $record = VehicleMaintenanceRecord::create([
                'truck_id' => $truck->id,
                'maintenance_status' => $newMaintStatus,
                'issue_type' => $request->input('issue_type', 'CLENRO Maintenance Update'),
                'description' => $request->input('description'),
                'reported_by' => $request->user()?->id,
                'resolved_at' => $newMaintStatus === 'no_maintenance_needed' ? now() : null,
                'notes' => $request->input('notes'),
            ]);

            ActivityLog::record(
                'truck.maintenance_updated',
                "Updated maintenance status of {$truck->truck_number} to {$newMaintStatus}.",
                $truck
            );

            if ($newMaintStatus !== 'no_maintenance_needed') {
                DssNotificationService::notifyClenro(
                    "Vehicle Maintenance Alert: {$truck->truck_number}",
                    "Truck {$truck->truck_number} ({$truck->plate_number}) marked as {$newMaintStatus}.",
                    'advisory',
                    ['truck_id' => $truck->id, 'maintenance_status' => $newMaintStatus]
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'Vehicle maintenance status updated.',
                'truck' => $truck,
                'record' => $record,
            ]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | VIEW VEHICLE MAINTENANCE HISTORY & BREAKDOWN REPORTS
    |--------------------------------------------------------------------------
    */

    public function maintenanceHistory($id)
    {
        $truck = Truck::with([
            'maintenanceRecords.reporter:id,name',
            'incidents.trip:id,trip_code,barangay_id,collection_date',
            'incidents.reporter:id,name',
        ])->find($id);

        if (!$truck) {
            return response()->json(['success' => false, 'message' => 'Truck not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'truck' => $truck,
            'maintenance_records' => $truck->maintenanceRecords()->latest()->get(),
            'breakdown_incidents' => $truck->incidents()->latest('reported_at')->get(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VIEW VEHICLE DISPATCH HISTORY (SUPER ADMIN)
    |--------------------------------------------------------------------------
    */

    public function dispatchHistory($id)
    {
        $truck = Truck::find($id);
        if (!$truck) {
            return response()->json(['success' => false, 'message' => 'Truck not found.'], 404);
        }

        $trips = CollectionTrip::with([
            'barangay:id,name',
            'driver:id,name,email',
            'disposalRecords:id,trip_id,destination_name,net_weight_kg,status,weighed_at',
        ])
            ->where('truck_id', $truck->id)
            ->orderByDesc('collection_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'truck' => $truck,
            'trips' => $trips,
            'count' => $trips->count(),
        ]);
    }
}
