<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;
use App\Models\CollectionRoute;
use App\Models\Report;
use App\Models\Truck;
use App\Models\User;
use App\Services\CollectionDssSyncService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DispatchDecisionController extends Controller
{
    /**
     * Historical-data-driven dispatch recommendations, volume-to-truck calculator,
     * fleet availability board, and capacity/manpower readiness metrics.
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

        $routesOnDate = CollectionRoute::with(['truck:id,truck_number,plate_number', 'assignedPersonnel:id,name', 'barangay:id,name'])
            ->whereDate('collection_date', $targetDate)
            ->whereNotIn('status', ['cancelled'])
            ->orderBy('start_time')
            ->get();

        $readyToPullOut = [];
        $currentlyDeployed = [];
        $pulledOutOfService = [];
        $driverUnavailableList = [];

        $totalFleetCapacityTons = 0.0;
        $availableCapacityTons = 0.0;
        $deployedCapacityTons = 0.0;
        $totalCrewHeadcount = 0;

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
            $nextFreeTime = $this->computeNextFreeTime($truckRoutesToday);

            $unitCard = [
                'truck_id' => $truck->id,
                'truck_number' => $truck->truck_number,
                'plate_number' => $truck->plate_number,
                'truck_type' => $truck->truck_type ?: 'Compactor Truck',
                'capacity' => $truck->capacity ?: "12 m³ (Approx. {$capTons} MT)",
                'capacity_tons' => round($capTons, 2),
                'crew_size' => $crewSize,
                'operating_zone' => $truck->operating_zone ?: 'Poblacion Core',
                'current_location' => $truck->current_location,
                'truck_status' => $truck->status ?: 'available',
                'driver_id' => $driver?->id,
                'driver_name' => $driver?->name ?? 'Unassigned',
                'driver_employee_code' => $driver?->employee_code,
                'driver_status' => $isDriverAbsent ? 'absent_today' : ($driver ? $driverStatus : 'unassigned'),
                'is_driver_available' => !$isDriverUnavailable,
                'trips_today' => $truckRoutesToday->count(),
                'next_free_time' => $nextFreeTime,
            ];

            if (in_array($truck->status, ['maintenance', 'inactive'], true)) {
                $pulledOutOfService[] = $unitCard;
            } elseif ($isDriverUnavailable) {
                $driverUnavailableList[] = array_merge($unitCard, [
                    'reason' => !$driver
                        ? 'No driver assigned to truck'
                        : ($isDriverAbsent ? 'Driver marked absent / on leave in Attendance' : "Driver status is {$driverStatus}"),
                ]);
            } elseif ($truck->status === 'on_route') {
                $deployedCapacityTons += $capTons;
                $currentlyDeployed[] = $unitCard;
            } else {
                $availableCapacityTons += $capTons;
                $readyToPullOut[] = $unitCard;
            }
        }

        // Relief/pool drivers (active, available today, not assigned to any truck)
        $availableReliefDrivers = [];
        $availableDriversCount = 0;
        foreach ($allDrivers as $drv) {
            $st = strtolower((string) ($drv->personnel_status ?: 'active'));
            $isOff = in_array($st, ['on_leave', 'inactive', 'maintenance'], true)
                || in_array((int) $drv->id, $absentOrLeaveIds, true);
            if (!$isOff) {
                $availableDriversCount++;
                if ($drv->drivenTrucks->isEmpty()) {
                    $availableReliefDrivers[] = [
                        'id' => $drv->id,
                        'name' => $drv->name,
                        'employee_code' => $drv->employee_code,
                        'assigned_zone' => $drv->assigned_zone,
                        'shift_schedule' => $drv->shift_schedule,
                    ];
                }
            }
        }

        // Upcoming/today routes whose driver is unavailable or truck is out of service
        $routesNeedingAttention = CollectionRoute::with(['truck:id,truck_number,plate_number,status', 'assignedPersonnel:id,name,personnel_status,is_archived', 'barangay:id,name'])
            ->whereDate('collection_date', '>=', $targetDate)
            ->whereIn('status', ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed'])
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
                return $truckBad || $drvOff;
            })
            ->map(function (CollectionRoute $r) use ($absentOrLeaveIds, $targetDate) {
                $reasons = [];
                if ($r->truck && in_array($r->truck->status, ['maintenance', 'inactive'], true)) {
                    $reasons[] = "Truck {$r->truck->truck_number} is {$r->truck->status}";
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

        $openReportsByBrgy = Report::whereIn('status', ['pending', 'in_progress'])
            ->selectRaw('barangay_id, COUNT(*) as open_count')
            ->groupBy('barangay_id')
            ->pluck('open_count', 'barangay_id');

        $lastPickupByBrgy = CollectionRoute::where('status', 'completed')
            ->selectRaw('barangay_id, MAX(collection_date) as last_date')
            ->groupBy('barangay_id')
            ->pluck('last_date', 'barangay_id');

        $scheduledTodayBrgyIds = $routesOnDate->pluck('barangay_id')->filter()->unique()->all();

        $barangays = Barangay::where('is_active', true)->orderBy('id')->get(['id', 'name', 'code', 'description']);
        $priorityList = [];

        foreach ($barangays as $brgy) {
            $key = mb_strtolower(trim((string) $brgy->name));
            $hist = $pileupStats->get($key);
            $openReports = (int) ($openReportsByBrgy[$brgy->id] ?? 0);
            $lastPickup = $lastPickupByBrgy[$brgy->id] ?? null;
            $daysSincePickup = $lastPickup
                ? max(0, (int) Carbon::parse($lastPickup)->diffInDays(Carbon::parse($targetDate), false))
                : 7;

            $avgTons = $hist ? round((float) $hist->avg_tons, 2) : ($openReports > 0 ? 3.5 : 2.2);
            $expectedTons = round($avgTons + ($openReports * 0.75) + ($daysSincePickup >= 4 ? 0.6 : 0.0), 2);
            $expectedVolumeM3 = round($expectedTons * 2.5, 2);
            $trucksNeeded = (int) max(1, ceil($expectedTons / $avgTruckCap));
            $slaBreaches = $hist ? (int) $hist->sla_breaches : 0;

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

            // Match best available truck to pull out (zone match first, then capacity match)
            $matchedTruck = collect($readyToPullOut)->first(function ($t) use ($brgy) {
                return str_contains(mb_strtolower((string) $t['operating_zone']), mb_strtolower((string) $brgy->name));
            }) ?? collect($readyToPullOut)->sortByDesc('capacity_tons')->first();

            $priorityList[] = [
                'barangay_id' => $brgy->id,
                'barangay_name' => $brgy->name,
                'barangay_code' => $brgy->code,
                'historical_records' => $hist ? (int) $hist->record_count : 0,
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
        }

        usort($priorityList, fn ($a, $b) => $b['priority_score'] <=> $a['priority_score']);

        $topDemandTons = round(array_sum(array_column(array_slice($priorityList, 0, 10), 'expected_tons')), 2);
        $totalDriversCount = $allDrivers->count();
        $manpowerReadinessPct = $totalDriversCount > 0
            ? round(($availableDriversCount / $totalDriversCount) * 100, 1)
            : 0.0;
        $capacityUtilizationPct = $totalFleetCapacityTons > 0
            ? round(($deployedCapacityTons / $totalFleetCapacityTons) * 100, 1)
            : 0.0;

        return response()->json([
            'success' => true,
            'date' => $targetDate,
            'metrics' => [
                'total_trucks' => $trucks->count(),
                'ready_trucks_count' => count($readyToPullOut),
                'deployed_trucks_count' => count($currentlyDeployed),
                'maintenance_trucks_count' => count($pulledOutOfService),
                'driver_unavailable_trucks_count' => count($driverUnavailableList),
                'total_fleet_capacity_tons' => round($totalFleetCapacityTons, 2),
                'available_capacity_tons' => round($availableCapacityTons, 2),
                'deployed_capacity_tons' => round($deployedCapacityTons, 2),
                'avg_truck_capacity_tons' => $avgTruckCap,
                'capacity_utilization_pct' => $capacityUtilizationPct,
                'total_drivers' => $totalDriversCount,
                'available_drivers' => $availableDriversCount,
                'manpower_readiness_pct' => $manpowerReadinessPct,
                'total_crew_headcount' => $totalCrewHeadcount,
                'top10_demand_tons' => $topDemandTons,
                'estimated_trips_needed_top10' => (int) ceil($topDemandTons / $avgTruckCap),
                'routes_scheduled_on_date' => $routesOnDate->count(),
                'routes_needing_attention_count' => $routesNeedingAttention->count(),
            ],
            'priority_barangays' => array_slice($priorityList, 0, 20),
            'fleet_availability' => [
                'ready_to_pull_out' => $readyToPullOut,
                'currently_deployed' => $currentlyDeployed,
                'pulled_out_of_service' => $pulledOutOfService,
                'driver_unavailable' => $driverUnavailableList,
                'available_relief_drivers' => $availableReliefDrivers,
            ],
            'routes_needing_attention' => $routesNeedingAttention,
        ]);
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
