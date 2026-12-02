<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\CollectionLog;
use App\Models\CollectionLogAudit;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\CollectionSchedule;
use App\Models\Notification;
use App\Models\Report;
use App\Models\Truck;
use App\Models\User;
use App\Services\CollectionDssSyncService;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CollectionRouteController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET FORM OPTIONS (Vehicles, Personnel, Barangays)
    |--------------------------------------------------------------------------
    */
    public function options()
    {
        $todayStr = Carbon::now('Asia/Manila')->toDateString();
        $absentIds = Attendance::whereDate('date', $todayStr)
            ->whereIn('status', ['absent', 'on_leave'])
            ->where('is_archived', false)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $trucks = Truck::with('driver:id,name,email,personnel_status,is_archived,employee_code')
            ->orderBy('id')
            ->get()
            ->map(function (Truck $t) use ($absentIds) {
                $drv = $t->driver;
                $drvStatus = strtolower((string) ($drv?->personnel_status ?? 'active'));
                $drvAbsent = $drv ? in_array((int) $drv->id, $absentIds, true) : false;
                $drvAvail = $drv
                    && !$drv->is_archived
                    && !in_array($drvStatus, ['on_leave', 'inactive', 'maintenance'], true)
                    && !$drvAbsent;
                $truckAvail = !in_array($t->status ?? 'available', ['maintenance', 'inactive'], true);
                $capTons = $t->capacity_tons !== null && (float) $t->capacity_tons > 0
                    ? (float) $t->capacity_tons
                    : Truck::parseCapacityTons($t->capacity, $t->truck_type);

                return [
                    'id' => $t->id,
                    'truck_number' => $t->truck_number,
                    'plate_number' => $t->plate_number,
                    'truck_type' => $t->truck_type ?? 'Compactor Truck',
                    'capacity' => $t->capacity ?: "12 m³ (Approx. {$capTons} MT)",
                    'capacity_tons' => round($capTons, 2),
                    'crew_size' => (int) ($t->crew_size ?: 3),
                    'operating_zone' => $t->operating_zone,
                    'status' => $t->status ?? 'available',
                    'driver_id' => $t->driver_id,
                    'driver_name' => $drv?->name ?? 'Unassigned',
                    'driver_status' => $drvAbsent ? 'absent_today' : ($drv ? $drvStatus : 'unassigned'),
                    'is_driver_available' => $drvAvail,
                    'is_ready_for_dispatch' => $truckAvail && $drvAvail,
                    'label' => "{$t->truck_number} ({$t->plate_number})",
                ];
            });

        $truckByDriver = Truck::whereNotNull('driver_id')->pluck('id', 'driver_id');

        $personnel = User::where('is_archived', false)
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['driver']);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'employee_code', 'personnel_status', 'assigned_zone'])
            ->map(function (User $u) use ($absentIds, $truckByDriver) {
                $st = strtolower((string) ($u->personnel_status ?: 'active'));
                $isAbsent = in_array((int) $u->id, $absentIds, true);
                $isAvail = !in_array($st, ['on_leave', 'inactive', 'maintenance'], true) && !$isAbsent;
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'employee_code' => $u->employee_code,
                    'personnel_status' => $isAbsent ? 'absent_today' : $st,
                    'assigned_truck_id' => $truckByDriver[$u->id] ?? null,
                    'is_available' => $isAvail,
                ];
            });

        $barangays = Barangay::where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'code', 'description'])
            ->unique('name')
            ->values();

        return response()->json([
            'success' => true,
            'vehicles' => $trucks,
            'personnel' => $personnel,
            'barangays' => $barangays,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GET COLLECTION ROUTES (Website Admin, Driver Mobile, Resident Mobile)
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $query = CollectionRoute::with([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        $caller = $request->user();
        if ($caller && $caller->barangay_id) {
            $caller->loadMissing('roles:id,name');
            $isSuperAdmin = $caller->roles->contains('name', 'super_admin');
            $isBarangayAdmin = $caller->roles->whereIn('name', ['admin', 'barangay_admin'])->isNotEmpty();
            if ($isBarangayAdmin && !$isSuperAdmin) {
                $brgyId = (int) $caller->barangay_id;
                $brgyName = Barangay::where('id', $brgyId)->value('name');
                $query->where(function ($q) use ($brgyId, $brgyName) {
                    $q->where('barangay_id', $brgyId);
                    if ($brgyName) {
                        $q->orWhereHas('stops', fn ($sq) => $sq->where('location_name', 'like', "%{$brgyName}%"));
                    }
                });
            }
        }

        if ($request->filled('status') && strtolower($request->status) !== 'all') {
            $statusParam = strtolower(trim($request->status));
            if ($statusParam === 'scheduled' || $statusParam === 'pending') {
                $query->whereIn('status', ['scheduled', 'pending']);
            } elseif ($statusParam === 'ongoing' || $statusParam === 'in_progress') {
                $query->whereIn('status', ['ongoing', 'in_progress']);
            } else {
                $query->where('status', $statusParam);
            }
        }

        // Filter by Assigned Driver / Truck (for Driver Mobile Module)
        $driverId = $request->input('driver_id') ?? $request->input('assigned_personnel_id');
        $truckId = $request->input('truck_id');
        $plateNumber = $request->input('plate_number');

        if ($driverId || $truckId || $plateNumber) {
            $query->where(function ($q) use ($driverId, $truckId, $plateNumber) {
                if ($driverId) {
                    $q->orWhere('assigned_personnel_id', (int) $driverId)
                      ->orWhereHas('truck', function ($tq) use ($driverId) {
                          $tq->where('driver_id', (int) $driverId);
                      });
                }
                if ($truckId) {
                    $q->orWhere('truck_id', (int) $truckId);
                }
                if ($plateNumber) {
                    $q->orWhereHas('truck', function ($tq) use ($plateNumber) {
                        $tq->where('plate_number', $plateNumber)
                           ->orWhere('truck_number', $plateNumber);
                    });
                }
            });
        }

        // Filter by Barangay (matches primary barangay_id OR any stop in collection_route_stops)
        $matchingIds = ScheduleController::resolveBarangayFilterIds($request);
        if (!empty($matchingIds)) {
            $barangayNames = Barangay::whereIn('id', $matchingIds)->pluck('name')->toArray();
            $query->where(function ($q) use ($matchingIds, $barangayNames) {
                $q->whereIn('barangay_id', $matchingIds);
                if (!empty($barangayNames)) {
                    $q->orWhereHas('stops', function ($sq) use ($barangayNames) {
                        $sq->where(function ($inner) use ($barangayNames) {
                            foreach ($barangayNames as $bName) {
                                $inner->orWhere('location_name', $bName)
                                      ->orWhere('location_name', 'like', $bName . ' %')
                                      ->orWhere('location_name', 'like', '% ' . $bName);
                            }
                        });
                    });
                }
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('collection_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('collection_date', '<=', $request->date_to);
        }

        $routes = $query
            ->orderByDesc('collection_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (CollectionRoute $route) {
                return self::enrichRouteItem($route);
            });

        return response()->json([
            'success' => true,
            'message' => 'Collection routes retrieved successfully.',
            'timezone' => 'Asia/Manila',
            'count' => $routes->count(),
            'routes' => $routes,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE COLLECTION ROUTE (Website Admin / CLENRO Dashboard)
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
    {
        $normalizedTime = self::parseTo24HourTime($request->input('start_time'));
        $rawStops = $request->input('collection_stops', $request->input('route_stops', []));
        $stopCount = is_array($rawStops) ? max(1, count($rawStops)) : 1;

        // Support travel_duration_minutes + collection_duration_minutes OR stop_duration_minutes
        $defaultStopMins = (int) $request->input('stop_duration_minutes', 20);
        if ($request->filled('collection_duration_minutes') && !$request->filled('stop_duration_minutes')) {
            $defaultStopMins = max(5, (int) round(((int) $request->input('collection_duration_minutes')) / $stopCount));
        }

        $parsedStops = self::normalizeStopsInput($rawStops, $defaultStopMins);

        $payload = $request->all();
        if ($normalizedTime !== null) {
            $payload['start_time'] = $normalizedTime;
        }
        $payload['collection_stops'] = $parsedStops;
        if (isset($payload['status'])) {
            $payload['status'] = self::normalizeStatusValue($payload['status']);
        }

        // Resolve canonical barangay_id in DB (from request or first barangay stop)
        $resolvedIds = ScheduleController::resolveBarangayFilterIds($request);
        if (!empty($resolvedIds)) {
            $payload['barangay_id'] = $resolvedIds[0];
        } elseif (!empty($parsedStops[0]['name'])) {
            $firstStopBrgy = self::resolveBarangayFromStopName($parsedStops[0]['name']);
            if ($firstStopBrgy) {
                $payload['barangay_id'] = $firstStopBrgy->id;
            }
        }

        if (empty($payload['barangay_id'])) {
            $payload['barangay_id'] = Barangay::orderBy('id')->value('id') ?? 1;
        } else {
            $existsBrgy = Barangay::find($payload['barangay_id']);
            if (!$existsBrgy) {
                $byName = Barangay::where('name', 'Barangay ' . (int) $payload['barangay_id'])->orderBy('id')->first();
                if ($byName) {
                    $payload['barangay_id'] = $byName->id;
                }
            }
        }

        if (empty($payload['truck_id'])) {
            $authDriverTruckId = $request->user()
                ? Truck::where('driver_id', $request->user()->id)->value('id')
                : null;
            $payload['truck_id'] = $authDriverTruckId ?? Truck::orderBy('id')->value('id') ?? 1;
        }

        $validator = Validator::make($payload, [
            'route_name' => 'nullable|string|max:255',
            'truck_id' => 'required|exists:trucks,id',
            'assigned_personnel_id' => 'nullable|exists:users,id',
            'barangay_id' => 'required|exists:barangays,id',
            'start_location' => 'required|string|min:2|max:255',
            'end_location' => 'required|string|min:2|max:255',
            'collection_stops' => 'required|array|min:1',
            'collection_stops.*.name' => 'required|string|min:1|max:255',
            'distance_km' => 'nullable|numeric|min:0.5|max:500',
            'travel_duration_minutes' => 'nullable|integer|min:5|max:1440',
            'collection_duration_minutes' => 'nullable|integer|min:5|max:1440',
            'stop_duration_minutes' => 'nullable|integer|min:5|max:480',
            'estimated_duration_minutes' => 'nullable|integer|min:10|max:1440',
            'collection_date' => 'required|date',
            'start_time' => ['required', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'status' => 'nullable|in:scheduled,ongoing,completed,delayed,pending,in_progress,cancelled',
            'notes' => 'nullable|string',
        ], [
            'start_location.required' => 'Starting location is required.',
            'end_location.required' => 'Destination / end location is required.',
            'collection_stops.required' => 'At least one barangay collection stop is required.',
            'collection_stops.min' => 'Please add at least one barangay collection stop along the route.',
            'start_time.required' => 'Starting time is required.',
            'start_time.regex' => 'Invalid starting time format. Use HH:MM (e.g. 09:00) or 9:00 AM.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please check the collection route information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Compute travel_duration_minutes & distance_km
        $travelMins = isset($payload['travel_duration_minutes']) && (int) $payload['travel_duration_minutes'] > 0
            ? (int) $payload['travel_duration_minutes']
            : null;
        $distanceKm = isset($payload['distance_km']) && (float) $payload['distance_km'] > 0
            ? (float) $payload['distance_km']
            : ($travelMins !== null ? round($travelMins / 4, 2) : 30.0);

        $stopDurationMins = $defaultStopMins;

        // Calculate explicit total duration if travel_duration_minutes or estimated_duration_minutes is given
        $explicitDuration = null;
        if (isset($payload['estimated_duration_minutes']) && (int) $payload['estimated_duration_minutes'] > 0) {
            $explicitDuration = (int) $payload['estimated_duration_minutes'];
        } elseif ($travelMins !== null) {
            $collectionMins = isset($payload['collection_duration_minutes']) && (int) $payload['collection_duration_minutes'] > 0
                ? (int) $payload['collection_duration_minutes']
                : array_sum(array_map(fn ($s) => (int) ($s['duration_minutes'] ?? $stopDurationMins), $parsedStops));
            $explicitDuration = $travelMins + $collectionMins;
        }

        $calc = self::calculateRouteSchedule(
            $payload['start_location'],
            $payload['end_location'],
            $payload['start_time'],
            $parsedStops,
            $distanceKm,
            $stopDurationMins,
            $explicitDuration
        );

        // Resolve assigned personnel from truck's 1:1 paired driver (enforce 1 Truck + 1 Driver)
        $truck = Truck::with('driver:id,name,personnel_status,is_archived')->find($payload['truck_id']);
        $assignedPersonnelId = !empty($payload['assigned_personnel_id']) ? (int) $payload['assigned_personnel_id'] : null;
        $isSubstitute = $request->boolean('is_substitute', false) || $request->filled('substitute_reason');
        $substituteReason = trim((string) $request->input('substitute_reason', '')) ?: null;
        $originalDriverId = null;

        if (!$assignedPersonnelId) {
            if ($truck && $truck->driver_id) {
                $assignedPersonnelId = (int) $truck->driver_id;
            } elseif ($request->user() && $request->user()->roles()->where('name', 'driver')->exists()) {
                $assignedPersonnelId = (int) $request->user()->id;
            }
        } elseif ($truck && $truck->driver_id && (int) $truck->driver_id !== $assignedPersonnelId && $isSubstitute) {
            $originalDriverId = (int) $truck->driver_id;
        }

        $targetDateStr = Carbon::parse($payload['collection_date'], 'Asia/Manila')->toDateString();
        $targetShift = trim((string) $request->input('shift', '')) ?: self::deriveShiftFromTime($calc['start_time_24']);

        if ($constraintErr = $this->validateDispatchConstraints(
            $truck,
            $assignedPersonnelId,
            $targetDateStr,
            $calc['start_time_24'],
            $calc['estimated_arrival_24'],
            null,
            $isSubstitute,
            $payload['status'] ?? 'scheduled'
        )) {
            return $constraintErr;
        }

        $route = DB::transaction(function () use ($payload, $calc, $distanceKm, $stopDurationMins, $assignedPersonnelId, $originalDriverId, $substituteReason, $targetDateStr, $targetShift, $request) {
            $created = CollectionRoute::create([
                'route_name' => $payload['route_name'] ?? null,
                'truck_id' => $payload['truck_id'],
                'assigned_personnel_id' => $assignedPersonnelId,
                'original_driver_id' => $originalDriverId,
                'substitute_reason' => $substituteReason,
                'barangay_id' => $payload['barangay_id'],
                'start_location' => trim($payload['start_location']),
                'end_location' => trim($payload['end_location']),
                'collection_stops' => $calc['stops'],
                'distance_km' => $distanceKm,
                'stop_duration_minutes' => $stopDurationMins,
                'estimated_duration_minutes' => $calc['estimated_duration_minutes'],
                'estimated_duration' => $calc['estimated_duration'],
                'collection_date' => $targetDateStr,
                'start_time' => $calc['start_time_24'] . ':00',
                'shift' => $targetShift,
                'end_time' => $calc['estimated_arrival_24'] . ':00',
                'estimated_arrival_time' => $calc['estimated_arrival_24'] . ':00',
                'status' => $payload['status'] ?? 'scheduled',
                'is_manual_override' => $request->boolean('is_manual_override', false),
                'override_reason' => trim((string) $request->input('override_reason', '')) ?: null,
                'notes' => $payload['notes'] ?? null,
            ]);

            self::syncRelationalStops($created, $calc['stops']);
            self::syncSchedulesAndNotifications($created, 'created');

            return $created;
        });

        $route->load([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        try {
            ActivityLog::record(
                'collection_route.created',
                "Scheduled collection route #{$route->id} ({$route->start_location} to {$route->end_location}) on {$route->collection_date}.",
                $route
            );
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Collection route created and synchronized with Driver and Resident schedules.',
            'route' => self::enrichRouteItem($route),
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | GET SINGLE COLLECTION ROUTE
    |--------------------------------------------------------------------------
    */
    public function show($id)
    {
        $route = CollectionRoute::with([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ])->find($id);

        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'route' => self::enrichRouteItem($route),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE COLLECTION ROUTE (Website Admin / CLENRO Dashboard)
    |--------------------------------------------------------------------------
    */
    public function update(Request $request, $id)
    {
        $route = CollectionRoute::with('stops')->find($id);

        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        $payload = $request->all();

        if ($request->has('start_time')) {
            $normalizedTime = self::parseTo24HourTime($request->input('start_time'));
            $payload['start_time'] = $normalizedTime ?? 'INVALID_TIME';
        }

        $stopDurationMins = isset($payload['stop_duration_minutes'])
            ? (int) $payload['stop_duration_minutes']
            : ((int) ($route->stop_duration_minutes ?: 20));

        if ($request->has('collection_stops') || $request->has('route_stops')) {
            $rawStops = $request->input('collection_stops', $request->input('route_stops', []));
            $stopCount = is_array($rawStops) ? max(1, count($rawStops)) : 1;
            if ($request->filled('collection_duration_minutes') && !$request->filled('stop_duration_minutes')) {
                $stopDurationMins = max(5, (int) round(((int) $request->input('collection_duration_minutes')) / $stopCount));
            }
            $payload['collection_stops'] = self::normalizeStopsInput($rawStops, $stopDurationMins);
        }

        if (isset($payload['status'])) {
            $payload['status'] = self::normalizeStatusValue($payload['status']);
        }

        if (!empty($payload['barangay_id'])) {
            $existsBrgy = Barangay::find($payload['barangay_id']);
            if (!$existsBrgy) {
                $byName = Barangay::where('name', 'Barangay ' . (int) $payload['barangay_id'])->first();
                if ($byName) {
                    $payload['barangay_id'] = $byName->id;
                }
            }
        }

        $validator = Validator::make($payload, [
            'route_name' => 'nullable|string|max:255',
            'truck_id' => 'sometimes|required|exists:trucks,id',
            'assigned_personnel_id' => 'nullable|exists:users,id',
            'barangay_id' => 'sometimes|required|exists:barangays,id',
            'start_location' => 'sometimes|required|string|min:2|max:255',
            'end_location' => 'sometimes|required|string|min:2|max:255',
            'collection_stops' => 'sometimes|required|array|min:1',
            'collection_stops.*.name' => 'required_with:collection_stops|string|min:1|max:255',
            'distance_km' => 'nullable|numeric|min:0.5|max:500',
            'travel_duration_minutes' => 'nullable|integer|min:5|max:1440',
            'collection_duration_minutes' => 'nullable|integer|min:5|max:1440',
            'stop_duration_minutes' => 'nullable|integer|min:5|max:480',
            'estimated_duration_minutes' => 'nullable|integer|min:10|max:1440',
            'collection_date' => 'sometimes|required|date',
            'start_time' => ['sometimes', 'required', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'status' => 'sometimes|required|in:scheduled,ongoing,completed,delayed,pending,in_progress,cancelled',
            'notes' => 'nullable|string',
        ], [
            'start_location.required' => 'Starting location cannot be empty.',
            'end_location.required' => 'Destination / end location cannot be empty.',
            'collection_stops.min' => 'Route must contain at least one barangay collection stop.',
            'start_time.regex' => 'Invalid starting time format. Use HH:MM (e.g. 09:00) or 9:00 AM.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please check the collection route information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $startLocation = $payload['start_location'] ?? ($route->start_location ?: 'Dispatch Point');
        $endLocation = $payload['end_location'] ?? ($route->end_location ?: 'Waste Disposal Facility');
        $startTime = $payload['start_time'] ?? substr((string) ($route->getRawOriginal('start_time') ?: '09:00:00'), 0, 5);

        $travelMins = isset($payload['travel_duration_minutes']) && (int) $payload['travel_duration_minutes'] > 0
            ? (int) $payload['travel_duration_minutes']
            : null;
        $distanceKm = isset($payload['distance_km'])
            ? (float) $payload['distance_km']
            : ($travelMins !== null ? round($travelMins / 4, 2) : ((float) ($route->distance_km ?: 30.0)));

        $existingStops = is_array($route->collection_stops) && count($route->collection_stops) > 0
            ? self::normalizeStopsInput($route->collection_stops, $stopDurationMins)
            : self::normalizeStopsInput(['Barangay 1', 'Barangay 2', 'Barangay 3'], $stopDurationMins);

        $stopsToUse = $payload['collection_stops'] ?? $existingStops;

        $explicitDuration = null;
        if (isset($payload['estimated_duration_minutes']) && (int) $payload['estimated_duration_minutes'] > 0) {
            $explicitDuration = (int) $payload['estimated_duration_minutes'];
        } elseif ($travelMins !== null) {
            $collectionMins = isset($payload['collection_duration_minutes']) && (int) $payload['collection_duration_minutes'] > 0
                ? (int) $payload['collection_duration_minutes']
                : array_sum(array_map(fn ($s) => (int) ($s['duration_minutes'] ?? $stopDurationMins), $stopsToUse));
            $explicitDuration = $travelMins + $collectionMins;
        } elseif (
            !isset($payload['distance_km']) &&
            !isset($payload['stop_duration_minutes']) &&
            !isset($payload['collection_stops']) &&
            $route->estimated_duration_minutes
        ) {
            $explicitDuration = (int) $route->estimated_duration_minutes;
        }

        $calc = self::calculateRouteSchedule(
            $startLocation,
            $endLocation,
            $startTime,
            $stopsToUse,
            $distanceKm,
            $stopDurationMins,
            $explicitDuration
        );

        $targetTruckId = array_key_exists('truck_id', $payload) ? (int) $payload['truck_id'] : (int) $route->truck_id;
        $targetTruck = Truck::with('driver:id,name,personnel_status,is_archived')->find($targetTruckId);
        $targetDriverId = array_key_exists('assigned_personnel_id', $payload)
            ? (!empty($payload['assigned_personnel_id']) ? (int) $payload['assigned_personnel_id'] : ($targetTruck?->driver_id ? (int) $targetTruck->driver_id : null))
            : ($route->assigned_personnel_id ?: ($targetTruck?->driver_id ? (int) $targetTruck->driver_id : null));
        $targetDateStr = !empty($payload['collection_date'])
            ? Carbon::parse($payload['collection_date'], 'Asia/Manila')->toDateString()
            : ($route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : Carbon::now('Asia/Manila')->toDateString());
        $targetStatus = $payload['status'] ?? $route->status ?? 'scheduled';
        $isSubstitute = $request->boolean('is_substitute', false) || $request->filled('substitute_reason');

        if ($constraintErr = $this->validateDispatchConstraints(
            $targetTruck,
            $targetDriverId,
            $targetDateStr,
            $calc['start_time_24'],
            $calc['estimated_arrival_24'],
            (int) $route->id,
            $isSubstitute,
            $targetStatus
        )) {
            return $constraintErr;
        }

        $oldDateStr = $route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : null;
        $oldBarangayIds = self::extractRouteBarangayIds($route);

        DB::transaction(function () use ($route, $payload, $calc, $startLocation, $endLocation, $distanceKm, $stopDurationMins, $targetDriverId, $targetDateStr, $oldDateStr, $oldBarangayIds, $request) {
            $updateData = [
                'start_location' => trim($startLocation),
                'end_location' => trim($endLocation),
                'collection_stops' => $calc['stops'],
                'distance_km' => $distanceKm,
                'stop_duration_minutes' => $stopDurationMins,
                'estimated_duration_minutes' => $calc['estimated_duration_minutes'],
                'estimated_duration' => $calc['estimated_duration'],
                'start_time' => $calc['start_time_24'] . ':00',
                'shift' => trim((string) $request->input('shift', '')) ?: self::deriveShiftFromTime($calc['start_time_24']),
                'end_time' => $calc['estimated_arrival_24'] . ':00',
                'estimated_arrival_time' => $calc['estimated_arrival_24'] . ':00',
                'assigned_personnel_id' => $targetDriverId,
            ];

            foreach (['route_name', 'truck_id', 'barangay_id', 'status', 'notes'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $updateData[$field] = $payload[$field];
                }
            }

            if ($request->filled('substitute_reason')) {
                $updateData['substitute_reason'] = trim((string) $request->input('substitute_reason'));
                if (!$route->original_driver_id && $route->assigned_personnel_id && (int) $route->assigned_personnel_id !== (int) $targetDriverId) {
                    $updateData['original_driver_id'] = $route->assigned_personnel_id;
                }
            }

            if (!empty($payload['collection_date'])) {
                $updateData['collection_date'] = $targetDateStr;
            }

            $route->update($updateData);
            self::syncRelationalStops($route, $calc['stops']);
            if ($oldDateStr && $oldDateStr !== $targetDateStr) {
                self::cleanupStaleSchedulesForDate($oldBarangayIds, $oldDateStr, (int) $route->id);
            }
            self::syncSchedulesAndNotifications($route, 'updated');
        });

        $route->refresh()->load([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        try {
            ActivityLog::record(
                'collection_route.updated',
                "Updated collection route #{$route->id}.",
                $route
            );
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Collection route updated and synchronized.',
            'route' => self::enrichRouteItem($route),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DRIVER ROUTE PROGRESS, WASTE LOGGING & ISSUE REPORTING
    |--------------------------------------------------------------------------
    */
    public function progress(Request $request, $id)
    {
        $route = CollectionRoute::with(['truck', 'assignedPersonnel', 'stops'])->find($id);

        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        $action = strtolower(trim((string) $request->input('action', 'update_status')));
        $stops = is_array($route->collection_stops) ? $route->collection_stops : [];
        $nowManila = Carbon::now('Asia/Manila');
        $newStatus = $route->status;
        $notes = $route->notes ?? '';
        $eventLabel = 'updated';

        // Verify driver route ownership when caller is strictly a field driver
        $authUser = $request->user();
        if ($authUser && in_array($action, ['start_route', 'complete_stop', 'record_waste', 'complete_route'], true)) {
            $roleNames = $authUser->roles()->pluck('name')->map(fn ($r) => strtolower((string) $r))->all();
            $isAdmin = !empty(array_intersect($roleNames, ['super_admin', 'admin', 'barangay_admin']));
            if (!$isAdmin) {
                $assignedDriverId = $route->assigned_personnel_id ?: $route->truck?->driver_id;
                if ($assignedDriverId && (int) $assignedDriverId !== (int) $authUser->id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not the assigned driver for this collection route.',
                    ], 403);
                }
            }
        }

        if ($action === 'start_route') {
            $newStatus = 'ongoing';
            $eventLabel = 'started';
            if ($route->truck) {
                $route->truck->update(['status' => 'on_route']);
            }
        } elseif ($action === 'complete_stop' || $action === 'record_waste') {
            $stopOrder = $request->input('stop_order');
            $stopName = trim((string) $request->input('stop_name', ''));
            $tonnage = $request->input('waste_tonnage', $request->input('amount_collected'));
            $category = trim((string) $request->input('waste_category', $request->input('waste_type', 'Residual')));
            $stopCompleted = $request->boolean('completed', $action === 'complete_stop');

            // Enforce sequential stop order when completing a stop
            if ($stopCompleted && count($stops) > 1) {
                $targetIdx = null;
                foreach ($stops as $idx => $s) {
                    $isMatch = ($stopOrder !== null && (int) ($s['stop_order'] ?? ($idx + 1)) === (int) $stopOrder)
                        || ($stopName !== '' && strcasecmp((string) ($s['name'] ?? ''), $stopName) === 0);
                    if ($isMatch) {
                        $targetIdx = $idx;
                        break;
                    }
                }
                if ($targetIdx !== null && $targetIdx > 0) {
                    for ($prev = 0; $prev < $targetIdx; $prev++) {
                        if (strtolower((string) ($stops[$prev]['status'] ?? 'pending')) !== 'completed') {
                            $prevOrder = (int) ($stops[$prev]['stop_order'] ?? ($prev + 1));
                            $prevName = $stops[$prev]['name'] ?? "Stop #{$prevOrder}";
                            return response()->json([
                                'success' => false,
                                'message' => "Please complete Stop #{$prevOrder} ({$prevName}) before completing Stop #" . ($targetIdx + 1) . ".",
                            ], 422);
                        }
                    }
                }
            }

            $matchedStopName = $stopName;
            foreach ($stops as $idx => $s) {
                $isMatch = ($stopOrder !== null && (int) ($s['stop_order'] ?? ($idx + 1)) === (int) $stopOrder)
                    || ($stopName !== '' && strcasecmp((string) ($s['name'] ?? ''), $stopName) === 0);
                if ($isMatch) {
                    $matchedStopName = $s['name'] ?? $stopName;
                    if ($stopCompleted) {
                        $stops[$idx]['status'] = 'completed';
                        $stops[$idx]['completed_at'] = $nowManila->format('g:i A');
                    }
                    if ($tonnage !== null && $tonnage !== '') {
                        $stops[$idx]['waste_tonnage'] = (float) $tonnage;
                        $stops[$idx]['waste_category'] = $category ?: 'Residual';
                    }
                }
            }

            // Also record in CollectionLog table if tonnage was submitted
            if ($tonnage !== null && (float) $tonnage > 0) {
                $stopBrgy = self::resolveBarangayFromStopName($matchedStopName) ?: $route->barangay;
                $driverId = $request->input('driver_id')
                    ?? $route->assigned_personnel_id
                    ?? $route->truck?->driver_id
                    ?? User::orderBy('id')->value('id');

                try {
                    $log = CollectionLog::create([
                        'driver_id' => $driverId,
                        'truck_id' => $route->truck_id,
                        'barangay_id' => $stopBrgy?->id ?? $route->barangay_id,
                        'barangay_name' => $stopBrgy?->name ?? ($matchedStopName ?: 'Barangay 1'),
                        'amount_collected' => (float) $tonnage,
                        'unit' => $request->input('unit', 'tons'),
                        'waste_type' => $category ?: 'Residual',
                        'notes' => "Recorded via Route #{$route->id} ({$route->route_name}) at {$matchedStopName}",
                        'idempotency_key' => 'route-' . $route->id . '-stop-' . ($stopOrder ?? md5($matchedStopName)) . '-' . $nowManila->timestamp,
                        'is_finalized' => false,
                        'server_timestamp' => $nowManila,
                    ]);
                    CollectionLogAudit::create([
                        'collection_log_id' => $log->id,
                        'user_id' => $request->user()?->id ?? $driverId,
                        'action' => 'CREATED',
                        'old_values' => null,
                        'new_values' => [
                            'amount_collected' => (float) $tonnage,
                            'unit' => $request->input('unit', 'tons'),
                            'barangay_name' => $log->barangay_name,
                            'waste_type' => $log->waste_type,
                        ],
                        'reason' => "Recorded via Route #{$route->id} stop progress",
                        'created_at' => $nowManila,
                    ]);
                    CollectionDssSyncService::syncCollectionLog($log, 'Mobile Route Stop Progress');
                } catch (\Throwable) {
                }
            }

            // Connect active route stop / disposal log to the truck's Current Location
            if ($route->truck && $matchedStopName !== '') {
                $route->truck->current_location = $matchedStopName;
                $route->truck->current_location_source = ($tonnage !== null && (float) $tonnage > 0) ? 'disposal_log' : 'route_stop';
                $route->truck->location_updated_at = $nowManila;
                $route->truck->save();
            }

            // Check if all stops are completed
            $allDone = count($stops) > 0 && collect($stops)->every(fn ($s) => ($s['status'] ?? '') === 'completed');
            if ($allDone) {
                $newStatus = 'completed';
                $eventLabel = 'completed';
                if ($route->truck) {
                    $pendingTruckLogs = CollectionLog::where('truck_id', $route->truck->id)
                        ->where('is_finalized', false)
                        ->get();
                    foreach ($pendingTruckLogs as $pLog) {
                        $pLog->is_finalized = true;
                        $pLog->finalized_at = $nowManila;
                        $pLog->save();
                        try {
                            CollectionDssSyncService::syncCollectionLog($pLog, 'Full Route Collection Completed');
                        } catch (\Throwable) {
                        }
                    }
                    $allTruckLogs = CollectionLog::where('truck_id', $route->truck->id)->get(['amount_collected', 'unit']);
                    $totalTons = $allTruckLogs->reduce(
                        fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
                        0.0
                    );
                    $route->truck->update([
                        'status' => 'available',
                        'last_collection_total_tons' => round($totalTons, 2),
                        'last_collection_completed_at' => $nowManila,
                    ]);
                }
            } elseif ($newStatus === 'scheduled' || $newStatus === 'pending') {
                $newStatus = 'ongoing';
            }
        } elseif ($action === 'report_issue' || $action === 'delay_route') {
            $issueType = trim((string) $request->input('issue_type', 'Operational Delay'));
            $issueDesc = trim((string) $request->input('issue_description', 'Driver reported an operational issue along the route.'));
            $stopName = trim((string) $request->input('stop_name', $route->start_location));
            $markDelayed = $request->boolean('mark_delayed', true);

            if ($markDelayed) {
                $newStatus = 'delayed';
                $eventLabel = 'delayed';
            }

            $issueLine = "[{$nowManila->format('g:i A')}] {$issueType} at {$stopName}: {$issueDesc}";
            $notes = trim($notes ? ($notes . "\n" . $issueLine) : $issueLine);

            // Save operational issue to reports table for Admin monitoring
            try {
                $reporterId = $request->input('driver_id')
                    ?? $route->assigned_personnel_id
                    ?? $route->truck?->driver_id
                    ?? User::orderBy('id')->value('id');
                $stopBrgy = self::resolveBarangayFromStopName($stopName);

                Report::create([
                    'user_id' => $reporterId,
                    'barangay_id' => $stopBrgy?->id ?? $route->barangay_id,
                    'title' => "[Driver Route Issue] {$issueType}",
                    'description' => "Route: " . ($route->route_name ?: "Route #{$route->id}") . " | Location: {$stopName} | Details: {$issueDesc}",
                    'location' => $stopName,
                    'status' => 'pending',
                ]);
            } catch (\Throwable) {
            }
        } elseif ($action === 'add_stop') {
            $newStopName = trim((string) $request->input('stop_name', $request->input('new_stop_name', '')));
            if ($newStopName === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide a barangay or location name to add.',
                ], 422);
            }
            $stopDuration = max(5, (int) $request->input('duration_minutes', $route->stop_duration_minutes ?: 20));
            $stops[] = [
                'stop_order' => count($stops) + 1,
                'name' => $newStopName,
                'location_name' => $newStopName,
                'duration_minutes' => $stopDuration,
                'status' => 'pending',
                'completed_at' => null,
                'waste_tonnage' => null,
                'waste_category' => null,
            ];
            $recalc = self::calculateRouteSchedule(
                $route->start_location ?: 'CLENRO Central Depot',
                $route->end_location ?: 'Pagalungan Sanitary Landfill Facility',
                substr((string) ($route->getRawOriginal('start_time') ?: '08:00:00'), 0, 5),
                $stops,
                (float) ($route->distance_km ?: 30.0),
                (int) ($route->stop_duration_minutes ?: 20)
            );
            $stops = $recalc['stops'];
            $route->estimated_duration_minutes = $recalc['estimated_duration_minutes'];
            $route->estimated_duration = $recalc['estimated_duration'];
            $route->end_time = $recalc['estimated_arrival_24'] . ':00';
            $route->estimated_arrival_time = $recalc['estimated_arrival_24'] . ':00';
            $eventLabel = 'updated';
        } elseif ($action === 'update_stop') {
            $stopOrder = $request->input('stop_order');
            $oldStopName = trim((string) $request->input('old_stop_name', $request->input('stop_name', '')));
            $newStopName = trim((string) $request->input('new_stop_name', ''));
            $removeStop = $request->boolean('remove', false);

            if (!$removeStop && $newStopName === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter the updated location name for this stop.',
                ], 422);
            }

            $matchedIdx = null;
            foreach ($stops as $idx => $s) {
                $isMatch = ($stopOrder !== null && (int) ($s['stop_order'] ?? ($idx + 1)) === (int) $stopOrder)
                    || ($oldStopName !== '' && strcasecmp((string) ($s['name'] ?? ''), $oldStopName) === 0);
                if ($isMatch) {
                    $matchedIdx = $idx;
                    break;
                }
            }

            if ($matchedIdx === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stop not found in this collection route.',
                ], 404);
            }

            if ($removeStop) {
                if (count($stops) <= 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Route must keep at least one collection stop.',
                    ], 422);
                }
                array_splice($stops, $matchedIdx, 1);
            } else {
                $stops[$matchedIdx]['name'] = $newStopName;
                $stops[$matchedIdx]['location_name'] = $newStopName;
            }

            $recalc = self::calculateRouteSchedule(
                $route->start_location ?: 'CLENRO Central Depot',
                $route->end_location ?: 'Pagalungan Sanitary Landfill Facility',
                substr((string) ($route->getRawOriginal('start_time') ?: '08:00:00'), 0, 5),
                array_values($stops),
                (float) ($route->distance_km ?: 30.0),
                (int) ($route->stop_duration_minutes ?: 20)
            );
            $stops = $recalc['stops'];
            $route->estimated_duration_minutes = $recalc['estimated_duration_minutes'];
            $route->estimated_duration = $recalc['estimated_duration'];
            $route->end_time = $recalc['estimated_arrival_24'] . ':00';
            $route->estimated_arrival_time = $recalc['estimated_arrival_24'] . ':00';
            $eventLabel = 'updated';
        } elseif ($action === 'complete_route') {
            $newStatus = 'completed';
            $eventLabel = 'completed';
            foreach ($stops as $idx => $s) {
                $stops[$idx]['status'] = 'completed';
                if (empty($stops[$idx]['completed_at'])) {
                    $stops[$idx]['completed_at'] = $nowManila->format('g:i A');
                }
            }
            if ($route->truck) {
                $pendingTruckLogs = CollectionLog::where('truck_id', $route->truck->id)
                    ->where('is_finalized', false)
                    ->get();
                foreach ($pendingTruckLogs as $pLog) {
                    $pLog->is_finalized = true;
                    $pLog->finalized_at = $nowManila;
                    $pLog->save();
                    try {
                        CollectionDssSyncService::syncCollectionLog($pLog, 'Full Route Collection Completed');
                    } catch (\Throwable) {
                    }
                }
                $allTruckLogs = CollectionLog::where('truck_id', $route->truck->id)->get(['amount_collected', 'unit']);
                $totalTons = $allTruckLogs->reduce(
                    fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
                    0.0
                );
                $route->truck->update([
                    'status' => 'available',
                    'last_collection_total_tons' => round($totalTons, 2),
                    'last_collection_completed_at' => $nowManila,
                ]);
            }
        } else {
            if ($request->filled('status')) {
                $newStatus = self::normalizeStatusValue($request->input('status'));
                $eventLabel = $newStatus;
            }
        }

        $route->update([
            'status' => $newStatus,
            'collection_stops' => $stops,
            'notes' => $notes,
        ]);

        if (in_array($action, ['add_stop', 'update_stop'], true)) {
            self::syncRelationalStops($route, $stops);
        }

        self::syncSchedulesAndNotifications($route, $eventLabel);

        // Automated Approaching-Vehicle Sector Alert (non-GPS stop-progression trigger)
        if (in_array($action, ['start_route', 'complete_stop'], true) && $newStatus !== 'completed') {
            $nextPendingStop = collect($stops)->first(fn ($s) => strtolower((string) ($s['status'] ?? 'pending')) !== 'completed');
            if ($nextPendingStop && !empty($nextPendingStop['name'])) {
                $nextStopName = (string) $nextPendingStop['name'];
                $nextBrgy = self::resolveBarangayFromStopName($nextStopName);
                if ($nextBrgy) {
                    $truckLabel = $route->truck?->plate_number
                        ? "Truck {$route->truck->plate_number}"
                        : 'The assigned collection truck';
                    $approachTitle = "Collection Truck Approaching {$nextBrgy->name}";
                    $approachMsg = "{$truckLabel} is now en route to {$nextStopName} ({$route->route_name}). Please prepare your waste for collection.";
                    try {
                        PushNotificationService::broadcast(
                            'truck',
                            $approachTitle,
                            $approachMsg,
                            ['barangay_id' => $nextBrgy->id, 'role' => 'resident'],
                            ['route_id' => $route->id, 'next_stop' => $nextStopName, 'event' => 'approaching_sector']
                        );
                    } catch (\Throwable) {
                    }
                }
            }
        }

        $route->refresh()->load([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Route progress updated and synchronized.',
            'route' => self::enrichRouteItem($route),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE COLLECTION ROUTE
    |--------------------------------------------------------------------------
    */
    public function destroy($id)
    {
        $route = CollectionRoute::find($id);

        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        $route->delete();

        try {
            ActivityLog::record(
                'collection_route.deleted',
                "Deleted collection route #{$id}."
            );
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Collection route deleted successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ROUTE SCHEDULE, TRAVEL TIME & TIMELINE CALCULATION ENGINE (Asia/Manila)
    |--------------------------------------------------------------------------
    */
    public static function calculateRouteSchedule(
        string $startLocation,
        string $endLocation,
        string $startTime24,
        array $normalizedStops,
        float $distanceKm = 30.0,
        int $defaultStopMins = 20,
        ?int $explicitTotalMins = null
    ): array {
        $cleanTime = self::parseTo24HourTime($startTime24) ?? '09:00';
        [$startHour, $startMin] = array_map('intval', explode(':', $cleanTime));
        $startTotalMins = ($startHour * 60) + $startMin;

        $stopCount = count($normalizedStops);
        // Base driving time derived from route distance (15 km/h urban speed => 4 mins per km)
        $travelDriveMins = max(10, (int) round($distanceKm * 4));

        $stopsTotalMins = 0;
        foreach ($normalizedStops as $idx => $s) {
            $dur = isset($s['duration_minutes']) && (int) $s['duration_minutes'] > 0
                ? (int) $s['duration_minutes']
                : $defaultStopMins;
            $normalizedStops[$idx]['duration_minutes'] = $dur;
            $normalizedStops[$idx]['stop_order'] = $idx + 1;
            $stopsTotalMins += $dur;
        }

        $totalDurationMinutes = ($explicitTotalMins !== null && $explicitTotalMins > 0)
            ? $explicitTotalMins
            : ($travelDriveMins + $stopsTotalMins);

        $totalDurationMinutes = max(15, $totalDurationMinutes);

        // Compute arrival offsets for each stop in order
        // For N stops across totalDurationMinutes, initial leg and final leg are each 1/(2N) of totalDurationMinutes
        // Example: 3 stops across 180 mins (3 hours) from 9:00 AM:
        // firstLeg = 30 mins (9:30 AM - Stop 1), Stop 2 = 90 mins (10:30 AM), Stop 3 = 150 mins (11:30 AM), End = 180 mins (12:00 PM)
        $stopOffsets = [];
        if ($stopCount === 1) {
            $stopOffsets[0] = (int) round($totalDurationMinutes / 2);
        } elseif ($stopCount >= 2) {
            $firstLeg = max(10, (int) round($totalDurationMinutes / ($stopCount * 2)));
            $lastLeg = $firstLeg;
            $middleSpan = max(0, $totalDurationMinutes - $firstLeg - $lastLeg);

            $interStopWeightTotal = 0;
            for ($i = 0; $i < $stopCount - 1; $i++) {
                $interStopWeightTotal += max(1, (int) $normalizedStops[$i]['duration_minutes']);
            }

            $stopOffsets[0] = $firstLeg;
            $runningWeight = 0;
            for ($i = 1; $i < $stopCount; $i++) {
                $runningWeight += max(1, (int) $normalizedStops[$i - 1]['duration_minutes']);
                $fraction = $interStopWeightTotal > 0 ? ($runningWeight / $interStopWeightTotal) : ($i / ($stopCount - 1));
                $stopOffsets[$i] = $firstLeg + (int) round($middleSpan * $fraction);
            }
        }

        $timeline = [];
        $timeline[] = [
            'step' => 0,
            'type' => 'start',
            'time' => self::formatMinutesTo12Hour($startTotalMins, false),
            'time_24' => self::formatMinutesTo24Hour($startTotalMins),
            'label' => 'Collection Starts',
            'location' => $startLocation,
            'display_text' => self::formatMinutesTo12Hour($startTotalMins, false) . ' – Collection Starts (' . $startLocation . ')',
            'crosses_midnight' => false,
        ];

        $enrichedStops = [];
        $prevOffset = 0;
        foreach ($normalizedStops as $idx => $stop) {
            $offsetMins = $stopOffsets[$idx] ?? (($idx + 1) * 30);
            $absMins = $startTotalMins + $offsetMins;
            $crossesMidnight = $absMins >= 1440;
            $time12 = self::formatMinutesTo12Hour($absMins, $crossesMidnight);
            $time24 = self::formatMinutesTo24Hour($absMins);
            $legTravelMins = max(5, $offsetMins - $prevOffset);
            $prevOffset = $offsetMins;

            $stopItem = [
                'stop_order' => $idx + 1,
                'name' => $stop['name'],
                'location_name' => $stop['name'],
                'duration_minutes' => (int) $stop['duration_minutes'],
                'travel_minutes' => $legTravelMins,
                'offset_minutes' => $offsetMins,
                'estimated_time' => $time24,
                'arrival_time' => $time12,
                'crosses_midnight' => $crossesMidnight,
                'status' => $stop['status'] ?? 'pending',
                'completed_at' => $stop['completed_at'] ?? null,
                'waste_tonnage' => $stop['waste_tonnage'] ?? null,
                'waste_category' => $stop['waste_category'] ?? null,
            ];
            $enrichedStops[] = $stopItem;

            $timeline[] = [
                'step' => $idx + 1,
                'type' => 'stop',
                'stop_order' => $idx + 1,
                'time' => $time12,
                'time_24' => $time24,
                'label' => $stop['name'],
                'location' => $stop['name'],
                'duration_minutes' => (int) $stop['duration_minutes'],
                'status' => $stop['status'] ?? 'pending',
                'completed_at' => $stop['completed_at'] ?? null,
                'waste_tonnage' => $stop['waste_tonnage'] ?? null,
                'waste_category' => $stop['waste_category'] ?? null,
                'display_text' => "{$time12} – {$stop['name']}",
                'crosses_midnight' => $crossesMidnight,
            ];
        }

        $arrivalAbsMins = $startTotalMins + $totalDurationMinutes;
        $arrivalCrossesMidnight = $arrivalAbsMins >= 1440;
        $arrival12 = self::formatMinutesTo12Hour($arrivalAbsMins, $arrivalCrossesMidnight);
        $arrival24 = self::formatMinutesTo24Hour($arrivalAbsMins);

        $timeline[] = [
            'step' => $stopCount + 1,
            'type' => 'end',
            'time' => $arrival12,
            'time_24' => $arrival24,
            'label' => 'Estimated Arrival at Final Destination',
            'location' => $endLocation,
            'display_text' => "{$arrival12} – Estimated Arrival at Final Destination ({$endLocation})",
            'crosses_midnight' => $arrivalCrossesMidnight,
        ];

        $effectiveTravelMins = max(10, $totalDurationMinutes - $stopsTotalMins);

        return [
            'start_time_24' => $cleanTime,
            'start_time_formatted' => self::formatMinutesTo12Hour($startTotalMins, false),
            'travel_duration_minutes' => $effectiveTravelMins,
            'travel_duration_formatted' => self::formatDurationLabel($effectiveTravelMins),
            'collection_duration_minutes' => $stopsTotalMins,
            'collection_duration_formatted' => self::formatDurationLabel($stopsTotalMins),
            'estimated_duration_minutes' => $totalDurationMinutes,
            'estimated_duration' => self::formatDurationLabel($totalDurationMinutes),
            'estimated_arrival_24' => $arrival24,
            'estimated_arrival_formatted' => $arrival12,
            'crosses_midnight' => $arrivalCrossesMidnight,
            'stops' => $enrichedStops,
            'timeline' => $timeline,
        ];
    }

    public static function formatDurationLabel(int $totalMinutes): string
    {
        $totalMinutes = max(1, $totalMinutes);
        $hours = intdiv($totalMinutes, 60);
        $mins = $totalMinutes % 60;

        if ($hours > 0 && $mins > 0) {
            $hLabel = $hours === 1 ? '1 hour' : "{$hours} hours";
            $mLabel = $mins === 1 ? '1 minute' : "{$mins} minutes";
            return "{$hLabel} and {$mLabel}";
        }
        if ($hours > 0) {
            return $hours === 1 ? '1 hour' : "{$hours} hours";
        }
        return $mins === 1 ? '1 minute' : "{$mins} minutes";
    }

    public static function formatMinutesTo24Hour(int $totalMinutes): string
    {
        $wrapped = (($totalMinutes % 1440) + 1440) % 1440;
        $h = intdiv($wrapped, 60);
        $m = $wrapped % 60;
        return sprintf('%02d:%02d', $h, $m);
    }

    public static function formatMinutesTo12Hour(int $totalMinutes, bool $includeNextDayBadge = false): string
    {
        $wrapped = (($totalMinutes % 1440) + 1440) % 1440;
        $h24 = intdiv($wrapped, 60);
        $m = $wrapped % 60;
        $ampm = $h24 >= 12 ? 'PM' : 'AM';
        $h12 = $h24 % 12;
        if ($h12 === 0) {
            $h12 = 12;
        }
        $formatted = sprintf('%d:%02d %s', $h12, $m, $ampm);
        if ($includeNextDayBadge && $totalMinutes >= 1440) {
            return "{$formatted} (+1 day)";
        }
        return $formatted;
    }

    public static function parseTo24HourTime($raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i', $str, $m)) {
            $hour = (int) $m[1];
            $min = (int) $m[2];
            $meridiem = strtoupper($m[3]);
            if ($hour < 1 || $hour > 12 || $min < 0 || $min > 59) {
                return null;
            }
            if ($meridiem === 'AM') {
                $hour = ($hour === 12) ? 0 : $hour;
            } else {
                $hour = ($hour === 12) ? 12 : ($hour + 12);
            }
            return sprintf('%02d:%02d', $hour, $min);
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $str, $m)) {
            $hour = (int) $m[1];
            $min = (int) $m[2];
            if ($hour < 0 || $hour > 23 || $min < 0 || $min > 59) {
                return null;
            }
            return sprintf('%02d:%02d', $hour, $min);
        }

        return null;
    }

    public static function normalizeStopsInput($rawStops, int $defaultDurationMins = 20): array
    {
        if (is_string($rawStops)) {
            $decoded = json_decode($rawStops, true);
            if (is_array($decoded)) {
                $rawStops = $decoded;
            } else {
                $rawStops = array_filter(array_map('trim', explode(',', $rawStops)));
            }
        }

        if (!is_array($rawStops)) {
            return [];
        }

        $result = [];
        foreach (array_values($rawStops) as $item) {
            if (is_string($item)) {
                $name = trim($item);
                if ($name !== '') {
                    $result[] = [
                        'stop_order' => count($result) + 1,
                        'name' => $name,
                        'duration_minutes' => $defaultDurationMins,
                        'status' => 'pending',
                    ];
                }
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? $item['location_name'] ?? $item['location'] ?? $item['label'] ?? ''));
                if ($name !== '') {
                    $dur = isset($item['duration_minutes']) && (int) $item['duration_minutes'] > 0
                        ? (int) $item['duration_minutes']
                        : $defaultDurationMins;
                    $result[] = [
                        'stop_order' => count($result) + 1,
                        'name' => $name,
                        'duration_minutes' => $dur,
                        'status' => $item['status'] ?? 'pending',
                        'completed_at' => $item['completed_at'] ?? null,
                        'waste_tonnage' => $item['waste_tonnage'] ?? null,
                        'waste_category' => $item['waste_category'] ?? null,
                    ];
                }
            }
        }

        return $result;
    }

    public static function normalizeStatusValue($rawStatus): string
    {
        $s = strtolower(trim((string) $rawStatus));
        return match ($s) {
            'scheduled', 'pending' => 'scheduled',
            'ongoing', 'in_progress', 'in progress', 'on_route' => 'ongoing',
            'completed', 'done' => 'completed',
            'delayed', 'late' => 'delayed',
            'cancelled', 'canceled' => 'cancelled',
            default => $s,
        };
    }

    public static function formatStatusDisplay(string $status): string
    {
        return match (strtolower(trim($status))) {
            'ongoing', 'in_progress' => 'Ongoing',
            'completed' => 'Completed',
            'delayed' => 'Delayed',
            'rescheduled' => 'Rescheduled',
            'cancelled' => 'Cancelled',
            default => 'Scheduled',
        };
    }

    public static function resolveBarangayFromStopName(string $stopName): ?Barangay
    {
        $clean = trim($stopName);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/barangay\s*(\d+)/i', $clean, $m)) {
            return Barangay::where('name', 'Barangay ' . (int) $m[1])->orderBy('id')->first();
        }
        return Barangay::where('name', $clean)->orderBy('id')->first();
    }

    protected static function syncRelationalStops(CollectionRoute $route, array $stops): void
    {
        CollectionRouteStop::where('collection_route_id', $route->id)->delete();
        foreach ($stops as $idx => $stop) {
            CollectionRouteStop::create([
                'collection_route_id' => $route->id,
                'stop_order' => $stop['stop_order'] ?? ($idx + 1),
                'location_name' => $stop['name'] ?? $stop['location_name'] ?? ('Stop ' . ($idx + 1)),
                'duration_minutes' => (int) ($stop['duration_minutes'] ?? 20),
                'travel_minutes' => (int) ($stop['travel_minutes'] ?? 20),
                'estimated_time' => isset($stop['estimated_time']) ? ($stop['estimated_time'] . ':00') : null,
            ]);
        }
    }

    protected static function syncSchedulesAndNotifications(CollectionRoute $route, string $eventType = 'updated'): void
    {
        try {
            $dateStr = $route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : Carbon::now('Asia/Manila')->toDateString();
            $dayName = Carbon::parse($dateStr)->format('l');
            $scheduleStatus = match (self::normalizeStatusValue($route->status)) {
                'completed' => 'completed',
                'ongoing' => 'in_progress',
                default => 'scheduled',
            };

            $stops = is_array($route->collection_stops) ? $route->collection_stops : [];
            $syncedBarangayIds = [];

            foreach ($stops as $stop) {
                $stopName = (string) ($stop['name'] ?? '');
                $brgy = self::resolveBarangayFromStopName($stopName);
                if ($brgy && !in_array($brgy->id, $syncedBarangayIds, true)) {
                    $syncedBarangayIds[] = $brgy->id;
                    $pickupTime = substr((string) ($stop['estimated_time'] ?? $route->getRawOriginal('start_time') ?? '09:00'), 0, 5);
                    CollectionSchedule::updateOrCreate(
                        [
                            'barangay_id' => $brgy->id,
                            'date' => $dateStr,
                        ],
                        [
                            'day' => $dayName,
                            'pickup_time' => $pickupTime,
                            'schedule_type' => 'regular',
                            'notes' => ($route->route_name ? "{$route->route_name}: " : '') . "{$route->start_location} → {$route->end_location}",
                            'active' => true,
                            'status' => $scheduleStatus,
                        ]
                    );
                }
            }

            if ($route->barangay_id && !in_array($route->barangay_id, $syncedBarangayIds, true)) {
                $syncedBarangayIds[] = $route->barangay_id;
                $startTime24 = substr((string) ($route->getRawOriginal('start_time') ?: '09:00:00'), 0, 5);
                CollectionSchedule::updateOrCreate(
                    [
                        'barangay_id' => $route->barangay_id,
                        'date' => $dateStr,
                    ],
                    [
                        'day' => $dayName,
                        'pickup_time' => $startTime24,
                        'schedule_type' => 'regular',
                        'notes' => ($route->route_name ? "{$route->route_name}: " : '') . "{$route->start_location} → {$route->end_location}",
                        'active' => true,
                        'status' => $scheduleStatus,
                    ]
                );
            }

            // Create Resident Notification for schedule updates
            $stopNamesList = implode(', ', array_map(fn ($s) => $s['name'] ?? '', $stops));
            $startFormatted = self::formatMinutesTo12Hour(
                ((int) substr((string) $route->getRawOriginal('start_time'), 0, 2)) * 60 +
                ((int) substr((string) $route->getRawOriginal('start_time'), 3, 2))
            );
            $arrivalFormatted = self::formatMinutesTo12Hour(
                ((int) substr((string) $route->getRawOriginal('estimated_arrival_time'), 0, 2)) * 60 +
                ((int) substr((string) $route->getRawOriginal('estimated_arrival_time'), 3, 2))
            );
            $statusDisplay = self::formatStatusDisplay($route->status);
            $routeTitle = $route->route_name ?: "Route #{$route->id}";

            $notifTitle = "Collection Schedule Update ({$statusDisplay})";
            $notifMessage = "{$routeTitle} ({$stopNamesList}) scheduled on {$dateStr} from {$startFormatted} to {$arrivalFormatted} is now {$statusDisplay}.";

            $targetUserId = User::orderBy('id')->value('id');
            if ($targetUserId) {
                Notification::create([
                    'user_id' => $targetUserId,
                    'title' => $notifTitle,
                    'message' => $notifMessage,
                    'type' => 'schedule',
                    'is_read' => false,
                ]);
            }

            foreach ($syncedBarangayIds as $bId) {
                try {
                    PushNotificationService::broadcast(
                        'schedule',
                        $notifTitle,
                        $notifMessage,
                        ['barangay_id' => $bId, 'role' => 'resident'],
                        ['route_id' => $route->id]
                    );
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ENRICH COLLECTION ROUTE WITH TIMELINE, STOPS, PERSONNEL, & VEHICLE
    |--------------------------------------------------------------------------
    */
    public static function enrichRouteItem(CollectionRoute $route): array
    {
        $data = $route->toArray();

        $barangayName = $route->barangay?->name ?? '';
        $brgyNum = 12;
        if (preg_match('/(\d+)/', $barangayName, $m)) {
            $brgyNum = (int) $m[1];
        } elseif ($route->barangay_id >= 1 && $route->barangay_id <= 40) {
            $brgyNum = (int) $route->barangay_id;
        }

        $routeDefs = TruckLocationController::getRouteDefinitions();
        $matchedRouteDef = null;
        foreach ($routeDefs as $def) {
            if (in_array($brgyNum, $def['barangays'], true)) {
                $matchedRouteDef = $def;
                break;
            }
        }
        if (!$matchedRouteDef && $route->truck) {
            foreach ($routeDefs as $def) {
                if (
                    $def['plate_number'] === $route->truck->plate_number ||
                    $def['truck_number'] === $route->truck->truck_number
                ) {
                    $matchedRouteDef = $def;
                    break;
                }
            }
        }
        if (!$matchedRouteDef) {
            $matchedRouteDef = $routeDefs[0];
        }

        $rawStart = $route->getRawOriginal('start_time') ?: '09:00:00';
        $startTime = substr((string) $rawStart, 0, 5);

        $startLocation = $route->start_location ?: 'Dispatch Point';
        $endLocation = $route->end_location ?: 'Waste Disposal Facility';
        $distanceKm = (float) ($route->distance_km ?: 30.0);
        $stopDurationMins = (int) ($route->stop_duration_minutes ?: 20);

        $rawStops = $route->collection_stops;
        if (empty($rawStops) && $route->relationLoaded('stops') && $route->stops->count() > 0) {
            $rawStops = $route->stops->map(fn ($s) => [
                'stop_order' => $s->stop_order,
                'name' => $s->location_name,
                'duration_minutes' => $s->duration_minutes,
            ])->toArray();
        }
        if (empty($rawStops)) {
            $rawStops = [
                ['stop_order' => 1, 'name' => 'Barangay 1', 'duration_minutes' => $stopDurationMins],
                ['stop_order' => 2, 'name' => 'Barangay 2', 'duration_minutes' => $stopDurationMins],
                ['stop_order' => 3, 'name' => 'Barangay 3', 'duration_minutes' => $stopDurationMins],
            ];
        } else {
            $rawStops = self::normalizeStopsInput($rawStops, $stopDurationMins);
        }

        $explicitDuration = $route->estimated_duration_minutes ? (int) $route->estimated_duration_minutes : null;
        $calc = self::calculateRouteSchedule(
            $startLocation,
            $endLocation,
            $startTime,
            $rawStops,
            $distanceKm,
            $stopDurationMins,
            $explicitDuration
        );

        $truck = $route->truck;
        $personnel = $route->assignedPersonnel ?: $truck?->driver;
        $now = Carbon::now('Asia/Manila');

        $waypoint = $matchedRouteDef['waypoints'][0] ?? [8.4760, 124.6470];
        // Per approved capstone scope: no live GPS tracking claims; route progress is driver-submitted
        $currentTruckLocation = [
            'gps_available' => false,
            'is_live' => false,
            'latitude' => (float) $waypoint[0],
            'longitude' => (float) $waypoint[1],
            'speed' => 0.0,
            'heading' => 0.0,
            'recorded_at' => null,
            'time_ago' => 'Driver-Submitted Progress',
            'area_label' => $matchedRouteDef['name'] ?? 'CDO Collection Corridor',
        ];

        $dateStr = $route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : $now->toDateString();
        $normalizedStatus = self::normalizeStatusValue($route->status ?: 'scheduled');
        $statusLabel = self::formatStatusDisplay($normalizedStatus);

        $completedStopsCount = collect($calc['stops'])->filter(fn ($s) => ($s['status'] ?? '') === 'completed')->count();
        $totalStopsCount = count($calc['stops']);

        $data['route_id'] = $route->id;
        $data['barangay_name'] = $barangayName ?: "Barangay {$brgyNum}";
        $data['collection_date'] = $dateStr;
        $data['start_location'] = $startLocation;
        $data['end_location'] = $endLocation;
        $data['start_time'] = $calc['start_time_24'];
        $data['start_time_formatted'] = $calc['start_time_formatted'];
        $data['end_time'] = $calc['estimated_arrival_24'];
        $data['estimated_arrival_time'] = $calc['estimated_arrival_24'];
        $data['estimated_arrival_formatted'] = $calc['estimated_arrival_formatted'];
        $data['estimated_arrival'] = $calc['estimated_arrival_formatted'];
        $data['distance_km'] = $distanceKm;
        $data['stop_duration_minutes'] = $stopDurationMins;
        $data['travel_duration_minutes'] = $calc['travel_duration_minutes'];
        $data['travel_duration_formatted'] = $calc['travel_duration_formatted'];
        $data['collection_duration_minutes'] = $calc['collection_duration_minutes'];
        $data['collection_duration_formatted'] = $calc['collection_duration_formatted'];
        $data['estimated_duration_minutes'] = $calc['estimated_duration_minutes'];
        $data['estimated_duration'] = $calc['estimated_duration'];
        $data['crosses_midnight'] = $calc['crosses_midnight'];
        $data['collection_stops'] = $calc['stops'];
        $data['route_stops'] = array_map(fn ($s) => $s['name'], $calc['stops']);
        $data['completed_stops_count'] = $completedStopsCount;
        $data['total_stops_count'] = $totalStopsCount;
        $data['timeline'] = $calc['timeline'];
        $data['route_number'] = $matchedRouteDef['route_number'] ?? 1;
        $data['route_name'] = $route->route_name ?: ($matchedRouteDef['name'] ?? 'Route A');
        $data['route_description'] = $matchedRouteDef['description'] ?? '';
        $data['status'] = $normalizedStatus;
        $data['collection_status'] = $normalizedStatus;
        $data['status_label'] = $statusLabel;
        $data['assigned_personnel_id'] = $personnel?->id;
        $data['assigned_personnel'] = [
            'id' => $personnel?->id,
            'name' => $personnel?->name ?? ($truck?->driver?->name ?? 'John Driver'),
            'email' => $personnel?->email ?? '',
        ];
        $data['assigned_vehicle'] = [
            'id' => $truck?->id,
            'truck_number' => $truck?->truck_number ?? ($matchedRouteDef['truck_number'] ?? 'TRK-01'),
            'plate_number' => $truck?->plate_number ?? ($matchedRouteDef['plate_number'] ?? 'KAL-101'),
            'truck_type' => $truck?->truck_type ?? 'Compactor Truck',
            'status' => $truck?->status ?? 'available',
            'driver_name' => $personnel?->name ?? ($truck?->driver?->name ?? 'Assigned Driver'),
        ];
        $data['assigned_truck'] = $data['assigned_vehicle'];
        $data['current_truck_location'] = $currentTruckLocation;
        $data['shift'] = $route->shift ?: self::deriveShiftFromTime($calc['start_time_24']);
        $data['original_driver_id'] = $route->original_driver_id;
        $data['substitute_reason'] = $route->substitute_reason;
        $data['rescheduled_from_date'] = $route->rescheduled_from_date?->toDateString();
        $data['rescheduled_from_time'] = $route->rescheduled_from_time;
        $data['reschedule_reason'] = $route->reschedule_reason;
        $data['reschedule_count'] = (int) ($route->reschedule_count ?? 0);
        $data['is_manual_override'] = (bool) ($route->is_manual_override ?? false);
        $data['override_reason'] = $route->override_reason;

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | DEDICATED RESCHEDULE WORKFLOW (Phase 4.2)
    |--------------------------------------------------------------------------
    */
    public function reschedule(Request $request, $id)
    {
        $route = CollectionRoute::with(['truck', 'assignedPersonnel', 'stops'])->find($id);
        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        $input = $request->all();
        if ($request->filled('start_time')) {
            $normalizedTime = self::parseTo24HourTime($request->input('start_time'));
            $input['start_time'] = $normalizedTime ?? 'INVALID_TIME';
        }

        $validator = Validator::make($input, [
            'collection_date' => 'required|date',
            'start_time' => ['required', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'reschedule_reason' => 'required|string|max:255',
            'truck_id' => 'nullable|integer|exists:trucks,id',
            'assigned_personnel_id' => 'nullable|integer|exists:users,id',
            'substitute_reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please check the reschedule details.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $newDateStr = Carbon::parse($input['collection_date'], 'Asia/Manila')->toDateString();
        $newStartTime = $input['start_time'];
        $truckChanged = !empty($input['truck_id']) && (int) $input['truck_id'] !== (int) $route->truck_id;
        $targetTruckId = !empty($input['truck_id']) ? (int) $input['truck_id'] : (int) $route->truck_id;
        $targetTruck = Truck::with('driver:id,name,personnel_status,is_archived')->find($targetTruckId);
        $targetDriverId = !empty($input['assigned_personnel_id'])
            ? (int) $input['assigned_personnel_id']
            : ($truckChanged
                ? ($targetTruck?->driver_id ? (int) $targetTruck->driver_id : $route->assigned_personnel_id)
                : ($route->assigned_personnel_id ?: ($targetTruck?->driver_id ? (int) $targetTruck->driver_id : null)));

        $stops = is_array($route->collection_stops) && count($route->collection_stops) > 0
            ? self::normalizeStopsInput($route->collection_stops, (int) ($route->stop_duration_minutes ?: 20))
            : self::normalizeStopsInput(['Barangay 1'], 20);

        $calc = self::calculateRouteSchedule(
            $route->start_location ?: 'Dispatch Point',
            $route->end_location ?: 'Waste Disposal Facility',
            $newStartTime,
            $stops,
            (float) ($route->distance_km ?: 30.0),
            (int) ($route->stop_duration_minutes ?: 20),
            $route->estimated_duration_minutes ? (int) $route->estimated_duration_minutes : null
        );

        $isSubstitute = ($targetDriverId && $targetTruck && $targetTruck->driver_id && (int) $targetDriverId !== (int) $targetTruck->driver_id)
            || !empty($route->original_driver_id);

        if ($constraintErr = $this->validateDispatchConstraints(
            $targetTruck,
            $targetDriverId,
            $newDateStr,
            $calc['start_time_24'],
            $calc['estimated_arrival_24'],
            (int) $route->id,
            $isSubstitute || $request->filled('substitute_reason'),
            'rescheduled'
        )) {
            return $constraintErr;
        }

        $oldDateStr = $route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : null;
        $oldStartTime = $route->getRawOriginal('start_time');
        $oldBarangayIds = self::extractRouteBarangayIds($route);

        DB::transaction(function () use ($route, $input, $calc, $targetTruckId, $targetDriverId, $newDateStr, $oldDateStr, $oldStartTime, $oldBarangayIds, $isSubstitute) {
            $updateData = [
                'truck_id' => $targetTruckId,
                'assigned_personnel_id' => $targetDriverId,
                'collection_date' => $newDateStr,
                'start_time' => $calc['start_time_24'] . ':00',
                'shift' => self::deriveShiftFromTime($calc['start_time_24']),
                'end_time' => $calc['estimated_arrival_24'] . ':00',
                'estimated_arrival_time' => $calc['estimated_arrival_24'] . ':00',
                'collection_stops' => $calc['stops'],
                'status' => 'rescheduled',
                'rescheduled_from_date' => $oldDateStr,
                'rescheduled_from_time' => $oldStartTime,
                'reschedule_reason' => trim((string) $input['reschedule_reason']),
                'rescheduled_at' => now(),
                'reschedule_count' => (int) ($route->reschedule_count ?? 0) + 1,
            ];

            if ($isSubstitute) {
                if (!$route->original_driver_id && $route->assigned_personnel_id) {
                    $updateData['original_driver_id'] = $route->assigned_personnel_id;
                }
                $updateData['substitute_reason'] = trim((string) ($input['substitute_reason'] ?? $input['reschedule_reason']));
            }

            if (!empty($input['notes'])) {
                $updateData['notes'] = trim((string) $input['notes']);
            }

            $route->update($updateData);
            self::syncRelationalStops($route, $calc['stops']);
            if ($oldDateStr && $oldDateStr !== $newDateStr) {
                self::cleanupStaleSchedulesForDate($oldBarangayIds, $oldDateStr, (int) $route->id);
            }
            self::syncSchedulesAndNotifications($route, 'rescheduled');
        });

        $route->refresh()->load([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        try {
            ActivityLog::record(
                'collection_route.rescheduled',
                "Rescheduled route #{$route->id} from {$oldDateStr} to {$newDateStr} ({$route->reschedule_reason}).",
                $route
            );
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => "Collection route rescheduled to {$newDateStr} and schedules synced.",
            'route' => self::enrichRouteItem($route),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | RELIEF / SUBSTITUTE DRIVER REASSIGNMENT (Phase 4.1)
    |--------------------------------------------------------------------------
    */
    public function reassignDriver(Request $request, $id)
    {
        $route = CollectionRoute::with(['truck', 'assignedPersonnel', 'stops'])->find($id);
        if (!$route) {
            return response()->json([
                'success' => false,
                'message' => 'Collection route not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'assigned_personnel_id' => 'nullable|integer|exists:users,id',
            'truck_id' => 'nullable|integer|exists:trucks,id',
            'substitute_reason' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Please provide a relief driver or replacement truck and reason.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $targetTruckId = $request->filled('truck_id') ? (int) $request->input('truck_id') : (int) $route->truck_id;
        $targetTruck = Truck::with('driver:id,name,personnel_status,is_archived')->find($targetTruckId);
        $targetDriverId = $request->filled('assigned_personnel_id')
            ? (int) $request->input('assigned_personnel_id')
            : ($targetTruck?->driver_id ? (int) $targetTruck->driver_id : null);

        if (!$targetDriverId) {
            return response()->json([
                'success' => false,
                'message' => 'A valid available relief driver or truck with an assigned driver is required.',
                'errors' => ['assigned_personnel_id' => ['A valid available relief driver is required.']],
            ], 422);
        }

        $dateStr = $route->collection_date ? Carbon::parse($route->collection_date)->toDateString() : Carbon::now('Asia/Manila')->toDateString();
        $start24 = substr((string) ($route->getRawOriginal('start_time') ?: '08:00:00'), 0, 5);
        $end24 = substr((string) ($route->getRawOriginal('estimated_arrival_time') ?: $route->getRawOriginal('end_time') ?: '10:00:00'), 0, 5);

        if ($constraintErr = $this->validateDispatchConstraints(
            $targetTruck,
            $targetDriverId,
            $dateStr,
            $start24,
            $end24,
            (int) $route->id,
            true,
            $route->status ?: 'scheduled'
        )) {
            return $constraintErr;
        }

        $originalId = $route->original_driver_id ?: $route->assigned_personnel_id;
        $route->update([
            'truck_id' => $targetTruckId,
            'assigned_personnel_id' => $targetDriverId,
            'original_driver_id' => $originalId !== $targetDriverId ? $originalId : $route->original_driver_id,
            'substitute_reason' => trim((string) $request->input('substitute_reason')),
            'is_manual_override' => true,
            'override_reason' => 'Relief reassignment: ' . trim((string) $request->input('substitute_reason')),
        ]);

        $route->refresh()->load([
            'truck:id,truck_number,plate_number,truck_type,status,driver_id',
            'truck.driver:id,name',
            'assignedPersonnel:id,name,email',
            'barangay:id,name',
            'stops',
        ]);

        try {
            ActivityLog::record(
                'collection_route.driver_reassigned',
                "Reassigned route #{$route->id} to {$route->assignedPersonnel?->name} ({$route->substitute_reason}).",
                $route
            );
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Relief driver / replacement unit assigned successfully.',
            'route' => self::enrichRouteItem($route),
        ]);
    }

    /**
     * Validate truck readiness, 1-Truck = 1-Driver pairing, driver availability (profile + attendance),
     * and non-overlapping same-date schedule windows (allows Same Vehicle, Different Place on non-overlapping trips).
     */
    private function validateDispatchConstraints(
        ?Truck $truck,
        ?int $driverId,
        string $collectionDate,
        string $startTime24,
        string $endTime24,
        ?int $ignoreRouteId = null,
        bool $allowSubstitute = false,
        string $targetStatus = 'scheduled'
    ) {
        if (in_array(strtolower($targetStatus), ['cancelled', 'completed'], true)) {
            return null;
        }

        if (!$truck) {
            return response()->json([
                'success' => false,
                'message' => 'A valid registered truck is required for dispatch.',
                'errors' => ['truck_id' => ['A valid registered truck is required for dispatch.']],
            ], 422);
        }

        // 1. Block dispatching trucks in maintenance or inactive
        if (in_array(strtolower((string) $truck->status), ['maintenance', 'inactive'], true)) {
            $msg = "Truck {$truck->truck_number} ({$truck->plate_number}) is currently marked {$truck->status} and cannot be dispatched.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['truck_id' => [$msg]],
            ], 422);
        }

        // 2. Enforce 1 Truck + 1 Driver pairing
        if (!$driverId) {
            $msg = "Truck {$truck->truck_number} ({$truck->plate_number}) has no assigned driver. Assign a driver first or designate a relief driver.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['assigned_personnel_id' => [$msg]],
            ], 422);
        }

        $driverUser = User::with('roles:id,name')->find($driverId);
        if (!$driverUser || $driverUser->is_archived) {
            $msg = 'Assigned driver account is missing or archived and cannot be dispatched.';
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['assigned_personnel_id' => [$msg]],
            ], 422);
        }

        // Block mismatching Truck A + Driver B unless explicitly flagged as a substitute/relief dispatch
        if ($truck->driver_id && (int) $truck->driver_id !== (int) $driverId && !$allowSubstitute) {
            $pairedName = $truck->driver?->name ?: "Driver #{$truck->driver_id}";
            $msg = "Truck {$truck->truck_number} ({$truck->plate_number}) is paired 1:1 with {$pairedName}. To assign {$driverUser->name} as a relief driver, provide a substitute reason.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['assigned_personnel_id' => [$msg]],
            ], 422);
        }

        // 3. Block unavailable drivers (personnel_status or Attendance absent/on_leave on target date)
        $personnelStatus = strtolower((string) ($driverUser->personnel_status ?: 'active'));
        if (in_array($personnelStatus, ['on_leave', 'inactive', 'maintenance'], true)) {
            $msg = "Driver {$driverUser->name} is currently {$personnelStatus} and unavailable for dispatch. Reassign a relief driver or reschedule.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['assigned_personnel_id' => [$msg]],
            ], 422);
        }

        $absentAttendance = Attendance::where('user_id', $driverId)
            ->whereDate('date', $collectionDate)
            ->where('is_archived', false)
            ->whereIn('status', ['absent', 'on_leave'])
            ->first();

        if ($absentAttendance) {
            $msg = "Driver {$driverUser->name} is marked {$absentAttendance->status} in Attendance on {$collectionDate}. Reassign a relief driver or reschedule.";
            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['assigned_personnel_id' => [$msg]],
            ], 422);
        }

        // 4. Block overlapping time-window double-booking on the same date (truck OR driver)
        // Non-overlapping windows on the same date are ALLOWED ("same vehicle, different place")
        $newStartMin = self::timeStringToMinutes($startTime24);
        $newEndMin = self::timeStringToMinutes($endTime24);
        if ($newEndMin <= $newStartMin) {
            $newEndMin = $newStartMin + 60;
        }

        $sameDateRoutes = CollectionRoute::whereDate('collection_date', $collectionDate)
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->when($ignoreRouteId, fn ($q) => $q->where('id', '!=', $ignoreRouteId))
            ->where(function ($q) use ($truck, $driverId) {
                $q->where('truck_id', $truck->id)
                    ->orWhere('assigned_personnel_id', $driverId);
            })
            ->get(['id', 'route_name', 'truck_id', 'assigned_personnel_id', 'start_time', 'end_time', 'estimated_arrival_time', 'estimated_duration_minutes']);

        foreach ($sameDateRoutes as $other) {
            $oStartRaw = substr((string) ($other->getRawOriginal('start_time') ?: '08:00:00'), 0, 5);
            $oEndRaw = substr((string) ($other->getRawOriginal('estimated_arrival_time') ?: $other->getRawOriginal('end_time') ?: ''), 0, 5);
            $oStartMin = self::timeStringToMinutes($oStartRaw);
            $oEndMin = $oEndRaw !== ''
                ? self::timeStringToMinutes($oEndRaw)
                : ($oStartMin + max(30, (int) ($other->estimated_duration_minutes ?: 90)));
            if ($oEndMin <= $oStartMin) {
                $oEndMin = $oStartMin + max(30, (int) ($other->estimated_duration_minutes ?: 90));
            }

            if ($newStartMin < $oEndMin && $oStartMin < $newEndMin) {
                $otherName = $other->route_name ?: "Route #{$other->id}";
                $windowLabel = self::formatMinutesTo12Hour($oStartMin) . '–' . self::formatMinutesTo12Hour($oEndMin);
                if ((int) $other->truck_id === (int) $truck->id) {
                    $msg = "Double-booking conflict: Truck {$truck->truck_number} ({$truck->plate_number}) is already booked on {$collectionDate} ({$windowLabel}, {$otherName}). Choose a non-overlapping time window or another truck.";
                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                        'errors' => ['truck_id' => [$msg]],
                    ], 422);
                }

                $msg = "Double-booking conflict: Driver {$driverUser->name} is already booked on {$collectionDate} ({$windowLabel}, {$otherName}). Choose a non-overlapping time window or another driver.";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['assigned_personnel_id' => [$msg]],
                ], 422);
            }
        }

        return null;
    }

    private static function timeStringToMinutes(string $hhmm): int
    {
        $parts = explode(':', substr(trim($hhmm), 0, 5));
        $h = isset($parts[0]) ? (int) $parts[0] : 8;
        $m = isset($parts[1]) ? (int) $parts[1] : 0;
        return ($h * 60) + $m;
    }

    private static function deriveShiftFromTime(string $hhmm): string
    {
        $h = (int) substr(trim($hhmm), 0, 2);
        if ($h < 12) {
            return 'morning';
        }
        if ($h < 18) {
            return 'afternoon';
        }
        return 'night';
    }

    private static function extractRouteBarangayIds(CollectionRoute $route): array
    {
        $ids = [];
        if ($route->barangay_id) {
            $ids[] = (int) $route->barangay_id;
        }
        foreach ((is_array($route->collection_stops) ? $route->collection_stops : []) as $stop) {
            $brgy = self::resolveBarangayFromStopName((string) ($stop['name'] ?? ''));
            if ($brgy && !in_array((int) $brgy->id, $ids, true)) {
                $ids[] = (int) $brgy->id;
            }
        }
        return $ids;
    }

    private static function cleanupStaleSchedulesForDate(array $barangayIds, string $oldDateStr, int $movedRouteId): void
    {
        if (empty($barangayIds)) {
            return;
        }
        foreach ($barangayIds as $brgyId) {
            $stillCovered = CollectionRoute::where('id', '!=', $movedRouteId)
                ->whereDate('collection_date', $oldDateStr)
                ->whereNotIn('status', ['cancelled'])
                ->where('barangay_id', $brgyId)
                ->exists();
            if (!$stillCovered) {
                CollectionSchedule::where('barangay_id', $brgyId)
                    ->whereDate('date', $oldDateStr)
                    ->delete();
            }
        }
    }
}
