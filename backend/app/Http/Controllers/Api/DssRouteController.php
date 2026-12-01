<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use App\Models\CollectionCheckpoint;
use App\Models\DssRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DssRouteController extends Controller
{
    /**
     * GET /api/dss/routes (and /api/public/dss/routes)
     * Return all master routes (Routes 1-4 + any admin-added routes) with barangays & checkpoints.
     */
    public function index(Request $request)
    {
        $query = DssRoute::with([
            'assignedTruck:id,truck_number,plate_number,size,capacity_tons,status,maintenance_status',
            'barangays' => function ($q) {
                $q->where('is_active', true)->orderBy('stop_order')->orderBy('id');
            },
            'checkpoints' => function ($q) {
                $q->where('is_active', true)->orderBy('sequence_order');
            },
        ])->orderBy('route_number');

        if (!$request->boolean('include_inactive', false)) {
            $query->where('is_active', true);
        }

        $routes = $query->get()->map(function (DssRoute $route) {
            // Also include barangays linked by legacy route_number if dss_route_id is not yet set
            $linkedBarangays = $route->barangays;
            if ($linkedBarangays->isEmpty()) {
                $linkedBarangays = Barangay::where('route_number', $route->route_number)
                    ->where('is_active', true)
                    ->orderBy('stop_order')
                    ->orderBy('id')
                    ->get();
            }

            $route->setRelation('barangays', $linkedBarangays);
            return $route;
        });

        return response()->json([
            'success' => true,
            'count' => $routes->count(),
            'routes' => $routes,
        ]);
    }

    /**
     * POST /api/dss/routes
     * Create a new master collection route with duplicate route_code/route_number prevention.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'route_number' => 'required|integer|min:1',
            'route_code' => 'required|string|max:40',
            'name' => 'required|string|max:120',
            'sector' => 'nullable|string|max:120',
            'assigned_truck_id' => 'nullable|exists:trucks,id',
            'default_truck_code' => 'nullable|string|max:40',
            'estimated_duration_minutes' => 'nullable|integer|min:15|max:1440',
            'schedule_days' => 'nullable|string|max:120',
            'schedule_time' => 'nullable|date_format:H:i',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalizedCode = strtoupper(trim($request->route_code));
        if (DssRoute::whereRaw('UPPER(route_code) = ?', [$normalizedCode])->exists()) {
            return response()->json([
                'success' => false,
                'message' => "Duplicate route code '{$normalizedCode}' already exists.",
            ], 422);
        }

        if (DssRoute::where('route_number', (int) $request->route_number)->exists()) {
            return response()->json([
                'success' => false,
                'message' => "Route #{$request->route_number} already exists.",
            ], 422);
        }

        $route = DssRoute::create([
            'route_number' => (int) $request->route_number,
            'route_code' => $normalizedCode,
            'name' => trim($request->name),
            'sector' => $request->sector,
            'assigned_truck_id' => $request->assigned_truck_id,
            'default_truck_code' => $request->default_truck_code ?: $normalizedCode,
            'estimated_duration_minutes' => (int) ($request->estimated_duration_minutes ?? 180),
            'schedule_days' => $request->schedule_days ?: 'Mon, Wed, Fri',
            'schedule_time' => $request->filled('schedule_time') ? $request->schedule_time . ':00' : '06:00:00',
            'is_active' => $request->boolean('is_active', true),
            'notes' => $request->notes,
        ]);

        try {
            ActivityLog::record('dss_route.created', "Created route {$route->route_code} ({$route->name}).", $route);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Route {$route->route_code} created successfully.",
            'route' => $route->load(['assignedTruck', 'barangays', 'checkpoints']),
        ], 201);
    }

    /**
     * PUT /api/dss/routes/{id}
     * Update route metadata, schedule, truck, or active status.
     */
    public function update(Request $request, $id)
    {
        $route = DssRoute::find($id);
        if (!$route) {
            return response()->json(['success' => false, 'message' => 'Route not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'route_code' => 'sometimes|required|string|max:40',
            'name' => 'sometimes|required|string|max:120',
            'sector' => 'nullable|string|max:120',
            'assigned_truck_id' => 'nullable|exists:trucks,id',
            'default_truck_code' => 'nullable|string|max:40',
            'estimated_duration_minutes' => 'nullable|integer|min:15|max:1440',
            'schedule_days' => 'nullable|string|max:120',
            'schedule_time' => 'nullable|date_format:H:i',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->filled('route_code')) {
            $normalizedCode = strtoupper(trim($request->route_code));
            $dup = DssRoute::whereRaw('UPPER(route_code) = ?', [$normalizedCode])
                ->where('id', '!=', $route->id)
                ->exists();
            if ($dup) {
                return response()->json([
                    'success' => false,
                    'message' => "Duplicate route code '{$normalizedCode}' already exists.",
                ], 422);
            }
            $route->route_code = $normalizedCode;
        }

        foreach (['name', 'sector', 'assigned_truck_id', 'default_truck_code', 'estimated_duration_minutes', 'schedule_days', 'notes'] as $field) {
            if ($request->has($field)) {
                $route->{$field} = $request->input($field);
            }
        }
        if ($request->filled('schedule_time')) {
            $route->schedule_time = $request->schedule_time . ':00';
        }
        if ($request->has('is_active')) {
            $route->is_active = $request->boolean('is_active');
        }

        $route->save();

        try {
            ActivityLog::record('dss_route.updated', "Updated route {$route->route_code}.", $route);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Route {$route->route_code} updated successfully.",
            'route' => $route->fresh(['assignedTruck', 'barangays', 'checkpoints']),
        ]);
    }

    /**
     * POST /api/dss/routes/{id}/assign-barangays
     * Assign and order barangays on a route (prevents duplicate assignment to another active route unless allow_reassign=true).
     */
    public function assignBarangays(Request $request, $id)
    {
        $route = DssRoute::find($id);
        if (!$route) {
            return response()->json(['success' => false, 'message' => 'Route not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'barangay_ids' => 'required|array|min:1',
            'barangay_ids.*' => 'required|integer|exists:barangays,id',
            'allow_reassign' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $ids = array_values(array_unique($request->barangay_ids));
        $allowReassign = $request->boolean('allow_reassign', false);

        if (!$allowReassign) {
            $conflicts = Barangay::whereIn('id', $ids)
                ->whereNotNull('dss_route_id')
                ->where('dss_route_id', '!=', $route->id)
                ->pluck('name')
                ->toArray();

            if (!empty($conflicts)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Barangays already assigned to another route: ' . implode(', ', $conflicts),
                ], 422);
            }
        }

        DB::transaction(function () use ($route, $ids) {
            foreach ($ids as $index => $barangayId) {
                Barangay::where('id', $barangayId)->update([
                    'dss_route_id' => $route->id,
                    'route_number' => $route->route_number,
                    'stop_order' => $index + 1,
                ]);

                CollectionCheckpoint::where('barangay_id', $barangayId)->update([
                    'dss_route_id' => $route->id,
                ]);
            }
        });

        try {
            ActivityLog::record('dss_route.barangays_assigned', "Assigned " . count($ids) . " barangays to {$route->route_code}.", $route);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => 'Barangays assigned and stop order saved.',
            'route' => $route->fresh(['assignedTruck', 'barangays', 'checkpoints']),
        ]);
    }

    /**
     * DELETE /api/dss/routes/{id}
     * Soft-deactivate a route.
     */
    public function destroy($id)
    {
        $route = DssRoute::find($id);
        if (!$route) {
            return response()->json(['success' => false, 'message' => 'Route not found.'], 404);
        }

        $route->update(['is_active' => false]);

        try {
            ActivityLog::record('dss_route.deactivated', "Deactivated route {$route->route_code}.", $route);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Route {$route->route_code} deactivated.",
        ]);
    }
}
