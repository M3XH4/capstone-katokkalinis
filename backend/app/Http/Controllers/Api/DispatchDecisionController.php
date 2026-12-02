<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;
use App\Models\CollectionRoute;
use App\Models\CollectionSchedule;
use App\Models\Report;
use App\Models\Truck;
use App\Models\User;
use App\Services\CollectionDssSyncService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DispatchDecisionController extends Controller
{
    /**
     * Historical-data-driven dispatch recommendations, multi-stop tonnage sum calculator,
     * best-fit truck ranking, live monitoring, DSS recommendation queue, and MRF/WACS metrics.
     */
    public function recommendations(Request $request)
    {
        $targetDate = $request->filled('date')
            ? Carbon::parse($request->input('date'), 'Asia/Manila')->toDateString()
            : Carbon::now('Asia/Manila')->toDateString();

        // 1. Live Fleet & Driver Availability
        $trucks = Truck::with(['driver:id,name,email,employee_code,personnel_status,is_archived,assigned_zone,shift_schedule', 'driver.driver'])
            ->orderBy('truck_number')
            ->get();

        $absentOrLeaveIds = Attendance::whereDate('date', $targetDate)
            ->whereIn('status', ['absent', 'on_leave'])
            ->where('is_archived', false)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allDrivers = User::where('is_archived', false)
            ->whereHas('roles', fn ($q) => $q->where('name', 'driver'))
            ->with(['driver', 'drivenTrucks:id,truck_number,plate_number,driver_id'])
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'employee_code', 'personnel_status', 'assigned_zone', 'shift_schedule']);

        $routesOnDate = CollectionRoute::with([
            'truck:id,truck_number,plate_number,truck_type,capacity_tons,status,qr_code,breakdown_count_90d,last_maintenance_date',
            'assignedPersonnel:id,name',
            'barangay:id,name,zone_name',
            'stops',
        ])
            ->whereDate('collection_date', $targetDate)
            ->whereNotIn('status', ['cancelled'])
            ->orderBy('start_time')
            ->get();

        $activeDriverIdsToday = $routesOnDate
            ->filter(fn (CollectionRoute $r) => in_array(strtolower((string) $r->status), ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed'], true))
            ->pluck('assigned_personnel_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $activeRoutesAcrossFleet = CollectionRoute::with(['assignedPersonnel:id,name'])
            ->where(function ($q) use ($targetDate) {
                $q->where(function ($sub) use ($targetDate) {
                    $sub->whereDate('collection_date', $targetDate)
                        ->whereIn('status', ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed']);
                })->orWhereIn('status', ['ongoing', 'in_progress', 'delayed']);
            })
            ->orderByRaw("CASE WHEN status IN ('delayed','ongoing','in_progress') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get(['id', 'route_name', 'truck_id', 'assigned_personnel_id', 'status', 'collection_date', 'start_time']);

        $activeRouteByTruckId = [];
        foreach ($activeRoutesAcrossFleet as $ar) {
            if ($ar->truck_id && !isset($activeRouteByTruckId[(int) $ar->truck_id])) {
                $activeRouteByTruckId[(int) $ar->truck_id] = $ar;
            }
        }

        $readyToPullOut = [];
        $currentlyDeployed = [];
        $pulledOutOfService = [];
        $driverUnavailableList = [];

        $totalFleetCapacityTons = 0.0;
        $availableCapacityTons = 0.0;
        $deployedCapacityTons = 0.0;
        $operationalCapacityTons = 0.0;
        $totalCrewHeadcount = 0;
        $activeCrewHeadcount = 0;
        $maintenanceOnlyCount = 0;
        $inactiveOnlyCount = 0;
        $onRouteTrucksCount = 0;
        $toDispatchTrucksCount = 0;

        foreach ($trucks as $truck) {
            $capTons = $truck->capacity_tons !== null && (float) $truck->capacity_tons > 0
                ? (float) $truck->capacity_tons
                : Truck::parseCapacityTons($truck->capacity, $truck->truck_type);
            $crewSize = (int) ($truck->crew_size ?: 3);
            $totalFleetCapacityTons += $capTons;
            $totalCrewHeadcount += $crewSize;

            $driver = $truck->driver;
            $driverStatus = strtolower((string) ($driver?->personnel_status ?? 'active'));
            $isDriverAbsent = $driver ? in_array((int) $driver->id, $absentOrLeaveIds, true) : false;
            $isDriverUnavailable = !$driver
                || (bool) $driver->is_archived
                || in_array($driverStatus, ['on_leave', 'inactive', 'maintenance'], true)
                || $isDriverAbsent;

            $truckRoutesToday = $routesOnDate->where('truck_id', $truck->id)->values();
            $activeTrip = $activeRouteByTruckId[(int) $truck->id] ?? null;
            $activeTripStatus = $activeTrip ? strtolower((string) $activeTrip->status) : null;
            $nextFreeTime = $this->computeNextFreeTime($truckRoutesToday);

            $rawTruckStatus = strtolower((string) ($truck->status ?: 'available'));
            if (in_array($rawTruckStatus, ['maintenance', 'inactive'], true)) {
                $effectiveStatus = $rawTruckStatus;
            } elseif ($activeTripStatus === 'delayed') {
                $effectiveStatus = 'delayed';
            } elseif ($rawTruckStatus === 'on_route' || in_array($activeTripStatus, ['ongoing', 'in_progress'], true)) {
                $effectiveStatus = 'on_route';
            } elseif (in_array($activeTripStatus, ['scheduled', 'pending'], true)) {
                $effectiveStatus = 'to_dispatch';
            } else {
                $effectiveStatus = 'available';
            }

            $unitCard = [
                'truck_id' => $truck->id,
                'truck_number' => $truck->truck_number,
                'plate_number' => $truck->plate_number,
                'qr_code' => $truck->qr_code,
                'truck_type' => $truck->truck_type ?: 'Compactor Truck',
                'capacity' => $truck->capacity ?: "12 m³ (Approx. {$capTons} MT)",
                'capacity_tons' => round($capTons, 2),
                'current_load_tons' => round((float) ($truck->current_load_tons ?? 0), 2),
                'breakdown_count_90d' => (int) ($truck->breakdown_count_90d ?? 0),
                'last_maintenance_date' => $truck->last_maintenance_date?->toDateString(),
                'crew_size' => $crewSize,
                'operating_zone' => $effectiveStatus === 'available' ? null : ($truck->operating_zone ?: $activeTrip?->route_name ?: 'Assigned'),
                'current_location' => $truck->current_location,
                'truck_status' => $rawTruckStatus,
                'effective_status' => $effectiveStatus,
                'active_route_id' => $activeTrip?->id,
                'active_route_name' => $activeTrip?->route_name,
                'trip_code' => $activeTrip ? ('TRIP-' . str_pad((string) $activeTrip->id, 4, '0', STR_PAD_LEFT)) : null,
                'driver_id' => $activeTrip?->assigned_personnel_id ?? $driver?->id,
                'driver_name' => $activeTrip?->assignedPersonnel?->name ?? $driver?->name ?? 'Unassigned',
                'driver_employee_code' => $driver?->employee_code,
                'driver_status' => $isDriverAbsent ? 'absent_today' : ($driver ? $driverStatus : 'unassigned'),
                'is_driver_available' => !$isDriverUnavailable,
                'trips_today' => $truckRoutesToday->count(),
                'next_free_time' => $nextFreeTime,
            ];

            if (in_array($effectiveStatus, ['maintenance', 'inactive'], true)) {
                $pulledOutOfService[] = $unitCard;
                if ($effectiveStatus === 'maintenance') {
                    $maintenanceOnlyCount++;
                } else {
                    $inactiveOnlyCount++;
                }
            } elseif (in_array($effectiveStatus, ['on_route', 'to_dispatch', 'delayed'], true)) {
                $deployedCapacityTons += $capTons;
                $operationalCapacityTons += $capTons;
                $activeCrewHeadcount += $crewSize;
                $currentlyDeployed[] = $unitCard;
                if ($effectiveStatus === 'to_dispatch') {
                    $toDispatchTrucksCount++;
                } else {
                    $onRouteTrucksCount++;
                }
            } else {
                // Only genuinely unassigned available trucks are ready to pull out
                $availableCapacityTons += $capTons;
                $operationalCapacityTons += $capTons;
                $activeCrewHeadcount += $crewSize;
                $readyToPullOut[] = $unitCard;
                if ($isDriverUnavailable) {
                    $driverUnavailableList[] = array_merge($unitCard, [
                        'reason' => !$driver
                            ? 'No driver paired — assign an active driver in Dispatch'
                            : ($isDriverAbsent ? 'Paired driver absent / on leave in Attendance' : "Paired driver status is {$driverStatus}"),
                    ]);
                }
            }
        }

        $availableDriversList = [];
        $busyDriversList = [];
        $availableDriversCount = 0;
        foreach ($allDrivers as $drv) {
            $st = strtolower((string) ($drv->personnel_status ?: 'active'));
            $isOff = in_array($st, ['on_leave', 'inactive', 'maintenance'], true)
                || in_array((int) $drv->id, $absentOrLeaveIds, true);
            $hasActiveTrip = in_array((int) $drv->id, $activeDriverIdsToday, true);
            $drvItem = [
                'id' => $drv->id,
                'name' => $drv->name,
                'employee_code' => $drv->employee_code,
                'assigned_zone' => $drv->assigned_zone,
                'shift_schedule' => $drv->shift_schedule,
                'status' => $isOff ? 'unavailable' : ($hasActiveTrip ? 'on_route' : 'available'),
                'selectable' => !$isOff && !$hasActiveTrip,
            ];
            if (!$isOff) {
                $availableDriversCount++;
                if ($hasActiveTrip) {
                    $busyDriversList[] = $drvItem;
                } else {
                    $availableDriversList[] = $drvItem;
                }
            }
        }
        $availableReliefDrivers = $availableDriversList;

        // Upcoming/today routes needing attention (truck maintenance, driver unavailable, overloaded, breakdown)
        $routesNeedingAttention = CollectionRoute::with([
            'truck:id,truck_number,plate_number,status,capacity_tons',
            'assignedPersonnel:id,name,personnel_status,is_archived',
            'barangay:id,name',
        ])
            ->whereDate('collection_date', '>=', $targetDate)
            ->whereIn('status', ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed', 'rescheduled'])
            ->orderBy('collection_date')
            ->orderBy('start_time')
            ->get()
            ->filter(function (CollectionRoute $r) use ($absentOrLeaveIds, $targetDate) {
                $truckBad = $r->truck && in_array($r->truck->status, ['maintenance', 'inactive'], true);
                $drv = $r->assignedPersonnel;
                $drvOff = !$drv
                    || (bool) $drv->is_archived
                    || in_array(strtolower((string) ($drv->personnel_status ?: 'active')), ['on_leave', 'inactive', 'maintenance'], true)
                    || ($r->collection_date?->toDateString() === $targetDate && in_array((int) $drv->id, $absentOrLeaveIds, true));
                $hasEmergency = !empty($r->emergency_type) || (bool) $r->capacity_overloaded;
                return $truckBad || $drvOff || $hasEmergency;
            })
            ->map(function (CollectionRoute $r) use ($absentOrLeaveIds, $targetDate) {
                $reasons = [];
                if ($r->truck && in_array($r->truck->status, ['maintenance', 'inactive'], true)) {
                    $reasons[] = "Truck {$r->truck->truck_number} is {$r->truck->status}";
                }
                if ($r->emergency_type) {
                    $reasons[] = "Emergency reported: " . str_replace('_', ' ', $r->emergency_type);
                }
                if ($r->capacity_overloaded) {
                    $reasons[] = 'Capacity overloaded — needs Cycle 2 / relief dispatch';
                }
                $drv = $r->assignedPersonnel;
                if (!$drv) {
                    $reasons[] = 'No driver assigned';
                } elseif ($drv->is_archived || in_array(strtolower((string) ($drv->personnel_status ?: 'active')), ['on_leave', 'inactive', 'maintenance'], true)) {
                    $reasons[] = "Driver {$drv->name} is " . ($drv->is_archived ? 'archived' : $drv->personnel_status);
                } elseif ($r->collection_date?->toDateString() === $targetDate && in_array((int) $drv->id, $absentOrLeaveIds, true)) {
                    $reasons[] = "Driver {$drv->name} is absent/on leave today";
                }
                return [
                    'route_id' => $r->id,
                    'route_name' => $r->route_name ?: "Route #{$r->id}",
                    'collection_date' => $r->collection_date?->toDateString(),
                    'start_time' => substr((string) ($r->getRawOriginal('start_time') ?: '08:00'), 0, 5),
                    'barangay_name' => $r->barangay?->name,
                    'truck_number' => $r->truck?->truck_number,
                    'driver_name' => $drv?->name ?? 'Unassigned',
                    'status' => $r->status,
                    'emergency_type' => $r->emergency_type,
                    'capacity_overloaded' => (bool) $r->capacity_overloaded,
                    'reasons' => $reasons,
                ];
            })
            ->values();

        // 2. Historical Volume & Priority Barangay Calculation
        $avgTruckCap = count($readyToPullOut) > 0
            ? collect($readyToPullOut)->avg('capacity_tons')
            : ($trucks->count() > 0 ? $totalFleetCapacityTons / $trucks->count() : 5.5);
        $avgTruckCap = max(2.0, round((float) $avgTruckCap, 2));

        $pileupStats = ClenroPileupReport::selectRaw('location_zone, COUNT(*) as record_count, AVG(estimated_tonnage) as avg_tons, SUM(estimated_tonnage) as total_tons, MAX(incident_date) as last_incident_at, SUM(CASE WHEN sla_status != "within_sla" THEN 1 ELSE 0 END) as sla_breaches')
            ->groupBy('location_zone')
            ->get()
            ->keyBy(fn ($r) => mb_strtolower(trim((string) $r->location_zone)));

        // Also aggregate actual disposal logs per barangay (to refine historical daily average)
        $logStatsByBrgy = CollectionLog::get(['barangay_name', 'amount_collected', 'unit', 'waste_type', 'destination_type'])
            ->groupBy(fn (CollectionLog $l) => mb_strtolower(trim((string) $l->barangay_name)));

        $openReportsByBrgy = Report::whereIn('status', ['pending', 'in_progress'])
            ->selectRaw('barangay_id, COUNT(*) as open_count')
            ->groupBy('barangay_id')
            ->pluck('open_count', 'barangay_id');

        $completedRoutesStats = CollectionRoute::where('status', 'completed')
            ->selectRaw('barangay_id, COUNT(*) as trips_count, MAX(collection_date) as last_date')
            ->groupBy('barangay_id')
            ->get()
            ->keyBy('barangay_id');

        $scheduledTodayBrgyIds = $routesOnDate->pluck('barangay_id')->filter()->unique()->all();

        $barangays = Barangay::where('is_active', true)->orderBy('id')->get([
            'id', 'name', 'code', 'zone_name', 'puroks', 'historical_daily_tons', 'description'
        ]);
        $priorityList = [];
        $barangayHistoricalLookup = [];

        foreach ($barangays as $brgy) {
            $key = mb_strtolower(trim((string) $brgy->name));
            $hist = $pileupStats->get($key);
            $brgyLogs = $logStatsByBrgy->get($key, collect());
            $logCount = $brgyLogs->count();
            $logAvgTons = $logCount > 0
                ? round($brgyLogs->avg(fn ($l) => CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit)), 2)
                : null;

            $openReports = (int) ($openReportsByBrgy[$brgy->id] ?? 0);
            $completedStat = $completedRoutesStats->get($brgy->id);
            $completedTrips = $completedStat ? (int) $completedStat->trips_count : 0;
            $lastPickup = $completedStat?->last_date ?? null;
            $daysSincePickup = $lastPickup
                ? max(0, (int) Carbon::parse($lastPickup)->diffInDays(Carbon::parse($targetDate), false))
                : 7;

            $baseAvg = $brgy->historical_daily_tons !== null && (float) $brgy->historical_daily_tons > 0
                ? (float) $brgy->historical_daily_tons
                : ($hist ? round((float) $hist->avg_tons, 2) : ($logAvgTons ?? ($openReports > 0 ? 3.5 : 2.2)));

            $avgTons = round($baseAvg, 2);
            $expectedTons = round($avgTons + ($openReports * 0.75) + ($daysSincePickup >= 4 ? 0.6 : 0.0), 2);
            $expectedVolumeM3 = round($expectedTons * 2.5, 2);
            $trucksNeeded = (int) max(1, ceil($expectedTons / $avgTruckCap));
            $slaBreaches = $hist ? (int) $hist->sla_breaches : 0;
            $recordCount = ($hist ? (int) $hist->record_count : 0) + $logCount + $completedTrips;

            $priorityScore = round(
                ($expectedTons * 12) +
                ($openReports * 18) +
                (min($daysSincePickup, 10) * 4) +
                ($slaBreaches * 6),
                1
            );

            $priorityLevel = $priorityScore >= 75
                ? 'critical'
                : ($priorityScore >= 50 ? 'high' : ($priorityScore >= 32 ? 'moderate' : 'standard'));

            $isBrgySpecial = str_contains(strtolower((string) $brgy->name), 'hazard')
                || str_contains(strtolower((string) ($brgy->description ?? '')), 'hazard');
            $eligiblePriorityTrucks = collect($readyToPullOut)->filter(
                fn ($t) => $isBrgySpecial || self::classifySpecializedVehicle($t['truck_type'] ?? '') === null
            );
            if ($eligiblePriorityTrucks->isEmpty()) {
                $eligiblePriorityTrucks = collect($readyToPullOut);
            }

            $matchedTruck = $eligiblePriorityTrucks
                ->filter(fn ($t) => $t['capacity_tons'] >= $expectedTons)
                ->sortBy('capacity_tons')
                ->first()
                ?? $eligiblePriorityTrucks->sortByDesc('capacity_tons')->first();

            $entry = [
                'barangay_id' => $brgy->id,
                'barangay_name' => $brgy->name,
                'barangay_code' => $brgy->code,
                'zone_name' => $brgy->zone_name ?: ($brgy->description ?: 'Urban Core'),
                'puroks' => is_array($brgy->puroks) ? $brgy->puroks : [],
                'historical_records' => $recordCount,
                'avg_historical_tons' => $avgTons,
                'expected_tons' => $expectedTons,
                'expected_volume_m3' => $expectedVolumeM3,
                'open_reports' => $openReports,
                'sla_breaches' => $slaBreaches,
                'last_pickup_date' => $lastPickup,
                'days_since_pickup' => $daysSincePickup,
                'already_scheduled_today' => in_array($brgy->id, $scheduledTodayBrgyIds, true),
                'trucks_needed' => $trucksNeeded,
                'trips_needed' => $trucksNeeded,
                'priority_score' => $priorityScore,
                'priority_level' => $priorityLevel,
                'recommended_truck' => $matchedTruck ? [
                    'truck_id' => $matchedTruck['truck_id'],
                    'truck_number' => $matchedTruck['truck_number'],
                    'plate_number' => $matchedTruck['plate_number'],
                    'driver_id' => $matchedTruck['driver_id'],
                    'driver_name' => $matchedTruck['driver_name'],
                    'capacity_tons' => $matchedTruck['capacity_tons'],
                ] : null,
            ];

            $priorityList[] = $entry;
            $barangayHistoricalLookup[$key] = $entry;
        }

        usort($priorityList, fn ($a, $b) => $b['priority_score'] <=> $a['priority_score']);

        // 3. Multi-Stop Route DSS Recommendation (for Create Dispatch UI & ?stops[]=... queries)
        $isExplicitEmptyStops = $request->boolean('empty_stops');
        $requestedStops = $isExplicitEmptyStops ? [] : $request->input('stops', []);
        if (is_string($requestedStops)) {
            $requestedStops = array_filter(array_map('trim', explode(',', $requestedStops)));
        }
        if (!$isExplicitEmptyStops && empty($requestedStops) && $request->filled('barangay_id')) {
            $b = $barangays->firstWhere('id', (int) $request->input('barangay_id'));
            if ($b) {
                $requestedStops = [$b->name];
            }
        }
        if (!$isExplicitEmptyStops && empty($requestedStops) && !empty($priorityList[0])) {
            $requestedStops = [$priorityList[0]['barangay_name']];
        }

        $stopBreakdown = [];
        $summedStopsTons = 0.0;
        $totalHistoricalRecords = 0;
        $seenStopNames = [];
        foreach ((array) $requestedStops as $rawStop) {
            $stopName = trim((string) $rawStop);
            if ($stopName === '') {
                continue;
            }
            $stopKey = mb_strtolower($stopName);
            if (isset($seenStopNames[$stopKey])) {
                continue;
            }
            $seenStopNames[$stopKey] = true;
            $lookup = $barangayHistoricalLookup[$stopKey] ?? null;
            $tons = $lookup ? (float) $lookup['avg_historical_tons'] : 2.5;
            $recs = $lookup ? (int) $lookup['historical_records'] : 0;
            $summedStopsTons += $tons;
            $totalHistoricalRecords += $recs;
            $stopBreakdown[] = [
                'barangay_name' => $stopName,
                'zone_name' => $lookup['zone_name'] ?? 'Urban Zone',
                'puroks' => $lookup['puroks'] ?? [],
                'historical_daily_tons' => round($tons, 2),
                'historical_records' => $recs,
                'open_reports' => $lookup['open_reports'] ?? 0,
            ];
        }

        $expectedRouteTons = $isExplicitEmptyStops
            ? 0.0
            : ($request->filled('expected_tonnage') && (float) $request->input('expected_tonnage') > 0
                ? round((float) $request->input('expected_tonnage'), 2)
                : round(max(0.5, $summedStopsTons), 2));

        // Smart Vehicle Filtering: exclude specialized vehicles (Hazardous Unit, Street Sweeper)
        // on standard residential/barangay routes unless explicitly flagged.
        $wasteScope = strtolower(trim((string) $request->input('waste_scope', 'standard')));
        if (!in_array($wasteScope, ['standard', 'hazardous', 'sweeper', 'all'], true)) {
            $wasteScope = 'standard';
        }
        $hasSpecialKeyword = collect((array) $requestedStops)->contains(function ($s) {
            $l = strtolower((string) $s);
            return str_contains($l, 'hazard') || str_contains($l, 'hospital') || str_contains($l, 'clinic') || str_contains($l, 'special');
        });
        if ($wasteScope === 'standard' && $hasSpecialKeyword) {
            $wasteScope = 'hazardous';
        }

        $eligibleTrucks = $trucks;
        $excludedSpecialized = [];
        if ($wasteScope !== 'all') {
            $filtered = $trucks->filter(function ($t) use ($wasteScope, &$excludedSpecialized) {
                $cat = self::classifySpecializedVehicle($t->truck_type);
                if ($cat === null) {
                    return true;
                }
                if ($wasteScope === 'hazardous' && $cat === 'hazardous') {
                    return true;
                }
                if ($wasteScope === 'sweeper' && $cat === 'sweeper') {
                    return true;
                }
                $excludedSpecialized[] = [
                    'truck_id' => $t->id,
                    'plate_number' => $t->plate_number,
                    'truck_type' => $t->truck_type,
                    'category' => $cat,
                ];
                return false;
            })->values();

            // Only apply filter when standard vehicles exist in the fleet
            if ($filtered->isNotEmpty()) {
                $eligibleTrucks = $filtered;
            } else {
                $excludedSpecialized = [];
            }
        }

        $rankedFleet = $this->rankFleetForVolume($eligibleTrucks, $expectedRouteTons, $absentOrLeaveIds, $activeRouteByTruckId);
        $bestUnit = collect($rankedFleet)->first(fn ($t) => $t['is_recommended']);
        $overflowTons = $bestUnit && $expectedRouteTons > $bestUnit['capacity_tons']
            ? round($expectedRouteTons - $bestUnit['capacity_tons'], 2)
            : 0.0;

        $defaultSchedule = $this->resolveDefaultScheduleForStops($stopBreakdown, $targetDate);

        $routeDss = [
            'stops' => $stopBreakdown,
            'expected_total_tons' => $expectedRouteTons,
            'historical_records_count' => $totalHistoricalRecords,
            'requires_second_cycle' => $overflowTons > 0,
            'overflow_tons' => $overflowTons,
            'recommended_truck' => $bestUnit,
            'alternative_trucks' => $rankedFleet,
            'default_schedule' => $defaultSchedule,
            'smart_filter' => [
                'waste_scope' => $wasteScope,
                'excluded_count' => count($excludedSpecialized),
                'excluded_vehicles' => $excludedSpecialized,
            ],
        ];

        // 4. Active-Only Live Collection Monitoring + Completed Today Archive + DSS Queue & Alerts
        $liveMonitoring = [];
        $completedToday = [];
        $recommendationQueue = [];
        $alertsAndNotifications = [];
        $nowManila = Carbon::now('Asia/Manila');

        $allActiveAndTodayRoutes = CollectionRoute::with([
            'truck:id,truck_number,plate_number,truck_type,capacity_tons,status',
            'assignedPersonnel:id,name',
            'barangay:id,name',
            'stops',
        ])
            ->where(function ($q) use ($targetDate) {
                $q->whereDate('collection_date', $targetDate)
                    ->orWhereIn('status', ['ongoing', 'in_progress', 'delayed']);
            })
            ->whereNotIn('status', ['cancelled'])
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        foreach ($allActiveAndTodayRoutes as $rt) {
            $rtStatusNorm = strtolower((string) ($rt->status ?: 'scheduled'));
            $capTons = (float) ($rt->truck?->capacity_tons ?: Truck::parseCapacityTons(null, $rt->truck?->truck_type));
            $expected = (float) ($rt->expected_tonnage ?: $capTons * 0.7);
            $actualOrLoad = (float) ($rt->disposal_net_weight_tons ?: ($rt->truck?->current_load_tons ?: 0));
            $stopsArr = is_array($rt->collection_stops) ? $rt->collection_stops : [];
            $totalStops = max(1, count($stopsArr));
            $completedStops = collect($stopsArr)->filter(fn ($s) => strtolower((string) ($s['status'] ?? '')) === 'completed')->count();
            $remainingStopsArr = collect($stopsArr)
                ->filter(fn ($s) => strtolower((string) ($s['status'] ?? 'pending')) !== 'completed')
                ->values()
                ->all();
            $remainingStops = count($remainingStopsArr);
            $lastDone = collect($stopsArr)->reverse()->first(fn ($s) => strtolower((string) ($s['status'] ?? '')) === 'completed');
            $destLabel = $rt->destination_type === 'mrf' ? 'Centralized MRF' : 'Sanitary Landfill';
            $tripCode = 'TRIP-' . str_pad((string) $rt->id, 4, '0', STR_PAD_LEFT);

            if ($rtStatusNorm === 'completed') {
                $completedToday[] = [
                    'route_id' => $rt->id,
                    'trip_code' => $tripCode,
                    'route_name' => $rt->route_name ?: "Route #{$rt->id}",
                    'truck_id' => $rt->truck_id,
                    'truck_number' => $rt->truck?->truck_number ?? 'Unassigned',
                    'plate_number' => $rt->truck?->plate_number ?? 'N/A',
                    'driver_name' => $rt->assignedPersonnel?->name ?? 'Unassigned',
                    'net_weight_tons' => round((float) ($rt->disposal_net_weight_tons ?: $expected), 2),
                    'destination_type' => $rt->destination_type ?: 'sanitary_landfill',
                    'destination_label' => $destLabel,
                    'completed_at' => $rt->disposal_qr_verified_at?->toIso8601String() ?: $rt->updated_at?->toIso8601String(),
                ];
                continue;
            }

            $computedPct = $rt->capacity_overloaded
                ? 100
                : ($actualOrLoad > 0 && $capTons > 0
                    ? min(100, (int) round(($actualOrLoad / $capTons) * 100))
                    : ($completedStops > 0 ? min(95, (int) round(($completedStops / $totalStops) * 85)) : (in_array($rtStatusNorm, ['ongoing', 'in_progress'], true) ? 35 : 0)));

            $startTimeRaw = substr((string) ($rt->getRawOriginal('start_time') ?: '08:00:00'), 0, 8);
            $routeDateStr = $rt->collection_date ? $rt->collection_date->toDateString() : $targetDate;
            $scheduledAt = Carbon::parse("{$routeDateStr} {$startTimeRaw}", 'Asia/Manila');
            $minsSinceStart = $scheduledAt->diffInMinutes($nowManila, false);
            $isWithinDispatchWindow = $minsSinceStart >= -30;
            $isDelayedDeparture = ($rtStatusNorm === 'scheduled' || $rtStatusNorm === 'pending')
                && $rt->depot_qr_verified_at === null
                && $minsSinceStart > 15;

            $departureState = in_array($rtStatusNorm, ['ongoing', 'in_progress'], true)
                ? 'en_route'
                : ($rtStatusNorm === 'delayed' || $isDelayedDeparture
                    ? 'delayed_departure'
                    : ($isWithinDispatchWindow ? 'to_dispatch' : 'scheduled'));

            $lastCheckpoint = $lastDone
                ? ($lastDone['name'] . (!empty($lastDone['purok']) ? ' - ' . $lastDone['purok'] : ''))
                : ($rt->depot_qr_verified_at
                    ? 'CLENRO Depot (Gate QR Verified)'
                    : ($departureState === 'delayed_departure'
                        ? "Overdue by " . max(1, (int) $minsSinceStart) . "m (Awaiting Depot Gate Scan)"
                        : 'Awaiting Depot Gate Scan'));

            $remainingExpectedTons = round($expected * ($remainingStops / $totalStops), 2);
            if ($remainingExpectedTons <= 0) {
                $remainingExpectedTons = round(max(0.5, $expected - $capTons), 2);
            }

            $liveMonitoring[] = [
                'route_id' => $rt->id,
                'trip_code' => $tripCode,
                'route_name' => $rt->route_name ?: "Route #{$rt->id}",
                'truck_id' => $rt->truck_id,
                'truck_number' => $rt->truck?->truck_number ?? 'Unassigned',
                'plate_number' => $rt->truck?->plate_number ?? 'N/A',
                'truck_type' => $rt->truck?->truck_type,
                'capacity_tons' => round($capTons, 1),
                'expected_tonnage' => round($expected, 2),
                'remaining_expected_tons' => $remainingExpectedTons,
                'driver_id' => $rt->assigned_personnel_id,
                'driver_name' => $rt->assignedPersonnel?->name ?? 'Unassigned',
                'status' => $rt->status,
                'departure_state' => $departureState,
                'is_delayed_departure' => $isDelayedDeparture,
                'minutes_overdue' => $isDelayedDeparture ? (int) $minsSinceStart : 0,
                'scheduled_start_time' => substr($startTimeRaw, 0, 5),
                'capacity_pct' => $computedPct,
                'capacity_overloaded' => (bool) $rt->capacity_overloaded,
                'cycle_number' => (int) ($rt->cycle_number ?: 1),
                'last_checkpoint' => $lastCheckpoint,
                'remaining_stops' => $remainingStops,
                'remaining_stops_list' => $remainingStopsArr,
                'total_stops' => $totalStops,
                'destination_type' => $rt->destination_type ?: 'sanitary_landfill',
                'destination_label' => $destLabel,
                'depot_qr_verified' => $rt->depot_qr_verified_at !== null,
                'disposal_qr_verified' => $rt->disposal_qr_verified_at !== null,
                'disposal_net_weight_tons' => $rt->disposal_net_weight_tons,
                'emergency_type' => $rt->emergency_type,
                'emergency_notes' => $rt->emergency_notes,
            ];

            $eligibleRelief = collect($readyToPullOut)->filter(
                fn ($u) => self::classifySpecializedVehicle($u['truck_type'] ?? '') === null
            );
            if ($eligibleRelief->isEmpty()) {
                $eligibleRelief = collect($readyToPullOut);
            }

            if ($rt->capacity_overloaded || $computedPct >= 100) {
                $reliefTruck = $eligibleRelief->sortBy('capacity_tons')->first();
                $recommendationQueue[] = [
                    'queue_key' => "cap-{$rt->id}-" . ((int) ($rt->cycle_number ?: 1) + 1),
                    'type' => 'FULL CAPACITY',
                    'severity' => 'amber',
                    'route_id' => $rt->id,
                    'parent_route_id' => $rt->id,
                    'route_name' => $rt->route_name ?: "Trip #{$rt->id}",
                    'cycle_number' => ((int) ($rt->cycle_number ?: 1)) + 1,
                    'barangay_name' => $rt->barangay?->name,
                    'title' => $rt->barangay?->name ?? ($rt->route_name ?: $tripCode),
                    'suggested_truck_id' => $reliefTruck['truck_id'] ?? $rt->truck_id,
                    'suggested_truck' => $reliefTruck ? "{$reliefTruck['plate_number']} ({$reliefTruck['capacity_tons']}t)" : 'Next available standard unit',
                    'suggested_driver_id' => $rt->assigned_personnel_id ?? ($reliefTruck['driver_id'] ?? null),
                    'driver_name' => $rt->assignedPersonnel?->name ?? 'Assigned Driver',
                    'remaining_stops' => $remainingStopsArr,
                    'expected_tons' => $remainingExpectedTons,
                    'destination_type' => $rt->destination_type ?: 'sanitary_landfill',
                    'message' => "Capacity reached 100% with {$remainingStops} uncollected stop(s). Dispatch Cycle " . ((int) ($rt->cycle_number ?: 1) + 1) . ' or Relief Truck.',
                    'action_type' => 'dispatch_next_cycle',
                ];
                $alertsAndNotifications[] = [
                    'severity' => 'critical',
                    'route_id' => $rt->id,
                    'title' => "{$tripCode} reported 100% capacity at {$lastCheckpoint} — {$remainingStops} stops remaining.",
                    'time_label' => $rt->updated_at ? $rt->updated_at->diffForHumans() : 'Just now',
                ];
            } elseif ($rt->emergency_type === 'breakdown') {
                $reliefTruck = $eligibleRelief->sortByDesc('capacity_tons')->first();
                $recommendationQueue[] = [
                    'queue_key' => "brk-{$rt->id}",
                    'type' => 'EMERGENCY BREAKDOWN',
                    'severity' => 'red',
                    'route_id' => $rt->id,
                    'parent_route_id' => $rt->id,
                    'route_name' => $rt->route_name ?: "Trip #{$rt->id}",
                    'barangay_name' => $rt->barangay?->name,
                    'title' => $rt->barangay?->name ?? ($rt->route_name ?: $tripCode),
                    'suggested_truck_id' => $reliefTruck['truck_id'] ?? null,
                    'suggested_truck' => $reliefTruck ? "{$reliefTruck['plate_number']} ({$reliefTruck['capacity_tons']}t)" : 'Available relief unit',
                    'suggested_driver_id' => $reliefTruck['driver_id'] ?? $rt->assigned_personnel_id,
                    'driver_name' => $rt->assignedPersonnel?->name ?? 'Relief Driver',
                    'remaining_stops' => $remainingStopsArr,
                    'expected_tons' => $remainingExpectedTons,
                    'destination_type' => $rt->destination_type ?: 'sanitary_landfill',
                    'message' => $rt->emergency_notes ?: 'Breakdown reported in the field. Reassign an available standard relief truck & driver.',
                    'action_type' => 'reassign_driver',
                ];
                $alertsAndNotifications[] = [
                    'severity' => 'critical',
                    'route_id' => $rt->id,
                    'title' => "Breakdown report from {$tripCode}: " . ($rt->emergency_notes ?: 'Emergency mechanical halt'),
                    'time_label' => $rt->emergency_reported_at ? Carbon::parse($rt->emergency_reported_at)->diffForHumans() : 'Recent',
                ];
            } elseif ($isDelayedDeparture) {
                $alertsAndNotifications[] = [
                    'severity' => 'critical',
                    'route_id' => $rt->id,
                    'title' => "{$tripCode} ({$rt->truck?->plate_number}) passed scheduled start ({$startTimeRaw}) by " . max(1, (int) $minsSinceStart) . "m without Depot Gate Scan.",
                    'time_label' => 'Delayed Departure',
                ];
            } elseif ($computedPct >= 70) {
                $alertsAndNotifications[] = [
                    'severity' => 'warning',
                    'route_id' => $rt->id,
                    'title' => "{$tripCode} at {$computedPct}% capacity — DSS monitoring remaining {$remainingStops} stops.",
                    'time_label' => $rt->updated_at ? $rt->updated_at->diffForHumans() : 'Live',
                ];
            }
        }

        // Top Truck Selection Recommendation Queue item from priority barangays (excluding specialized units on standard routes)
        if (!empty($priorityList[0]) && !empty($priorityList[0]['recommended_truck'])) {
            $topB = $priorityList[0];
            $recT = $topB['recommended_truck'];
            array_unshift($recommendationQueue, [
                'queue_key' => "sel-" . ($topB['barangay_id'] ?? md5((string) $topB['barangay_name'])),
                'type' => 'TRUCK SELECTION',
                'severity' => 'blue',
                'barangay_name' => $topB['barangay_name'],
                'title' => $topB['barangay_name'],
                'suggested_truck_id' => $recT['truck_id'] ?? null,
                'suggested_truck' => "{$recT['plate_number']} ({$recT['capacity_tons']}t)",
                'suggested_driver_id' => $recT['driver_id'] ?? null,
                'expected_tons' => $topB['expected_tons'],
                'waste_scope' => 'standard',
                'message' => "{$recT['plate_number']} covers the {$topB['expected_tons']}t historical average with safe headroom.",
                'action_type' => 'create_dispatch',
            ]);
        }

        // 5. MRF Monitoring & WACS (Waste Analysis and Characterization Study)
        $allLogs = CollectionLog::get(['amount_collected', 'unit', 'waste_type', 'destination_type']);
        $wacsTotals = ['Residual' => 0.0, 'Biodegradable' => 0.0, 'Recyclable' => 0.0, 'Special Waste' => 0.0];
        $mrfDivertedTons = 0.0;
        $landfillNetTons = 0.0;

        foreach ($allLogs as $l) {
            $tons = CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit);
            $wt = strtolower((string) ($l->waste_type ?: 'Residual'));
            if (str_contains($wt, 'bio') || str_contains($wt, 'organic')) {
                $wacsTotals['Biodegradable'] += $tons;
            } elseif (str_contains($wt, 'recycl')) {
                $wacsTotals['Recyclable'] += $tons;
            } elseif (str_contains($wt, 'special') || str_contains($wt, 'hazard')) {
                $wacsTotals['Special Waste'] += $tons;
            } else {
                $wacsTotals['Residual'] += $tons;
            }

            if ($l->destination_type === 'mrf' || str_contains($wt, 'bio') || str_contains($wt, 'recycl')) {
                $mrfDivertedTons += $tons;
            } else {
                $landfillNetTons += $tons;
            }
        }

        $sumLoggedTons = array_sum($wacsTotals);
        // Combine live logs with official CDO WACS baselines when live logs are sparse
        $wacsSummary = $sumLoggedTons > 0 ? [
            'total_tons' => round($sumLoggedTons, 2),
            'residual_pct' => round(($wacsTotals['Residual'] / $sumLoggedTons) * 100, 1),
            'biodegradable_pct' => round(($wacsTotals['Biodegradable'] / $sumLoggedTons) * 100, 1),
            'recyclable_pct' => round(($wacsTotals['Recyclable'] / $sumLoggedTons) * 100, 1),
            'special_pct' => round(($wacsTotals['Special Waste'] / $sumLoggedTons) * 100, 1),
            'residual_tons' => round($wacsTotals['Residual'], 2),
            'biodegradable_tons' => round($wacsTotals['Biodegradable'], 2),
            'recyclable_tons' => round($wacsTotals['Recyclable'], 2),
            'special_tons' => round($wacsTotals['Special Waste'], 2),
            'source' => 'live_collection_logs',
        ] : [
            'total_tons' => 0.0,
            'residual_pct' => 54.0,
            'biodegradable_pct' => 28.0,
            'recyclable_pct' => 15.0,
            'special_pct' => 3.0,
            'residual_tons' => 0.0,
            'biodegradable_tons' => 0.0,
            'recyclable_tons' => 0.0,
            'special_tons' => 0.0,
            'source' => 'cdo_wacs_baseline',
        ];

        $mrfRoutesNet = (float) CollectionRoute::where('destination_type', 'mrf')->whereNotNull('disposal_net_weight_tons')->sum('disposal_net_weight_tons');
        $landfillRoutesNet = (float) CollectionRoute::where('destination_type', 'sanitary_landfill')->whereNotNull('disposal_net_weight_tons')->sum('disposal_net_weight_tons');
        $totalMrfTons = round($mrfDivertedTons + $mrfRoutesNet, 2);
        $totalLandfillTons = round($landfillNetTons + $landfillRoutesNet, 2);
        $combinedFacilityTons = $totalMrfTons + $totalLandfillTons;

        $topDemandTons = round(array_sum(array_column(array_slice($priorityList, 0, 10), 'expected_tons')), 2);
        $totalDriversCount = $allDrivers->count();
        $driverReadinessPct = $totalDriversCount > 0
            ? round(($availableDriversCount / $totalDriversCount) * 100, 1)
            : 0.0;
        $fleetOperationalPct = $totalFleetCapacityTons > 0
            ? round(($operationalCapacityTons / $totalFleetCapacityTons) * 100, 1)
            : 0.0;
        $manpowerReadinessPct = $totalDriversCount > 0 || $totalFleetCapacityTons > 0
            ? round(($fleetOperationalPct * 0.5) + ($driverReadinessPct * 0.5), 1)
            : 0.0;
        $capacityUtilizationPct = $operationalCapacityTons > 0
            ? round(($deployedCapacityTons / $operationalCapacityTons) * 100, 1)
            : 0.0;

        $historicalChartList = $priorityList;
        usort($historicalChartList, function ($a, $b) {
            $hasA = ($a['historical_records'] ?? 0) > 0 ? 1 : 0;
            $hasB = ($b['historical_records'] ?? 0) > 0 ? 1 : 0;
            if ($hasA !== $hasB) {
                return $hasB <=> $hasA;
            }
            return ($b['expected_tons'] ?? 0) <=> ($a['expected_tons'] ?? 0);
        });

        return response()->json([
            'success' => true,
            'date' => $targetDate,
            'metrics' => [
                'total_trucks' => $trucks->count(),
                'operational_trucks_count' => count($readyToPullOut) + count($currentlyDeployed),
                'ready_trucks_count' => count($readyToPullOut),
                'deployed_trucks_count' => count($currentlyDeployed),
                'on_route_trucks_count' => $onRouteTrucksCount,
                'to_dispatch_trucks_count' => $toDispatchTrucksCount,
                'maintenance_trucks_count' => count($pulledOutOfService),
                'maintenance_only_count' => $maintenanceOnlyCount,
                'inactive_trucks_count' => $inactiveOnlyCount,
                'driver_unavailable_trucks_count' => count($driverUnavailableList),
                'total_fleet_capacity_tons' => round($totalFleetCapacityTons, 2),
                'operational_capacity_tons' => round($operationalCapacityTons, 2),
                'available_capacity_tons' => round($availableCapacityTons, 2),
                'deployed_capacity_tons' => round($deployedCapacityTons, 2),
                'avg_truck_capacity_tons' => $avgTruckCap,
                'fleet_operational_pct' => $fleetOperationalPct,
                'driver_readiness_pct' => $driverReadinessPct,
                'capacity_manpower_pct' => $manpowerReadinessPct,
                'capacity_utilization_pct' => $capacityUtilizationPct,
                'total_drivers' => $totalDriversCount,
                'available_drivers' => $availableDriversCount,
                'manpower_readiness_pct' => $manpowerReadinessPct,
                'active_crew_headcount' => $activeCrewHeadcount,
                'total_crew_headcount' => $totalCrewHeadcount,
                'top10_demand_tons' => $topDemandTons,
                'estimated_trips_needed_top10' => (int) ceil($topDemandTons / $avgTruckCap),
                'routes_scheduled_on_date' => $routesOnDate->count(),
                'routes_needing_attention_count' => $routesNeedingAttention->count(),
                'mrf_diverted_tons' => $totalMrfTons,
                'landfill_net_tons' => $totalLandfillTons,
                'mrf_diversion_pct' => $combinedFacilityTons > 0 ? round(($totalMrfTons / $combinedFacilityTons) * 100, 1) : 0.0,
            ],
            'route_dss' => $routeDss,
            'priority_barangays' => array_slice($priorityList, 0, 20),
            'historical_barangay_chart' => array_slice($historicalChartList, 0, 6),
            'fleet_availability' => [
                'ready_to_pull_out' => $readyToPullOut,
                'currently_deployed' => $currentlyDeployed,
                'pulled_out_of_service' => $pulledOutOfService,
                'driver_unavailable' => $driverUnavailableList,
                'available_relief_drivers' => $availableReliefDrivers,
                'available_drivers' => $availableDriversList,
                'busy_drivers' => $busyDriversList,
            ],
            'live_monitoring' => $liveMonitoring,
            'completed_today' => $completedToday,
            'recommendation_queue' => array_slice($recommendationQueue, 0, 8),
            'alerts_and_notifications' => array_slice($alertsAndNotifications, 0, 10),
            'mrf_wacs_summary' => [
                'mrf_diverted_tons' => $totalMrfTons,
                'landfill_net_tons' => $totalLandfillTons,
                'diversion_rate_pct' => $combinedFacilityTons > 0 ? round(($totalMrfTons / $combinedFacilityTons) * 100, 1) : 0.0,
                'wacs' => $wacsSummary,
            ],
            'routes_needing_attention' => $routesNeedingAttention,
        ]);
    }

    /**
     * Rank all fleet trucks against expected route volume (smallest available truck covering volume first).
     */
    private function rankFleetForVolume($trucks, float $expectedTons, array $absentOrLeaveIds, array $activeRouteByTruckId = []): array
    {
        $candidates = [];
        foreach ($trucks as $t) {
            $capTons = Truck::resolveVehicleTypeMaxCapacity($t->truck_type, $t->capacity, $t->capacity_tons);
            $utilPct = $capTons > 0 ? (int) round(($expectedTons / $capTons) * 100) : 999;
            $rawStatus = strtolower((string) ($t->status ?: 'available'));
            $activeTrip = $activeRouteByTruckId[(int) $t->id] ?? null;
            $activeTripStatus = $activeTrip ? strtolower((string) $activeTrip->status) : null;
            $tripCode = $activeTrip ? ('TRIP-' . str_pad((string) $activeTrip->id, 4, '0', STR_PAD_LEFT)) : null;

            $isInMaint = $rawStatus === 'maintenance';
            $isUncommissioned = $rawStatus === 'inactive';
            $isDelayed = !$isInMaint && !$isUncommissioned && $activeTripStatus === 'delayed';
            $isOnRoute = !$isInMaint && !$isUncommissioned && !$isDelayed
                && ($rawStatus === 'on_route' || in_array($activeTripStatus, ['ongoing', 'in_progress'], true));
            $isToDispatch = !$isInMaint && !$isUncommissioned && !$isDelayed && !$isOnRoute
                && in_array($activeTripStatus, ['scheduled', 'pending'], true);
            $isAvailable = !$isInMaint && !$isUncommissioned && !$isDelayed && !$isOnRoute && !$isToDispatch;

            $status = $isInMaint
                ? 'maintenance'
                : ($isUncommissioned
                    ? 'inactive'
                    : ($isDelayed
                        ? 'delayed'
                        : ($isOnRoute ? 'on_route' : ($isToDispatch ? 'to_dispatch' : 'available'))));

            $drv = $t->driver;
            $drvStatus = strtolower((string) ($drv?->personnel_status ?? 'active'));
            $drvAbsent = $drv ? in_array((int) $drv->id, $absentOrLeaveIds, true) : false;

            $statusBadge = $isAvailable
                ? 'Available'
                : ($isToDispatch
                    ? 'To Dispatch'
                    : ($isDelayed
                        ? 'Alert / Delayed'
                        : ($isOnRoute ? 'Out for Collection' : ($isInMaint ? 'Under maintenance' : 'Uncommissioned'))));

            $warning = null;
            if ($isInMaint) {
                $breakdowns = (int) ($t->breakdown_count_90d ?? 0);
                $warning = $breakdowns > 0
                    ? "Maintenance hold — {$breakdowns} breakdown(s) in 90 days"
                    : 'Currently under maintenance';
            } elseif ($isUncommissioned) {
                $warning = 'Uncommissioned / inactive unit';
            } elseif ($isToDispatch) {
                $warning = "Assigned to {$tripCode}" . ($activeTrip?->route_name ? " ({$activeTrip->route_name})" : '') . ' — awaiting depot QR scan';
            } elseif ($isDelayed) {
                $warning = "Delayed / alert on {$tripCode}";
            } elseif ($isOnRoute) {
                $warning = $tripCode ? "Currently active on {$tripCode}" : 'Currently active on route';
            } elseif ($utilPct > 100) {
                $warning = 'Overloaded (' . $utilPct . '% utilization) — exceeds truck capacity';
            }

            // Score: prefer available, fits within 100% capacity, smallest wasted headroom, 0 breakdowns
            $fitScore = 10000;
            if ($isAvailable) {
                $fitScore = $utilPct <= 100
                    ? (100 - $utilPct) + ((int) ($t->breakdown_count_90d ?? 0) * 50)
                    : 500 + ($utilPct - 100);
            } elseif ($isToDispatch) {
                $fitScore = 2500 + $utilPct;
            } elseif ($isOnRoute || $isDelayed) {
                $fitScore = 3000 + $utilPct;
            } elseif ($isInMaint) {
                $fitScore = 6000 + $utilPct;
            } else {
                $fitScore = 8000 + $utilPct;
            }

            $candidates[] = [
                'truck_id' => $t->id,
                'truck_number' => $t->truck_number,
                'plate_number' => $t->plate_number,
                'qr_code' => $t->qr_code,
                'truck_type' => $t->truck_type ?: 'Compactor Truck',
                'capacity_tons' => round($capTons, 1),
                'crew_size' => (int) ($t->crew_size ?: 3),
                'status' => $status,
                'status_badge' => $statusBadge,
                'utilization_pct' => $utilPct,
                'headroom_tons' => round($capTons - $expectedTons, 2),
                'breakdown_count_90d' => (int) ($t->breakdown_count_90d ?? 0),
                'last_maintenance_date' => $t->last_maintenance_date?->toDateString(),
                'driver_id' => $drv?->id,
                'driver_name' => $drv?->name ?? 'Unassigned',
                'driver_ready' => $drv && !$drvAbsent && !in_array($drvStatus, ['on_leave', 'inactive'], true),
                'selectable' => $isAvailable,
                'warning' => $warning,
                'is_recommended' => false,
                '_score' => $fitScore,
            ];
        }

        usort($candidates, fn ($a, $b) => $a['_score'] <=> $b['_score']);

        $bestIdx = null;
        foreach ($candidates as $idx => $c) {
            if ($c['selectable']) {
                $bestIdx = $idx;
                break;
            }
        }

        if ($bestIdx !== null) {
            $candidates[$bestIdx]['is_recommended'] = true;
            $b = $candidates[$bestIdx];
            $candidates[$bestIdx]['historical_basis'] = [
                "Expected route load of {$expectedTons} t calculated from historical barangay records",
                $b['utilization_pct'] <= 100
                    ? "Selected truck covers {$expectedTons} t at {$b['utilization_pct']}% utilization ({$b['headroom_tons']} t headroom)"
                    : "Largest available truck ({$b['capacity_tons']} t); triggers multi-cycle / overflow support for remaining load",
                "Truck & Driver pools are decoupled — assign any available on-duty driver below",
                "Maintenance check: {$b['breakdown_count_90d']} breakdown(s) in last 90 days",
            ];
            $candidates[$bestIdx]['why_this_truck'] = $b['utilization_pct'] <= 100
                ? "{$b['plate_number']} ({$b['capacity_tons']} t) covers {$expectedTons} t at {$b['utilization_pct']}% utilization with headroom for peak stops, avoiding overload."
                : "{$b['plate_number']} ({$b['capacity_tons']} t) is the highest-capacity available truck. Dispatch Cycle 2 or relief haul once 100% capacity is reached.";
        }

        return array_map(function ($c) {
            unset($c['_score']);
            return $c;
        }, $candidates);
    }

    /**
     * Resolve default collection schedule (date & HH:MM route time) for the primary selected barangay stop.
     */
    private function resolveDefaultScheduleForStops(array $stopBreakdown, string $fallbackDate): array
    {
        $todayStr = Carbon::now('Asia/Manila')->toDateString();
        $primaryName = trim((string) ($stopBreakdown[0]['barangay_name'] ?? ''));

        $matchedSchedule = null;
        if ($primaryName !== '') {
            $brgyIds = Barangay::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($primaryName)])->pluck('id');
            if ($brgyIds->isNotEmpty()) {
                // Prefer upcoming or today's active schedule first, otherwise fall back to most recent recurring/saved schedule
                $matchedSchedule = CollectionSchedule::whereIn('barangay_id', $brgyIds)
                    ->where('active', true)
                    ->whereDate('date', '>=', $todayStr)
                    ->orderBy('date')
                    ->orderBy('pickup_time')
                    ->first()
                    ?? CollectionSchedule::whereIn('barangay_id', $brgyIds)
                        ->where('active', true)
                        ->orderByDesc('date')
                        ->orderByDesc('id')
                        ->first();
            }
        }

        $rawTime = $matchedSchedule?->pickup_time ? substr((string) $matchedSchedule->pickup_time, 0, 5) : '06:00';
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $rawTime)) {
            $rawTime = '06:00';
        }

        $resolvedDate = $fallbackDate ?: $todayStr;
        if ($matchedSchedule?->date) {
            $schedDateStr = $matchedSchedule->date->toDateString();
            if ($schedDateStr >= $todayStr) {
                $resolvedDate = $schedDateStr;
            }
        }

        try {
            $formattedTime = Carbon::createFromFormat('H:i', $rawTime, 'Asia/Manila')->format('g:i A');
        } catch (\Throwable) {
            $formattedTime = $rawTime;
        }

        $dayLabel = $matchedSchedule?->day ?: Carbon::parse($resolvedDate, 'Asia/Manila')->format('l');

        return [
            'barangay_name' => $primaryName ?: null,
            'collection_date' => $resolvedDate,
            'start_time' => $rawTime,
            'day' => $dayLabel,
            'schedule_type' => $matchedSchedule?->schedule_type ?: 'Regular Collection',
            'has_saved_schedule' => (bool) $matchedSchedule,
            'source_label' => ($matchedSchedule && $primaryName !== '')
                ? "{$primaryName} default schedule ({$dayLabel} • {$formattedTime})"
                : "Default dispatch schedule ({$formattedTime})",
        ];
    }

    /**
     * Identify specialized units (Hazardous/Healthcare or Arterial Street Sweeper)
     * excluded from standard residential/barangay collection routes unless flagged.
     */
    private static function classifySpecializedVehicle(?string $truckType): ?string
    {
        $lower = strtolower(trim((string) $truckType));
        if ($lower === '') {
            return null;
        }
        if (str_contains($lower, 'hazard') || str_contains($lower, 'healthcare') || str_contains($lower, 'medical') || str_contains($lower, 'infectious')) {
            return 'hazardous';
        }
        if (str_contains($lower, 'sweeper') || str_contains($lower, 'vacuum') || str_contains($lower, 'arterial')) {
            return 'sweeper';
        }
        return null;
    }

    private function computeNextFreeTime($routes): string
    {
        if ($routes->isEmpty()) {
            return 'Available now';
        }
        $latestEnd = null;
        foreach ($routes as $r) {
            $rawEnd = (string) ($r->getRawOriginal('estimated_arrival_time') ?: $r->getRawOriginal('end_time') ?: '');
            if ($rawEnd !== '' && ($latestEnd === null || $rawEnd > $latestEnd)) {
                $latestEnd = $rawEnd;
            }
        }
        if (!$latestEnd) {
            return 'Available after current trip';
        }
        try {
            return Carbon::createFromFormat('H:i:s', strlen($latestEnd) === 5 ? $latestEnd . ':00' : substr($latestEnd, 0, 8))
                ->addMinutes(15)
                ->format('g:i A');
        } catch (\Throwable) {
            return substr($latestEnd, 0, 5);
        }
    }
}
