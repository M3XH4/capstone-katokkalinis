<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;
use App\Models\CollectionLogAudit;
use App\Models\CollectionRoute;
use App\Models\Contractor;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Truck;
use App\Models\User;
use App\Services\CollectionDssSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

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
            'driver:id,name,email,employee_code,phone,assigned_zone,avatar,role_avatars',
            'driver.roles:id,name',
            'contractor:id,contractor_code,company_name',
            'locations' => function ($q) {
                $q->latest('recorded_at')->limit(1);
            },
        ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $todayStr = now()->toDateString();
        $fleetTotalTons = 0.0;
        $fleetTotalLogs = 0;

        $rawTrucks = $query
            ->orderBy('truck_number')
            ->get();

        // Batch-fetch all collection logs for these trucks in ONE query (eliminates N+1)
        $truckIds = $rawTrucks->pluck('id')->all();
        $logsByTruck = !empty($truckIds)
            ? CollectionLog::with(['driver:id,name,employee_code'])
                ->whereIn('truck_id', $truckIds)
                ->orderByDesc('id')
                ->get([
                    'id',
                    'truck_id',
                    'driver_id',
                    'barangay_name',
                    'amount_collected',
                    'unit',
                    'waste_type',
                    'notes',
                    'photo_url',
                    'is_finalized',
                    'finalized_at',
                    'server_timestamp',
                    'created_at',
                ])
                ->groupBy('truck_id')
            : collect();

        $activeRoutesByTruck = CollectionRoute::with(['assignedPersonnel:id,name,employee_code,phone'])
            ->where(function ($q) use ($todayStr) {
                $q->where(function ($sub) use ($todayStr) {
                    $sub->whereIn('status', ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed'])
                        ->whereDate('collection_date', '>=', $todayStr);
                })->orWhereIn('status', ['ongoing', 'in_progress', 'delayed']);
            })
            ->orderByRaw("CASE WHEN status IN ('delayed','ongoing','in_progress') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get(['id', 'route_name', 'truck_id', 'assigned_personnel_id', 'status', 'collection_date', 'start_time', 'collection_stops'])
            ->groupBy('truck_id');

        $trucks = $rawTrucks->map(function ($truck) use ($todayStr, $logsByTruck, &$fleetTotalTons, &$fleetTotalLogs, $activeRoutesByTruck) {
                $truck->latest_location = $truck->locations->first();
                unset($truck->locations);

                $logs = $logsByTruck->get($truck->id, collect());

                $totalTons = 0.0;
                $finalizedTons = 0.0;
                $pendingTons = 0.0;
                $pendingCount = 0;
                $todayTons = 0.0;

                foreach ($logs as $l) {
                    $tons = CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit);
                    $totalTons += $tons;
                    if ($l->is_finalized) {
                        $finalizedTons += $tons;
                    } else {
                        $pendingTons += $tons;
                        $pendingCount++;
                    }
                    if ($l->created_at && $l->created_at->toDateString() === $todayStr) {
                        $todayTons += $tons;
                    }
                }

                $fleetTotalTons += $totalTons;
                $fleetTotalLogs += $logs->count();

                $latestLog = $logs->first();
                $effectiveCurrentLocation = trim((string) ($truck->current_location ?? ''));
                $effectiveLocationSource = $truck->current_location_source ?: ($effectiveCurrentLocation !== '' ? 'driver_input' : null);
                $effectiveLocationUpdatedAt = $truck->location_updated_at;

                if ($effectiveCurrentLocation === '' && $latestLog && !empty($latestLog->barangay_name)) {
                    $effectiveCurrentLocation = (string) $latestLog->barangay_name;
                    $effectiveLocationSource = 'disposal_log';
                    $effectiveLocationUpdatedAt = $latestLog->server_timestamp ?? $latestLog->created_at;
                }

                // Driver-inputted / disposal-linked Current Location & aggregated waste totals
                $truck->current_location = $effectiveCurrentLocation !== '' ? $effectiveCurrentLocation : null;
                $truck->current_location_source = $effectiveLocationSource;
                $truck->location_updated_at = $effectiveLocationUpdatedAt ? $effectiveLocationUpdatedAt->toIso8601String() : null;

                $truck->total_weight_collected = round($totalTons, 2);
                $truck->finalized_weight_collected = round($finalizedTons, 2);
                $truck->pending_weight_collected = round($pendingTons, 2);
                $truck->pending_logs_count = $pendingCount;
                $truck->today_weight_collected = round($todayTons, 2);
                $truck->collection_logs_count = $logs->count();
                $truck->last_collection_total_tons = $truck->last_collection_total_tons !== null
                    ? round((float) $truck->last_collection_total_tons, 2)
                    : ($finalizedTons > 0 ? round($finalizedTons, 2) : null);
                $truck->last_collection_completed_at = $truck->last_collection_completed_at
                    ? $truck->last_collection_completed_at->toIso8601String()
                    : ($latestLog && $latestLog->finalized_at ? $latestLog->finalized_at->toIso8601String() : null);

                $truck->latest_collection_log = $latestLog ? [
                    'id' => $latestLog->id,
                    'barangay_name' => $latestLog->barangay_name,
                    'amount_collected' => round((float) $latestLog->amount_collected, 2),
                    'unit' => $latestLog->unit ?: 'tons',
                    'tons' => round(CollectionDssSyncService::toMetricTons((float) $latestLog->amount_collected, $latestLog->unit), 2),
                    'waste_type' => $latestLog->waste_type ?: 'Residual',
                    'is_finalized' => (bool) $latestLog->is_finalized,
                    'created_at' => ($latestLog->server_timestamp ?? $latestLog->created_at)?->toIso8601String(),
                ] : null;

                $truck->recent_logs = $logs->take(15)->map(function (CollectionLog $l) {
                    return [
                        'id' => $l->id,
                        'barangay_name' => $l->barangay_name,
                        'amount_collected' => round((float) $l->amount_collected, 2),
                        'unit' => $l->unit ?: 'tons',
                        'tons' => round(CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit), 2),
                        'waste_type' => $l->waste_type ?: 'Residual',
                        'notes' => $l->notes,
                        'photo_url' => $l->photo_url,
                        'is_finalized' => (bool) $l->is_finalized,
                        'driver_name' => $l->driver?->name,
                        'created_at' => ($l->server_timestamp ?? $l->created_at)?->toIso8601String(),
                    ];
                })->values();

                $activeRoute = $activeRoutesByTruck->get($truck->id)?->first();
                $rawStatus = strtolower((string) ($truck->status ?: 'available'));
                $routeStatus = $activeRoute ? strtolower((string) $activeRoute->status) : null;

                if (in_array($rawStatus, ['maintenance', 'inactive'], true)) {
                    $effectiveStatus = $rawStatus;
                } elseif ($routeStatus === 'delayed') {
                    $effectiveStatus = 'delayed';
                } elseif ($rawStatus === 'on_route' || in_array($routeStatus, ['ongoing', 'in_progress'], true)) {
                    $effectiveStatus = 'on_route';
                } elseif (in_array($routeStatus, ['scheduled', 'pending'], true)) {
                    $effectiveStatus = 'to_dispatch';
                } else {
                    $effectiveStatus = 'available';
                }

                $hasActiveRoute = in_array($effectiveStatus, ['to_dispatch', 'on_route', 'delayed'], true);
                $truck->effective_status = $effectiveStatus;
                $truck->has_active_route = $hasActiveRoute;
                $truck->active_route_id = $activeRoute?->id;
                $truck->active_route_trip_code = $activeRoute
                    ? ('TRIP-' . str_pad((string) $activeRoute->id, 4, '0', STR_PAD_LEFT))
                    : null;
                $truck->active_route_status = $routeStatus;
                $truck->active_route_name = $activeRoute?->route_name ?: ($rawStatus === 'on_route' ? 'Active Route' : null);
                $truck->active_driver_id = $activeRoute?->assigned_personnel_id;
                $truck->active_driver_name = $activeRoute?->assignedPersonnel?->name;

                if (!$hasActiveRoute && $effectiveStatus === 'available') {
                    $truck->operating_zone = null;
                } elseif ($activeRoute && empty($truck->operating_zone)) {
                    $stopsArr = is_array($activeRoute->collection_stops) ? $activeRoute->collection_stops : [];
                    $stopNames = array_values(array_filter(array_map(function ($s) {
                        return is_array($s) ? ($s['name'] ?? $s['location_name'] ?? '') : (string) $s;
                    }, $stopsArr)));
                    $truck->operating_zone = !empty($stopNames)
                        ? ($activeRoute->route_name . ': ' . implode(', ', array_slice($stopNames, 0, 3)))
                        : ($activeRoute->route_name ?: 'Assigned Route');
                }

                return $truck;
            });

        // Skip dropdown reference lookups on lightweight background polling (?lite=1)
        $isLite = $request->boolean('lite');
        $truckByDriver = $rawTrucks
            ->filter(fn (Truck $t) => !empty($t->driver_id))
            ->keyBy('driver_id');

        $driverOptions = $isLite
            ? []
            : User::where('is_archived', false)
                ->whereHas('roles', fn ($q) => $q->whereIn('name', ['driver', 'employee']))
                ->with('roles:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'employee_code', 'phone', 'assigned_zone', 'category', 'personnel_status', 'avatar', 'role_avatars'])
                ->map(function (User $u) use ($truckByDriver) {
                    $assignedTruck = $truckByDriver->get($u->id);
                    $u->assigned_truck_id = $assignedTruck?->id;
                    $u->assigned_truck_number = $assignedTruck?->truck_number;
                    $u->assigned_plate_number = $assignedTruck?->plate_number;
                    return $u;
                });

        $contractorOptions = $isLite
            ? []
            : Contractor::orderBy('company_name')
                ->get(['id', 'contractor_code', 'company_name', 'status']);

        $classificationStats = $trucks
            ->groupBy(fn (Truck $t) => trim((string) ($t->truck_type ?: 'Unclassified')))
            ->map(function ($group, $classification) {
                $avail = $group->filter(fn (Truck $t) => ($t->effective_status ?? $t->status) === 'available')->count();
                $toDispatch = $group->filter(fn (Truck $t) => ($t->effective_status ?? '') === 'to_dispatch')->count();
                $onRoute = $group->filter(fn (Truck $t) => in_array(($t->effective_status ?? $t->status), ['on_route', 'delayed'], true))->count();
                $maint = $group->filter(fn (Truck $t) => ($t->effective_status ?? $t->status) === 'maintenance')->count();
                $inactive = $group->filter(fn (Truck $t) => ($t->effective_status ?? $t->status) === 'inactive')->count();
                return [
                    'classification' => $classification,
                    'total' => $group->count(),
                    'available' => $avail,
                    'to_dispatch' => $toDispatch,
                    'on_route' => $onRoute,
                    'maintenance' => $maint,
                    'uncommissioned' => $inactive,
                    'units' => $group->map(fn (Truck $u) => [
                        'id' => $u->id,
                        'truck_number' => $u->truck_number,
                        'plate_number' => $u->plate_number,
                        'qr_code' => $u->qr_code,
                        'status' => $u->effective_status ?? $u->status ?? 'available',
                        'raw_status' => $u->status ?? 'available',
                        'active_route_trip_code' => $u->active_route_trip_code ?? null,
                        'capacity_tons' => $u->capacity_tons,
                    ])->values()->all(),
                ];
            })
            ->values();

        $payload = [
            'success' => true,
            'message' => 'Trucks retrieved successfully.',
            'count' => $trucks->count(),
            'fleet_total_weight_collected' => round($fleetTotalTons, 2),
            'fleet_collection_logs_count' => $fleetTotalLogs,
            'classification_stats' => $classificationStats,
            'trucks' => $trucks,
        ];

        if (!$isLite) {
            $payload['driver_options'] = $driverOptions;
            $payload['contractor_options'] = $contractorOptions;
        }

        return response()->json($payload);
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
            'driver_id' => 'nullable|integer',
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
        $driverIdParam = $request->input('driver_id');

        $truck = null;
        if ($truckId) {
            $truck = Truck::find($truckId);
        } elseif ($plate) {
            $truck = Truck::where('plate_number', $plate)->first();
        } elseif ($driverIdParam) {
            $truck = Truck::where('driver_id', $driverIdParam)->first();
        } elseif ($user) {
            $truck = Truck::where('driver_id', $user->id)->first();
        }

        if ($truck) {
            $now = now();
            $truck->status = $status;
            if ($status === 'available') {
                $truck->operating_zone = null;
            }
            $truck->updated_at = $now;
            $truck->save();

            // Persist driver status & timestamp in drivers table
            $targetDriverUserId = $truck->driver_id ?: ($driverIdParam ?: ($user?->id ?? null));
            if ($targetDriverUserId) {
                try {
                    \App\Models\Driver::where('user_id', $targetDriverUserId)->update([
                        'status' => in_array($status, ['available', 'on_route']) ? $status : 'available',
                        'status_updated_at' => $now,
                    ]);
                } catch (\Throwable) {}
            }

            // Sync with today's collection route if present
            try {
                $todayDate = $now->toDateString();
                $route = \App\Models\CollectionRoute::where('truck_id', $truck->id)
                    ->whereDate('collection_date', $todayDate)
                    ->latest()
                    ->first();

                if ($route) {
                    if ($status === 'on_route') {
                        $route->status = 'in_progress';
                        if (!$route->start_time) {
                            $route->start_time = $now->format('H:i:s');
                        }
                        $route->save();
                    } elseif ($status === 'available') {
                        $stops = is_array($route->collection_stops) ? $route->collection_stops : [];
                        $hasCompletedStop = collect($stops)->contains(fn ($s) => strtolower((string) ($s['status'] ?? '')) === 'completed');
                        $hasTodayLog = CollectionLog::where('truck_id', $truck->id)
                            ->whereDate('created_at', $todayDate)
                            ->exists();
                        if ($hasCompletedStop || $hasTodayLog) {
                            $route->status = 'completed';
                            if (!$route->end_time) {
                                $route->end_time = $now->format('H:i:s');
                            }
                            $route->save();
                        } elseif (in_array(strtolower((string) $route->status), ['ongoing', 'in_progress'], true)) {
                            $route->status = 'scheduled';
                            $route->save();
                        }
                    } elseif (in_array($status, ['maintenance', 'inactive'], true)) {
                        if (in_array(strtolower((string) $route->status), ['ongoing', 'in_progress'], true)) {
                            $route->status = 'delayed';
                            $route->save();
                        }
                    }
                }
            } catch (\Throwable) {}

            $driverName = $truck->driver?->name ?? ($user?->name ?? 'Assigned Driver');
            try {
                ActivityLog::record(
                    'truck.driver_status_update',
                    "Driver {$driverName} set truck {$truck->truck_number} ({$truck->plate_number}) status to {$status}.",
                    $truck
                );
            } catch (\Throwable) {}

            return response()->json([
                'success' => true,
                'message' => "Driver status updated to " . ($status === 'on_route' ? 'On Route' : 'Available') . ".",
                'status' => $status,
                'status_updated_at' => $now->toIso8601String(),
                'timestamp' => $now->toIso8601String(),
                'truck' => $truck->load(['driver:id,name,email', 'contractor:id,company_name']),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No truck found to update.',
        ], 404);
    }

    /**
     * Directly update a truck's Current Location inputted by the assigned driver.
     */
    public function updateDriverCurrentLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_location' => 'required|string|min:2|max:255',
            'truck_id' => 'nullable|integer',
            'plate_number' => 'nullable|string|max:60',
            'driver_id' => 'nullable|integer',
            'status' => 'nullable|in:available,on_route,maintenance,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please enter a valid current location.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $truck = $this->resolveTargetTruck($request);
        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'No assigned truck found to update current location.',
            ], 404);
        }

        $now = now();
        $locationText = trim((string) $request->input('current_location'));
        $truck->current_location = $locationText;
        $truck->current_location_source = 'driver_input';
        $truck->location_updated_at = $now;
        if ($request->filled('status')) {
            $truck->status = $request->input('status');
        }
        $truck->save();

        $driverName = $truck->driver?->name ?? ($user?->name ?? 'Assigned Driver');
        try {
            ActivityLog::record(
                'truck.current_location_updated',
                "Driver {$driverName} updated truck {$truck->truck_number} ({$truck->plate_number}) current location to {$locationText}.",
                $truck
            );
        } catch (\Throwable) {
        }

        $truck->load(['driver:id,name,email,employee_code,phone,assigned_zone', 'contractor:id,contractor_code,company_name']);

        return response()->json([
            'success' => true,
            'message' => "Current location updated to {$locationText}.",
            'current_location' => $truck->current_location,
            'current_location_source' => $truck->current_location_source,
            'location_updated_at' => $now->toIso8601String(),
            'truck' => $truck,
        ]);
    }

    /**
     * Complete full collection for a truck:
     * Finalizes all pending disposal/collection logs for the unit and records all logged waste
     * as the total amount collected on the truck, syncing to CLENRO DSS and Analytics.
     */
    public function completeDriverCollection(Request $request, $id = null)
    {
        $validator = Validator::make($request->all(), [
            'truck_id' => 'nullable|integer',
            'plate_number' => 'nullable|string|max:60',
            'driver_id' => 'nullable|integer',
            'current_location' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Invalid collection completion request.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $truck = $this->resolveTargetTruck($request, $id);
        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'No truck found to complete collection.',
            ], 404);
        }

        $now = now();
        $todayStr = $now->toDateString();
        $result = DB::transaction(function () use ($truck, $request, $user, $now, $todayStr) {
            $pendingLogs = CollectionLog::where('truck_id', $truck->id)
                ->where('is_finalized', false)
                ->orderBy('id')
                ->get();

            $finalizedRunTons = 0.0;
            $finalizedBarangays = [];

            foreach ($pendingLogs as $log) {
                $log->is_finalized = true;
                $log->finalized_at = $now;
                $log->save();

                $tons = CollectionDssSyncService::toMetricTons((float) $log->amount_collected, $log->unit);
                $finalizedRunTons += $tons;

                if (!empty($log->barangay_name)) {
                    $finalizedBarangays[$log->barangay_name] = $log->barangay_id;
                }

                CollectionLogAudit::create([
                    'collection_log_id' => $log->id,
                    'user_id' => $user?->id ?? $log->driver_id,
                    'action' => 'FINALIZED',
                    'old_values' => ['is_finalized' => false],
                    'new_values' => [
                        'is_finalized' => true,
                        'finalized_at' => $now->toIso8601String(),
                    ],
                    'reason' => trim((string) $request->input('notes', ''))
                        ?: 'Full collection completed; all logged waste recorded as total amount.',
                    'created_at' => $now,
                ]);

                try {
                    CollectionDssSyncService::syncCollectionLog($log, 'Full Collection Completed');
                } catch (\Throwable) {
                }
            }

            $allLogs = CollectionLog::where('truck_id', $truck->id)
                ->orderByDesc('id')
                ->get(['id', 'barangay_name', 'amount_collected', 'unit', 'is_finalized', 'created_at']);

            $totalTruckTons = 0.0;
            $todayTons = 0.0;
            foreach ($allLogs as $l) {
                $tons = CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit);
                $totalTruckTons += $tons;
                if ($l->created_at && $l->created_at->toDateString() === $todayStr) {
                    $todayTons += $tons;
                }
            }

            // Record the full-collection total amount (all newly finalized logs, or today's total if already finalized individually)
            $recordedRunTons = $pendingLogs->count() > 0
                ? $finalizedRunTons
                : ($todayTons > 0 ? $todayTons : $totalTruckTons);

            $explicitLoc = trim((string) $request->input('current_location', ''));
            $latestLogBrgy = $allLogs->first()?->barangay_name;

            if ($explicitLoc !== '') {
                $truck->current_location = $explicitLoc;
                $truck->current_location_source = 'driver_input';
                $truck->location_updated_at = $now;
            } elseif (empty($truck->current_location) && !empty($latestLogBrgy)) {
                $truck->current_location = $latestLogBrgy;
                $truck->current_location_source = 'disposal_log';
                $truck->location_updated_at = $now;
            }

            $truck->last_collection_total_tons = round($recordedRunTons, 2);
            $truck->last_collection_completed_at = $now;
            $truck->status = 'available';
            $truck->operating_zone = null;
            $truck->save();

            // Update assigned driver & active today route status
            $targetDriverUserId = $truck->driver_id ?: ($request->input('driver_id') ?: ($user?->id ?? null));
            if ($targetDriverUserId) {
                try {
                    Driver::where('user_id', $targetDriverUserId)->update([
                        'status' => 'available',
                        'status_updated_at' => $now,
                    ]);
                } catch (\Throwable) {
                }
            }

            try {
                $route = CollectionRoute::where('truck_id', $truck->id)
                    ->whereDate('collection_date', $todayStr)
                    ->latest()
                    ->first();
                if ($route) {
                    $route->status = 'completed';
                    if (!$route->end_time) {
                        $route->end_time = $now->format('H:i:s');
                    }
                    $route->save();
                }
            } catch (\Throwable) {
            }

            // Notify residents of collected barangays once per resident
            if (!empty($finalizedBarangays)) {
                try {
                    $driverName = $truck->driver?->name ?? ($user?->name ?? 'Assigned Driver');
                    foreach ($finalizedBarangays as $bName => $bId) {
                        $residentQuery = User::whereHas('roles', fn ($q) => $q->where('name', 'resident'));
                        if ($bId) {
                            $residentQuery->where(function ($q) use ($bId, $bName) {
                                $q->where('barangay_id', $bId)->orWhere('address', 'like', "%{$bName}%");
                            });
                        } else {
                            $residentQuery->where('address', 'like', "%{$bName}%");
                        }
                        foreach ($residentQuery->get(['id']) as $resident) {
                            Notification::create([
                                'user_id' => $resident->id,
                                'title' => 'Waste Collection Completed',
                                'message' => "Full waste collection in {$bName} has been completed by driver {$driverName}. Thank you for keeping our community clean!",
                                'type' => 'schedule',
                                'is_read' => false,
                            ]);
                        }
                    }
                } catch (\Throwable) {
                }
            }

            return [
                'finalized_count' => $pendingLogs->count(),
                'recorded_run_tons' => round($recordedRunTons, 2),
                'total_weight_collected' => round($totalTruckTons, 2),
                'today_weight_collected' => round($todayTons, 2),
                'logs_count' => $allLogs->count(),
            ];
        });

        try {
            $driverName = $truck->driver?->name ?? ($user?->name ?? 'Assigned Driver');
            ActivityLog::record(
                'truck.full_collection_completed',
                "Full collection completed for {$truck->truck_number} ({$truck->plate_number}) by {$driverName}: recorded {$result['recorded_run_tons']} tons ({$result['finalized_count']} logs finalized, total {$result['total_weight_collected']} tons).",
                $truck
            );
        } catch (\Throwable) {
        }

        $truck->refresh()->load(['driver:id,name,email,employee_code,phone,assigned_zone', 'contractor:id,contractor_code,company_name']);

        return response()->json([
            'success' => true,
            'message' => "Full collection completed. Recorded {$result['recorded_run_tons']} tons ({$result['total_weight_collected']} tons total for {$truck->plate_number}).",
            'finalized_count' => $result['finalized_count'],
            'recorded_run_tons' => $result['recorded_run_tons'],
            'total_weight_collected' => $result['total_weight_collected'],
            'today_weight_collected' => $result['today_weight_collected'],
            'collection_logs_count' => $result['logs_count'],
            'current_location' => $truck->current_location,
            'last_collection_completed_at' => $now->toIso8601String(),
            'truck' => $truck,
        ]);
    }

    /**
     * Resolve target truck from route param, request payload, or authenticated driver.
     */
    private function resolveTargetTruck(Request $request, $routeTruckId = null): ?Truck
    {
        $user = $request->user();
        $truckId = $routeTruckId ?: $request->input('truck_id');
        $plate = $request->input('plate_number');
        $driverIdParam = $request->input('driver_id');

        $truck = null;
        if ($truckId) {
            $truck = Truck::find($truckId);
        }
        if (!$truck && $plate) {
            $truck = Truck::where('plate_number', trim((string) $plate))->first();
        }
        if (!$truck && $driverIdParam) {
            $truck = Truck::where('driver_id', $driverIdParam)->first();
        }
        if (!$truck && $user) {
            $truck = Truck::where('driver_id', $user->id)->first();
        }

        return $truck;
    }

    /**
     * Real-time driver & truck fleet status feed for web dashboard listeners.
     */
    public function getDriverStatus(Request $request)
    {
        $allTrucks = Truck::with([
            'driver:id,name,email,employee_code,phone,assigned_zone',
            'contractor:id,contractor_code,company_name',
        ])->get();

        $driverIds = $allTrucks->pluck('driver_id')->filter()->unique()->all();
        $driverRecords = !empty($driverIds)
            ? Driver::whereIn('user_id', $driverIds)->get()->keyBy('user_id')
            : collect();

        $truckIds = $allTrucks->pluck('id')->all();
        $logsByTruck = !empty($truckIds)
            ? CollectionLog::whereIn('truck_id', $truckIds)
                ->orderByDesc('id')
                ->get(['truck_id', 'amount_collected', 'unit', 'barangay_name', 'is_finalized', 'created_at'])
                ->groupBy('truck_id')
            : collect();

        $todayStr = now()->toDateString();
        $trucks = $allTrucks->map(function ($truck) use ($driverRecords, $logsByTruck, $todayStr) {
            $driverRec = $truck->driver_id ? $driverRecords->get($truck->driver_id) : null;
            $effectiveDriverStatus = $truck->status === 'on_route'
                ? 'on_route'
                : ($truck->status === 'maintenance' ? 'maintenance' : ($driverRec?->status ?? 'available'));
            $timestamp = $driverRec?->status_updated_at?->toIso8601String()
                ?? ($truck->updated_at?->toIso8601String() ?? now()->toIso8601String());

            $statusLabel = match ($effectiveDriverStatus) {
                'on_route' => 'On Route',
                'maintenance' => 'Maintenance',
                'inactive' => 'Inactive',
                default => 'Available',
            };

            $logs = $logsByTruck->get($truck->id, collect());

            $totalTons = 0.0;
            $todayTons = 0.0;
            $pendingCount = 0;
            foreach ($logs as $l) {
                $tons = CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit);
                $totalTons += $tons;
                if (!$l->is_finalized) {
                    $pendingCount++;
                }
                if ($l->created_at && $l->created_at->toDateString() === $todayStr) {
                    $todayTons += $tons;
                }
            }

            $latestLog = $logs->first();
            $effectiveLocation = trim((string) ($truck->current_location ?? ''));
            if ($effectiveLocation === '' && $latestLog && !empty($latestLog->barangay_name)) {
                $effectiveLocation = (string) $latestLog->barangay_name;
            }

            $maxCapTons = ($truck->capacity_tons !== null && (float) $truck->capacity_tons > 0)
                ? round((float) $truck->capacity_tons, 2)
                : null;
            $curLoadTons = $truck->current_load_tons !== null ? round((float) $truck->current_load_tons, 2) : 0.0;
            $fillPct = ($maxCapTons !== null && $maxCapTons > 0)
                ? (int) min(100, max(0, round(($curLoadTons / $maxCapTons) * 100)))
                : null;

            return [
                'truck_id' => $truck->id,
                'truck_number' => $truck->truck_number,
                'plate_number' => $truck->plate_number,
                'truck_type' => $truck->truck_type,
                'capacity' => $truck->capacity,
                'capacity_tons' => $maxCapTons,
                'max_capacity_tons' => $maxCapTons,
                'current_load_tons' => $curLoadTons,
                'fill_percentage' => $fillPct,
                'capacity_missing' => ($maxCapTons === null && empty(trim((string) ($truck->capacity ?? '')))),
                'operating_zone' => $truck->operating_zone ?: $truck->driver?->assigned_zone,
                'current_location' => $effectiveLocation !== '' ? $effectiveLocation : null,
                'current_location_source' => $truck->current_location_source ?: ($effectiveLocation !== '' ? 'driver_input' : null),
                'location_updated_at' => $truck->location_updated_at?->toIso8601String(),
                'total_weight_collected' => round($totalTons, 2),
                'today_weight_collected' => round($todayTons, 2),
                'pending_logs_count' => $pendingCount,
                'last_collection_total_tons' => $truck->last_collection_total_tons !== null ? round((float) $truck->last_collection_total_tons, 2) : null,
                'last_collection_completed_at' => $truck->last_collection_completed_at?->toIso8601String(),
                'operating_status' => $truck->status,
                'contractor_id' => $truck->contractor_id,
                'contractor_name' => $truck->contractor?->company_name ?? 'CLENRO In-House Fleet',
                'driver_id' => $truck->driver_id,
                'driver_name' => $truck->driver?->name ?? 'Unassigned Driver',
                'driver_email' => $truck->driver?->email,
                'driver_employee_code' => $truck->driver?->employee_code,
                'driver_phone' => $truck->driver?->phone,
                'driver_status' => $effectiveDriverStatus,
                'status_label' => $statusLabel,
                'status_updated_at' => $timestamp,
            ];
        });

        $authUser = $request->user();
        $myTruck = $authUser
            ? $trucks->firstWhere('driver_id', $authUser->id)
            : null;

        return response()->json([
            'success' => true,
            'my_truck' => $myTruck,
            'drivers' => $trucks->values(),
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GET AVAILABLE / ASSIGNABLE VEHICLES FOR AUTHENTICATED DRIVER (Batch 4)
    |--------------------------------------------------------------------------
    */
    public function availableVehiclesForDriver(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $vehicles = Truck::where(function ($q) use ($authUser) {
                $q->where('driver_id', $authUser->id)
                  ->orWhere(function ($sub) {
                      $sub->whereNull('driver_id')
                          ->where('status', 'available');
                  });
            })
            ->orderByRaw('CASE WHEN driver_id = ? THEN 0 ELSE 1 END', [$authUser->id])
            ->orderBy('truck_number')
            ->get()
            ->map(function (Truck $t) use ($authUser) {
                $maxCapTons = ($t->capacity_tons !== null && (float) $t->capacity_tons > 0)
                    ? round((float) $t->capacity_tons, 2)
                    : null;
                $curLoad = $t->current_load_tons !== null ? round((float) $t->current_load_tons, 2) : 0.0;
                $fillPct = ($maxCapTons !== null && $maxCapTons > 0)
                    ? (int) min(100, max(0, round(($curLoad / $maxCapTons) * 100)))
                    : null;

                return [
                    'id' => $t->id,
                    'truck_id' => $t->id,
                    'truck_number' => $t->truck_number,
                    'plate_number' => $t->plate_number,
                    'truck_type' => $t->truck_type,
                    'capacity' => $t->capacity,
                    'capacity_tons' => $maxCapTons,
                    'max_capacity_tons' => $maxCapTons,
                    'current_load_tons' => $curLoad,
                    'fill_percentage' => $fillPct,
                    'capacity_missing' => ($maxCapTons === null && empty(trim((string) ($t->capacity ?? '')))),
                    'status' => $t->status,
                    'operating_zone' => $t->operating_zone,
                    'is_assigned_to_me' => (int) ($t->driver_id ?? 0) === (int) $authUser->id,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'vehicles' => $vehicles,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SELECT VEHICLE FOR AUTHENTICATED DRIVER (Batch 4)
    |--------------------------------------------------------------------------
    */
    public function selectDriverVehicle(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'truck_id' => 'required|integer|exists:trucks,id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $targetTruck = Truck::find($request->input('truck_id'));
        if (!$targetTruck) {
            return response()->json(['success' => false, 'message' => 'Vehicle not found.'], 404);
        }

        // Prevent unauthorized reassignment of another driver's vehicle
        if ($targetTruck->driver_id !== null && (int) $targetTruck->driver_id !== (int) $authUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'This vehicle is already assigned to another driver.',
            ], 403);
        }

        if (in_array(strtolower((string) $targetTruck->status), ['maintenance', 'inactive'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'This vehicle is not available for operation.',
            ], 422);
        }

        // Prevent switching vehicles while currently on an active route
        $currentTruck = Truck::where('driver_id', $authUser->id)->first();
        if ($currentTruck && (int) $currentTruck->id !== (int) $targetTruck->id && strtolower((string) $currentTruck->status) === 'on_route') {
            return response()->json([
                'success' => false,
                'message' => 'Complete your active collection run before switching vehicles.',
            ], 422);
        }

        DB::transaction(function () use ($authUser, $currentTruck, $targetTruck) {
            if ($currentTruck && (int) $currentTruck->id !== (int) $targetTruck->id) {
                $currentTruck->driver_id = null;
                $currentTruck->save();
            }
            $targetTruck->driver_id = $authUser->id;
            $targetTruck->save();
        });

        ActivityLog::record(
            'driver.vehicle_selected',
            "{$authUser->name} selected vehicle {$targetTruck->truck_number} ({$targetTruck->plate_number}).",
            $targetTruck
        );

        $targetTruck->refresh();
        $maxCapTons = ($targetTruck->capacity_tons !== null && (float) $targetTruck->capacity_tons > 0)
            ? round((float) $targetTruck->capacity_tons, 2)
            : null;
        $curLoad = $targetTruck->current_load_tons !== null ? round((float) $targetTruck->current_load_tons, 2) : 0.0;
        $fillPct = ($maxCapTons !== null && $maxCapTons > 0)
            ? (int) min(100, max(0, round(($curLoad / $maxCapTons) * 100)))
            : null;

        return response()->json([
            'success' => true,
            'message' => 'Vehicle selected successfully.',
            'truck' => [
                'truck_id' => $targetTruck->id,
                'truck_number' => $targetTruck->truck_number,
                'plate_number' => $targetTruck->plate_number,
                'truck_type' => $targetTruck->truck_type,
                'capacity' => $targetTruck->capacity,
                'capacity_tons' => $maxCapTons,
                'max_capacity_tons' => $maxCapTons,
                'current_load_tons' => $curLoad,
                'fill_percentage' => $fillPct,
                'operating_status' => $targetTruck->status,
                'driver_id' => $targetTruck->driver_id,
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE DRIVER GARBAGE CAPACITY / FILL LEVEL (Batch 4)
    |--------------------------------------------------------------------------
    | Strictly updates current_load_tons based on the vehicle's database
    | capacity_tons. Drivers can NEVER modify maximum capacity_tons.
    |--------------------------------------------------------------------------
    */
    public function updateDriverGarbageCapacity(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'fill_percentage' => 'required|numeric|min:0|max:100',
            'truck_id' => 'nullable|integer|exists:trucks,id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $truck = $request->filled('truck_id')
            ? Truck::find($request->input('truck_id'))
            : Truck::where('driver_id', $authUser->id)->first();

        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'No vehicle is currently assigned to your account.',
            ], 404);
        }

        // Strict ownership check: drivers can only update their own assigned vehicle
        $userRoles = $authUser->roles()->pluck('name')->map(fn ($r) => strtolower((string) $r))->all();
        $isAdmin = count(array_intersect($userRoles, ['super_admin', 'admin', 'barangay_admin'])) > 0;
        if (!$isAdmin && (int) ($truck->driver_id ?? 0) !== (int) $authUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update another driver\'s vehicle capacity.',
            ], 403);
        }

        $maxCapTons = ($truck->capacity_tons !== null && (float) $truck->capacity_tons > 0)
            ? round((float) $truck->capacity_tons, 2)
            : null;

        if ($maxCapTons === null) {
            return response()->json([
                'success' => false,
                'message' => 'Vehicle maximum capacity is not configured in the database. Please contact Super Admin.',
            ], 422);
        }

        $fillPct = round((float) $request->input('fill_percentage'), 1);
        $newLoadTons = round($maxCapTons * ($fillPct / 100), 2);

        $truck->current_load_tons = $newLoadTons;
        $truck->save();

        // Sync capacity_overloaded flag on active ongoing route if present
        CollectionRoute::where('truck_id', $truck->id)
            ->whereIn('status', ['ongoing', 'in_progress'])
            ->update(['capacity_overloaded' => $fillPct >= 95]);

        ActivityLog::record(
            'driver.garbage_capacity_updated',
            "{$authUser->name} updated {$truck->truck_number} garbage fill level to {$fillPct}% ({$newLoadTons} / {$maxCapTons} tons).",
            $truck
        );

        return response()->json([
            'success' => true,
            'message' => 'Garbage capacity updated successfully.',
            'truck_id' => $truck->id,
            'truck_number' => $truck->truck_number,
            'max_capacity_tons' => $maxCapTons,
            'current_load_tons' => $newLoadTons,
            'fill_percentage' => (int) round($fillPct),
            'updated_at' => now()->toIso8601String(),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE TRUCK
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $input = $request->all();
        if (isset($input['truck_number']) && is_string($input['truck_number'])) {
            $input['truck_number'] = strtoupper(preg_replace('/\s+/', ' ', trim($input['truck_number'])));
        }
        if (isset($input['plate_number']) && is_string($input['plate_number'])) {
            $input['plate_number'] = strtoupper(preg_replace('/\s+/', ' ', trim($input['plate_number'])));
        }

        $validator = Validator::make($input, [
            'truck_number' => 'required|string|max:255|unique:trucks,truck_number',
            'plate_number' => 'required|string|max:255|unique:trucks,plate_number',
            'driver_id' => 'nullable|exists:users,id',
            'contractor_id' => 'nullable|exists:contractors,id',
            'truck_type' => 'nullable|string|max:255',
            'capacity' => 'nullable|string|max:120',
            'capacity_tons' => 'nullable|numeric|min:0.1|max:50',
            'crew_size' => 'nullable|integer|min:1|max:20',
            'operating_zone' => 'nullable|string|max:160',
            'current_location' => 'nullable|string|max:255',
            'status' => 'nullable|in:available,on_route,maintenance,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please check the truck information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Normalized alphanumeric plate check (blocks "KAL 101" when "KAL-101" exists)
        $normPlate = preg_replace('/[^A-Z0-9]/', '', (string) $input['plate_number']);
        $dupPlate = Truck::get(['id', 'truck_number', 'plate_number'])
            ->first(fn (Truck $t) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $t->plate_number)) === $normPlate);
        if ($dupPlate) {
            $msg = "Plate number \"{$input['plate_number']}\" conflicts with existing truck {$dupPlate->truck_number} ({$dupPlate->plate_number}).";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['plate_number' => [$msg]],
            ], 422);
        }

        // Strict 1-Truck = 1-Driver enforcement
        $driverId = !empty($input['driver_id']) ? (int) $input['driver_id'] : null;
        if ($driverId) {
            if ($conflict = $this->validateSingleTruckDriverAssignment($driverId, null)) {
                return $conflict;
            }
        }

        $initialCurrentLoc = trim((string) ($input['current_location'] ?? ''));
        $capacityText = $input['capacity'] ?? null;
        $capacityTons = Truck::parseCapacityTons($capacityText, $input['truck_type'] ?? null, $input['capacity_tons'] ?? null);

        $truck = Truck::create([
            'truck_number' => $input['truck_number'],
            'plate_number' => $input['plate_number'],
            'qr_code' => 'KK-TRK-' . strtoupper(preg_replace('/[^A-Z0-9]/', '', $input['truck_number'])) . '-' . strtoupper(preg_replace('/[^A-Z0-9]/', '', $input['plate_number'])),
            'driver_id' => $driverId,
            'contractor_id' => !empty($input['contractor_id']) ? (int) $input['contractor_id'] : null,
            'truck_type' => $input['truck_type'] ?? null,
            'capacity' => $capacityText ?: (round($capacityTons * 2, 1) . " m³ (Approx. {$capacityTons} MT)"),
            'capacity_tons' => $capacityTons,
            'crew_size' => isset($input['crew_size']) && (int) $input['crew_size'] > 0
                ? (int) $input['crew_size']
                : ($capacityTons <= 1.2 ? 1 : ($capacityTons <= 3.5 ? 2 : 3)),
            'operating_zone' => $input['operating_zone'] ?? null,
            'current_location' => $initialCurrentLoc !== '' ? $initialCurrentLoc : null,
            'current_location_source' => $initialCurrentLoc !== '' ? 'driver_input' : null,
            'location_updated_at' => $initialCurrentLoc !== '' ? now() : null,
            'status' => $input['status'] ?? 'available',
        ]);

        $truck->load(['driver:id,name,email,employee_code,phone,assigned_zone', 'contractor:id,contractor_code,company_name']);

        ActivityLog::record(
            'truck.created',
            "Added truck {$truck->truck_number} ({$truck->plate_number}).",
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

        $input = $request->all();
        if (isset($input['truck_number']) && is_string($input['truck_number'])) {
            $input['truck_number'] = strtoupper(preg_replace('/\s+/', ' ', trim($input['truck_number'])));
        }
        if (isset($input['plate_number']) && is_string($input['plate_number'])) {
            $input['plate_number'] = strtoupper(preg_replace('/\s+/', ' ', trim($input['plate_number'])));
        }

        $validator = Validator::make($input, [
            'truck_number' => 'sometimes|required|string|max:255|unique:trucks,truck_number,' . $id,
            'plate_number' => 'sometimes|required|string|max:255|unique:trucks,plate_number,' . $id,
            'driver_id' => 'nullable|exists:users,id',
            'contractor_id' => 'nullable|exists:contractors,id',
            'truck_type' => 'nullable|string|max:255',
            'capacity' => 'nullable|string|max:120',
            'capacity_tons' => 'nullable|numeric|min:0.1|max:50',
            'crew_size' => 'nullable|integer|min:1|max:20',
            'operating_zone' => 'nullable|string|max:160',
            'current_location' => 'nullable|string|max:255',
            'status' => 'sometimes|required|in:available,on_route,maintenance,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please check the truck information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!empty($input['plate_number'])) {
            $normPlate = preg_replace('/[^A-Z0-9]/', '', (string) $input['plate_number']);
            $dupPlate = Truck::where('id', '!=', $truck->id)
                ->get(['id', 'truck_number', 'plate_number'])
                ->first(fn (Truck $t) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $t->plate_number)) === $normPlate);
            if ($dupPlate) {
                $msg = "Plate number \"{$input['plate_number']}\" conflicts with existing truck {$dupPlate->truck_number} ({$dupPlate->plate_number}).";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['plate_number' => [$msg]],
                ], 422);
            }
        }

        $payload = [];
        foreach (['truck_number', 'plate_number', 'driver_id', 'contractor_id', 'truck_type', 'capacity', 'capacity_tons', 'crew_size', 'operating_zone', 'current_location', 'status'] as $field) {
            if (array_key_exists($field, $input)) {
                $payload[$field] = $input[$field];
            }
        }

        if (array_key_exists('driver_id', $payload)) {
            $newDriverId = !empty($payload['driver_id']) ? (int) $payload['driver_id'] : null;
            if ($newDriverId) {
                if ($conflict = $this->validateSingleTruckDriverAssignment($newDriverId, (int) $truck->id)) {
                    return $conflict;
                }
            }
            $payload['driver_id'] = $newDriverId;
        }

        if (array_key_exists('contractor_id', $payload) && empty($payload['contractor_id'])) {
            $payload['contractor_id'] = null;
        }

        if (array_key_exists('capacity', $payload) || array_key_exists('capacity_tons', $payload) || array_key_exists('truck_type', $payload)) {
            $payload['capacity_tons'] = Truck::parseCapacityTons(
                $payload['capacity'] ?? $truck->capacity,
                $payload['truck_type'] ?? $truck->truck_type,
                $payload['capacity_tons'] ?? null
            );
        }

        if (array_key_exists('current_location', $payload)) {
            $trimmedLoc = trim((string) ($payload['current_location'] ?? ''));
            $payload['current_location'] = $trimmedLoc !== '' ? $trimmedLoc : null;
            if ($trimmedLoc !== '' && $trimmedLoc !== $truck->current_location) {
                $payload['current_location_source'] = 'driver_input';
                $payload['location_updated_at'] = now();
            }
        }

        if (($payload['status'] ?? null) === 'available') {
            $payload['operating_zone'] = null;
            CollectionRoute::where('truck_id', $truck->id)
                ->whereIn('status', ['ongoing', 'in_progress'])
                ->whereDate('collection_date', '<=', now()->toDateString())
                ->update(['status' => 'completed']);
        }

        $truck->update($payload);

        $truck->load(['driver:id,name,email,employee_code,phone,assigned_zone', 'contractor:id,contractor_code,company_name']);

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
            if ($request->status === 'available') {
                $truck->operating_zone = null;
            }
            $truck->save();

            if ($truck->driver_id) {
                Driver::where('user_id', $truck->driver_id)->update([
                    'status' => $request->status,
                    'status_updated_at' => now(),
                ]);
            }

            // Reconcile active routes on manual status override so dashboard never shows truck/route conflict
            if (in_array($request->status, ['maintenance', 'inactive'], true)) {
                CollectionRoute::where('truck_id', $truck->id)
                    ->whereIn('status', ['ongoing', 'in_progress'])
                    ->update(['status' => 'delayed']);
            } elseif ($request->status === 'available') {
                CollectionRoute::where('truck_id', $truck->id)
                    ->whereIn('status', ['ongoing', 'in_progress'])
                    ->whereDate('collection_date', '<=', now()->toDateString())
                    ->update(['status' => 'completed']);
                CollectionRoute::where('truck_id', $truck->id)
                    ->whereIn('status', ['ongoing', 'in_progress'])
                    ->whereDate('collection_date', '>', now()->toDateString())
                    ->update(['status' => 'scheduled']);
            }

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

    /**
     * Save field / weighbridge disposal weight from Monitor Truck and calibrate CLENRO Historical DSS data.
     */
    public function storeWeight(Request $request, $id = null)
    {
        $rawLocation = $request->input('location_zone', $request->input('barangay_name'));
        $rawAmount = $request->input('amount_collected', $request->input('estimated_tonnage'));

        $validator = Validator::make(array_merge($request->all(), [
            'resolved_location' => $rawLocation,
            'resolved_amount' => $rawAmount,
        ]), [
            'resolved_location' => 'required|string|max:120',
            'resolved_amount' => 'required|numeric|min:0.01|max:50000',
            'unit' => 'nullable|string|in:tons,kg,volume_cu_m',
            'truck_id' => 'nullable|integer',
            'plate_number' => 'nullable|string|max:60',
            'truck_number' => 'nullable|string|max:60',
            'waste_type' => 'nullable|string|max:100',
            'incident_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please verify disposal weight inputs.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $truckId = $id ?: $request->input('truck_id');
        $truck = null;
        if ($truckId) {
            $truck = Truck::find($truckId);
        }
        if (!$truck && $request->filled('plate_number')) {
            $truck = Truck::where('plate_number', trim((string) $request->input('plate_number')))->first();
        }
        if (!$truck && $request->filled('truck_number')) {
            $truck = Truck::where('truck_number', trim((string) $request->input('truck_number')))->first();
        }
        if (!$truck) {
            $truck = Truck::first();
        }

        $authUser = $request->user();
        $driverId = $truck?->driver_id ?? $authUser?->id ?? User::orderBy('id')->value('id');
        [$locationZone] = CollectionDssSyncService::normalizeLocationZone((string) $rawLocation);

        $barangay = Barangay::where('name', $locationZone)
            ->orWhere('name', 'like', "%{$locationZone}%")
            ->first();

        $incidentDate = $request->filled('incident_date')
            ? \Carbon\Carbon::parse($request->input('incident_date'))
            : now();
        $unit = $request->input('unit', 'tons');
        $wasteType = $request->input('waste_type')
            ?: (str_contains(strtolower($locationZone), 'market') ? 'Commercial Market' : 'Residual');

        $notes = trim((string) $request->input('notes', ''))
            ?: 'Weighbridge disposal haul verified at Sanitary Landfill';

        $log = DB::transaction(function () use ($driverId, $truck, $barangay, $locationZone, $rawAmount, $unit, $wasteType, $notes, $incidentDate, $authUser) {
            $created = CollectionLog::create([
                'driver_id' => $driverId,
                'truck_id' => $truck?->id,
                'barangay_id' => $barangay?->id,
                'barangay_name' => $locationZone,
                'amount_collected' => (float) $rawAmount,
                'unit' => $unit,
                'waste_type' => $wasteType,
                'notes' => $notes,
                'idempotency_key' => 'wgt-' . Str::uuid(),
                'is_finalized' => true,
                'finalized_at' => $incidentDate,
                'server_timestamp' => $incidentDate,
            ]);

            CollectionLogAudit::create([
                'collection_log_id' => $created->id,
                'user_id' => $authUser?->id ?? $driverId,
                'action' => 'FINALIZED',
                'old_values' => null,
                'new_values' => [
                    'amount_collected' => (float) $rawAmount,
                    'unit' => $unit,
                    'barangay_name' => $locationZone,
                    'waste_type' => $wasteType,
                    'notes' => $notes,
                ],
                'reason' => 'Logged & weighed from Monitor Truck command center',
                'created_at' => now(),
            ]);

            if ($truck && $locationZone !== '') {
                $truck->operating_zone = $locationZone;
                $truck->current_location = $locationZone;
                $truck->current_location_source = 'disposal_log';
                $truck->location_updated_at = $incidentDate;
                $truck->save();
            }

            if ($truck) {
                $allTruckLogs = CollectionLog::where('truck_id', $truck->id)->get(['amount_collected', 'unit']);
                $sumTons = $allTruckLogs->reduce(
                    fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
                    0.0
                );
                $truck->last_collection_total_tons = round($sumTons, 2);
                $truck->last_collection_completed_at = $incidentDate;
                $truck->save();
            }

            return $created;
        });

        $pileupReport = null;
        try {
            $pileupReport = CollectionDssSyncService::syncCollectionLog($log, 'Monitor Truck Weighbridge');
        } catch (\Throwable) {
        }

        $log->load([
            'driver:id,name,email,employee_code,phone',
            'truck:id,truck_number,plate_number,truck_type,operating_zone',
            'audits',
            'pileupReport',
        ]);

        ActivityLog::record(
            'truck.weight_logged',
            "Saved {$rawAmount} {$unit} disposal weight for {$locationZone}" . ($truck ? " ({$truck->truck_number} · {$truck->plate_number})" : '') . '.',
            $log
        );

        return response()->json([
            'success' => true,
            'message' => 'Disposal weight saved and calibrated with CLENRO Historical Data.',
            'data' => $log,
            'pileup_report' => $pileupReport,
        ], 201);
    }

    /**
     * List recent disposal weight logs for Weighbridge management.
     */
    public function listWeights(Request $request)
    {
        $limit = max(1, min(150, (int) $request->query('limit', 50)));
        $query = CollectionLog::with([
            'truck:id,truck_number,plate_number,truck_type',
            'driver:id,name',
        ])
            ->orderByDesc('server_timestamp')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('truck_id')) {
            $query->where('truck_id', (int) $request->query('truck_id'));
        }

        $logs = $query->limit($limit)->get()->map(function (CollectionLog $log) {
            return [
                'id' => $log->id,
                'truck_id' => $log->truck_id,
                'truck_number' => $log->truck?->truck_number,
                'plate_number' => $log->truck?->plate_number,
                'truck_type' => $log->truck?->truck_type,
                'driver_id' => $log->driver_id,
                'driver_name' => $log->driver?->name ?: 'CLENRO Field Crew',
                'barangay_name' => $log->barangay_name,
                'amount_collected' => round((float) $log->amount_collected, 2),
                'unit' => $log->unit ?: 'tons',
                'tons' => CollectionDssSyncService::toMetricTons((float) $log->amount_collected, $log->unit),
                'waste_type' => $log->waste_type ?: 'Residual',
                'notes' => $log->notes,
                'is_finalized' => (bool) $log->is_finalized,
                'created_at' => ($log->server_timestamp ?? $log->created_at)?->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }

    /**
     * Update an existing disposal weight log and keep truck totals + Historical DSS synced.
     */
    public function updateWeight(Request $request, $logId)
    {
        $log = CollectionLog::find($logId);
        if (!$log) {
            return response()->json([
                'success' => false,
                'message' => 'Weight log not found.',
            ], 404);
        }

        $rawLocation = $request->input('location_zone', $request->input('barangay_name', $log->barangay_name));
        $rawAmount = $request->input('amount_collected', $request->input('estimated_tonnage', $log->amount_collected));

        $validator = Validator::make(array_merge($request->all(), [
            'resolved_location' => $rawLocation,
            'resolved_amount' => $rawAmount,
        ]), [
            'resolved_location' => 'required|string|max:120',
            'resolved_amount' => 'required|numeric|min:0.01|max:50000',
            'unit' => 'nullable|string|in:tons,kg,volume_cu_m',
            'truck_id' => 'nullable|integer|exists:trucks,id',
            'waste_type' => 'nullable|string|max:100',
            'incident_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please verify updated weight log inputs.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $oldTruckId = $log->truck_id;
        $newTruck = $request->filled('truck_id')
            ? Truck::find((int) $request->input('truck_id'))
            : ($log->truck_id ? Truck::find($log->truck_id) : null);

        [$locationZone] = CollectionDssSyncService::normalizeLocationZone((string) $rawLocation);
        $barangay = Barangay::where('name', $locationZone)
            ->orWhere('name', 'like', "%{$locationZone}%")
            ->first();

        $incidentDate = $request->filled('incident_date')
            ? \Carbon\Carbon::parse($request->input('incident_date'))
            : ($log->server_timestamp ?? $log->created_at ?? now());
        $unit = $request->input('unit', $log->unit ?: 'tons');
        $wasteType = trim((string) $request->input('waste_type', $log->waste_type ?: 'Residual')) ?: 'Residual';
        $notes = $request->has('notes')
            ? (trim((string) $request->input('notes', '')) ?: 'Updated via Monitor Truck Weighbridge')
            : $log->notes;

        $authUser = $request->user();
        $driverId = $newTruck?->driver_id ?? $log->driver_id ?? $authUser?->id ?? User::orderBy('id')->value('id');
        $oldValues = [
            'truck_id' => $log->truck_id,
            'barangay_name' => $log->barangay_name,
            'amount_collected' => (float) $log->amount_collected,
            'unit' => $log->unit,
            'waste_type' => $log->waste_type,
            'notes' => $log->notes,
        ];

        $this->withAdminWeightOverride(function () use ($log, $driverId, $newTruck, $barangay, $locationZone, $rawAmount, $unit, $wasteType, $notes, $incidentDate, $authUser, $oldValues, $oldTruckId) {
            DB::transaction(function () use ($log, $driverId, $newTruck, $barangay, $locationZone, $rawAmount, $unit, $wasteType, $notes, $incidentDate, $authUser, $oldValues, $oldTruckId) {
                CollectionLog::withoutEvents(function () use ($log, $driverId, $newTruck, $barangay, $locationZone, $rawAmount, $unit, $wasteType, $notes, $incidentDate) {
                    $log->forceFill([
                        'driver_id' => $driverId,
                        'truck_id' => $newTruck?->id,
                        'barangay_id' => $barangay?->id,
                        'barangay_name' => $locationZone,
                        'amount_collected' => (float) $rawAmount,
                        'unit' => $unit,
                        'waste_type' => $wasteType,
                        'notes' => $notes,
                        'server_timestamp' => $incidentDate,
                        'finalized_at' => $log->is_finalized ? $incidentDate : $log->finalized_at,
                    ])->save();
                });

                CollectionLogAudit::create([
                    'collection_log_id' => $log->id,
                    'user_id' => $authUser?->id ?? $driverId,
                    'action' => 'ADMIN_EDITED',
                    'old_values' => $oldValues,
                    'new_values' => [
                        'truck_id' => $newTruck?->id,
                        'barangay_name' => $locationZone,
                        'amount_collected' => (float) $rawAmount,
                        'unit' => $unit,
                        'waste_type' => $wasteType,
                        'notes' => $notes,
                    ],
                    'reason' => 'Updated from Monitor Truck Weighbridge',
                    'created_at' => now(),
                ]);

                if ($newTruck && $locationZone !== '') {
                    $newTruck->operating_zone = $locationZone;
                    $newTruck->current_location = $locationZone;
                    $newTruck->current_location_source = 'disposal_log';
                    $newTruck->location_updated_at = $incidentDate;
                    $newTruck->save();
                }

                $this->recalculateTruckWeightTotals($newTruck);
                if ($oldTruckId && (!$newTruck || (int) $oldTruckId !== (int) $newTruck->id)) {
                    $this->recalculateTruckWeightTotals(Truck::find($oldTruckId));
                }
            });
        });

        $pileupReport = null;
        try {
            $pileupReport = CollectionDssSyncService::syncCollectionLog($log->fresh(), 'Monitor Truck Weighbridge (Edited)');
        } catch (\Throwable) {
        }

        $log->load([
            'driver:id,name,email,employee_code,phone',
            'truck:id,truck_number,plate_number,truck_type,operating_zone',
            'audits',
            'pileupReport',
        ]);

        ActivityLog::record(
            'truck.weight_updated',
            "Updated disposal weight log #{$log->id} ({$rawAmount} {$unit} · {$locationZone}).",
            $log
        );

        return response()->json([
            'success' => true,
            'message' => 'Disposal weight log updated and synced with CLENRO Historical Data.',
            'data' => $log,
            'pileup_report' => $pileupReport,
        ]);
    }

    /**
     * Delete a disposal weight log and recalculate affected truck totals + Historical DSS records.
     */
    public function destroyWeight(Request $request, $logId)
    {
        $log = CollectionLog::with('truck:id,truck_number,plate_number')->find($logId);
        if (!$log) {
            return response()->json([
                'success' => false,
                'message' => 'Weight log not found.',
            ], 404);
        }

        $truckId = $log->truck_id;
        $summary = "{$log->amount_collected} {$log->unit} · {$log->barangay_name}" . ($log->truck ? " ({$log->truck->truck_number})" : '');

        $this->withAdminWeightOverride(function () use ($log, $truckId) {
            DB::transaction(function () use ($log, $truckId) {
                ClenroPileupReport::where('collection_log_id', $log->id)->delete();
                CollectionLogAudit::where('collection_log_id', $log->id)->delete();
                CollectionLog::withoutEvents(function () use ($log) {
                    $log->delete();
                });

                if ($truckId) {
                    $this->recalculateTruckWeightTotals(Truck::find($truckId));
                }
            });
        });

        ActivityLog::record(
            'truck.weight_deleted',
            "Deleted disposal weight log #{$logId} ({$summary})."
        );

        return response()->json([
            'success' => true,
            'message' => 'Disposal weight log deleted and fleet totals recalculated.',
        ]);
    }

    private function withAdminWeightOverride(callable $callback): mixed
    {
        $isMysql = DB::getDriverName() === 'mysql';
        if ($isMysql) {
            DB::statement('SET @kk_admin_weight_override = 1');
        }
        try {
            return $callback();
        } finally {
            if ($isMysql) {
                DB::statement('SET @kk_admin_weight_override = 0');
            }
        }
    }

    private function recalculateTruckWeightTotals(?Truck $truck): void
    {
        if (!$truck) {
            return;
        }
        $logs = CollectionLog::where('truck_id', $truck->id)
            ->orderByDesc('server_timestamp')
            ->orderByDesc('created_at')
            ->get(['amount_collected', 'unit', 'finalized_at', 'server_timestamp', 'created_at', 'is_finalized']);

        $sumTons = $logs->reduce(
            fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
            0.0
        );
        $latest = $logs->first();
        $truck->last_collection_total_tons = $logs->isEmpty() ? null : round($sumTons, 2);
        $truck->last_collection_completed_at = $latest ? ($latest->finalized_at ?? $latest->server_timestamp ?? $latest->created_at) : null;
        $truck->save();
    }


    /*
    |--------------------------------------------------------------------------
    | DELETE TRUCK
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

        $number = $truck->truck_number;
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

    /**
     * Enforce strict 1-Truck = 1-Driver integrity (prevent driver duplication across multiple trucks).
     */
    private function validateSingleTruckDriverAssignment(int $driverId, ?int $ignoreTruckId)
    {
        $driverUser = User::with('roles:id,name')->find($driverId);
        if (!$driverUser) {
            return response()->json([
                'success' => false,
                'message' => 'Selected driver account does not exist.',
                'errors' => ['driver_id' => ['Selected driver account does not exist.']],
            ], 422);
        }

        if ($driverUser->is_archived) {
            $msg = "Driver {$driverUser->name} is archived and cannot be assigned to a truck.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['driver_id' => [$msg]],
            ], 422);
        }

        $conflictTruck = Truck::where('driver_id', $driverId)
            ->when($ignoreTruckId, fn ($q) => $q->where('id', '!=', $ignoreTruckId))
            ->first();

        if ($conflictTruck) {
            $msg = "Driver {$driverUser->name} is already assigned to {$conflictTruck->truck_number} ({$conflictTruck->plate_number}). Unassign them first to enforce 1 Truck = 1 Driver.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['driver_id' => [$msg]],
            ], 422);
        }

        return null;
    }
}
