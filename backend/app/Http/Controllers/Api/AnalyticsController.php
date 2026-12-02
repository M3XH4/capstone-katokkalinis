<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;
use App\Models\CollectionRoute;
use App\Models\CollectionSchedule;
use App\Models\Contract;
use App\Models\Contractor;
use App\Models\Inspection;
use App\Models\Report;
use App\Models\Truck;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Violation;
use App\Services\CollectionDssSyncService;
use App\Services\VendorComplianceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | DASHBOARD OVERVIEW
    |--------------------------------------------------------------------------
    */

    public function overview(Request $request)
    {
        $buildPayload = function () {
            try {
                CollectionDssSyncService::syncUnsyncedCollectionLogs();
            } catch (\Throwable) {
                // Keep endpoint resilient in partial test DB schemas
            }

            // Single-pass reads shared across summary & cross-module analytics (eliminates N+1 and duplicate full scans)
            $allLogs = CollectionLog::get([
                'barangay_name',
                'amount_collected',
                'unit',
                'waste_type',
                'is_finalized',
                'server_timestamp',
                'created_at',
            ]);

            $todayStr = Carbon::now('Asia/Manila')->toDateString();
            $logsTotal = $allLogs->count();
            $logsTons = 0.0;
            $todayTons = 0.0;
            foreach ($allLogs as $l) {
                $tons = CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit);
                $logsTons += $tons;
                if ($l->created_at && $l->created_at->toDateString() === $todayStr) {
                    $todayTons += $tons;
                }
            }

            // Single aggregate query for CLENRO pileup summary instead of 3 separate table scans
            $pileupAgg = ClenroPileupReport::selectRaw(
                'COUNT(*) as total_count, COALESCE(SUM(estimated_tonnage), 0) as total_tonnage, COALESCE(SUM(waste_volume_m3), 0) as total_volume'
            )->first();

            // Single query for trucks reused by totals, status breakdown & contractor fleet split
            $allTrucks = Truck::get(['id', 'status', 'contractor_id', 'operating_zone', 'truck_type', 'capacity', 'capacity_tons', 'crew_size']);
            $activeRoutesToday = CollectionRoute::where(function ($q) use ($todayStr) {
                $q->whereDate('collection_date', '>=', $todayStr)
                    ->whereIn('status', ['scheduled', 'pending', 'ongoing', 'in_progress', 'delayed']);
            })->orWhereIn('status', ['ongoing', 'in_progress', 'delayed'])
                ->get(['id', 'truck_id', 'status', 'route_name'])
                ->groupBy('truck_id');

            $effectiveCounts = ['available' => 0, 'to_dispatch' => 0, 'on_route' => 0, 'delayed' => 0, 'maintenance' => 0, 'inactive' => 0];
            $totalCapTons = 0.0;
            $operationalCapTons = 0.0;
            $activeCrewCount = 0;
            $totalCrewCount = 0;
            $activeTruckZones = [];

            foreach ($allTrucks as $tr) {
                $rawSt = strtolower((string) ($tr->status ?: 'available'));
                $trRoute = $activeRoutesToday->get($tr->id)?->first();
                $rtSt = $trRoute ? strtolower((string) $trRoute->status) : null;
                $capT = $tr->capacity_tons !== null && (float) $tr->capacity_tons > 0
                    ? (float) $tr->capacity_tons
                    : Truck::parseCapacityTons($tr->capacity, $tr->truck_type);
                $crewN = (int) ($tr->crew_size ?: 3);
                $totalCapTons += $capT;
                $totalCrewCount += $crewN;

                if (in_array($rawSt, ['maintenance', 'inactive'], true)) {
                    $eff = $rawSt;
                } elseif ($rtSt === 'delayed') {
                    $eff = 'delayed';
                } elseif ($rawSt === 'on_route' || in_array($rtSt, ['ongoing', 'in_progress'], true)) {
                    $eff = 'on_route';
                } elseif (in_array($rtSt, ['scheduled', 'pending'], true)) {
                    $eff = 'to_dispatch';
                } else {
                    $eff = 'available';
                }

                $effectiveCounts[$eff] = ($effectiveCounts[$eff] ?? 0) + 1;
                if (!in_array($eff, ['maintenance', 'inactive'], true)) {
                    $operationalCapTons += $capT;
                    $activeCrewCount += $crewN;
                }
                if (in_array($eff, ['on_route', 'to_dispatch', 'delayed'], true)) {
                    $zoneLbl = $tr->operating_zone ?: $trRoute?->route_name;
                    if (!empty($zoneLbl)) {
                        $activeTruckZones[] = $zoneLbl;
                    }
                }
            }
            $trucksByStatus = collect($effectiveCounts);
            $fleetCapOperationalPct = $totalCapTons > 0 ? round(($operationalCapTons / $totalCapTons) * 100, 1) : 0.0;

            // Single query for personnel & attendance reused by both employee_attendance and attendance_analytics (eliminates N+1)
            $fieldPersonnel = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['driver', 'employee']))
                ->with('roles:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'employee_code', 'assigned_zone', 'personnel_status']);
            $driversOnly = $fieldPersonnel->filter(
                fn ($u) => $u->roles->contains('name', 'driver')
            )->values();
            $allAttendance = Attendance::get(['user_id', 'status', 'date']);
            $attendanceByUser = $allAttendance->groupBy('user_id');

            $employeeAttendance = $driversOnly->map(function ($employee) use ($attendanceByUser) {
                $records = $attendanceByUser->get($employee->id, collect());
                return [
                    'id'         => $employee->id,
                    'name'       => $employee->name,
                    'present'    => $records->where('status', 'present')->count(),
                    'late'       => $records->where('status', 'late')->count(),
                    'absent'     => $records->where('status', 'absent')->count(),
                    'on_leave'   => $records->where('status', 'on_leave')->count(),
                    'total_days' => $records->count(),
                ];
            })->values();

            // Single query for reports reused by totals, reports_by_status & reports_analytics
            $allReports = Report::with('barangay:id,name')
                ->get(['id', 'barangay_id', 'title', 'location', 'status', 'created_at', 'updated_at']);
            $reportsByStatus = $allReports->groupBy('status')->map->count();

            $vendorInspection = $this->vendorInspectionAnalytics();
            $contractorAnalytics = $this->contractorAnalytics($allTrucks);

            // Single consolidated query for active user & role counts (keeps overview <= 22 queries)
            $roleCounts = DB::table('users')
                ->leftJoin('user_roles', 'users.id', '=', 'user_roles.user_id')
                ->leftJoin('roles', 'user_roles.role_id', '=', 'roles.id')
                ->where('users.is_archived', false)
                ->selectRaw("
                    COUNT(DISTINCT users.id) as total_users,
                    COUNT(DISTINCT CASE WHEN roles.name = 'resident' THEN users.id END) as total_residents,
                    COUNT(DISTINCT CASE WHEN roles.name IN ('admin', 'barangay_admin') THEN users.id END) as total_barangay_admins,
                    COUNT(DISTINCT CASE WHEN roles.name = 'inspector' THEN users.id END) as total_inspectors
                ")
                ->first();

            $totalUsers = (int) ($roleCounts->total_users ?? 0);
            $totalResidents = (int) ($roleCounts->total_residents ?? 0);
            $totalBarangayAdmins = (int) ($roleCounts->total_barangay_admins ?? 0);
            $totalInspectors = (int) ($roleCounts->total_inspectors ?? 0);

            $totalCapacityTons = (float) $allTrucks->sum('capacity_tons');
            $activeCapacityTons = (float) $allTrucks->whereIn('status', ['available', 'on_route'])->sum('capacity_tons');
            $deployedCapacityTons = (float) $allTrucks->where('status', 'on_route')->sum('capacity_tons');
            $availableDriversCount = $driversOnly->filter(
                fn ($d) => !in_array(strtolower((string) ($d->personnel_status ?? 'active')), ['on_leave', 'inactive', 'suspended'], true)
            )->count();

            $todayTripsAgg = CollectionRoute::whereDate('collection_date', $todayStr)
                ->selectRaw("COUNT(*) as total, COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed")
                ->first();
            $todayTripsScheduled = (int) ($todayTripsAgg->total ?? 0);
            $todayTripsCompleted = (int) ($todayTripsAgg->completed ?? 0);

            return [
                'success' => true,
                'message' => 'Analytics retrieved successfully.',

                'totals' => [
                    'users'           => $totalUsers,
                    'residents'       => $totalResidents,
                    'barangay_admins' => $totalBarangayAdmins,
                    'inspectors'      => $totalInspectors,
                    'employees'     => $driversOnly->count(),
                    'contractors'   => $contractorAnalytics['total_contractors'],
                    'vendors'       => $vendorInspection['total_vendors'],
                    'reports'       => $allReports->count(),
                    'trucks'        => $allTrucks->count(),
                    'active_trucks' => (int) (($effectiveCounts['on_route'] ?? 0) + ($effectiveCounts['delayed'] ?? 0)),
                    'to_dispatch_trucks' => (int) ($effectiveCounts['to_dispatch'] ?? 0),
                    'ready_trucks'  => (int) ($effectiveCounts['available'] ?? 0),
                    'maintenance_trucks' => (int) ($effectiveCounts['maintenance'] ?? 0),
                    'inactive_trucks' => (int) ($effectiveCounts['inactive'] ?? 0),
                    'operational_trucks' => max(0, $allTrucks->count() - (int) ($effectiveCounts['maintenance'] ?? 0) - (int) ($effectiveCounts['inactive'] ?? 0)),
                    'total_fleet_capacity_tons' => round($totalCapTons, 2),
                    'operational_capacity_tons' => round($operationalCapTons, 2),
                    'operational_capacity_pct' => $fleetCapOperationalPct,
                    'active_crew_headcount' => $activeCrewCount,
                    'total_crew_headcount' => $totalCrewCount,
                ],

                'dispatch_readiness' => [
                    'total_fleet_capacity_tons' => round($totalCapacityTons, 2),
                    'active_fleet_capacity_tons' => round($activeCapacityTons, 2),
                    'deployed_capacity_tons' => round($deployedCapacityTons, 2),
                    'fleet_utilization_percent' => $activeCapacityTons > 0
                        ? round(($deployedCapacityTons / $activeCapacityTons) * 100, 1)
                        : 0.0,
                    'total_drivers' => $driversOnly->count(),
                    'ready_drivers' => $availableDriversCount,
                    'driver_readiness_percent' => $driversOnly->count() > 0
                        ? round(($availableDriversCount / $driversOnly->count()) * 100, 1)
                        : 0.0,
                    'today_trips_dispatched' => $todayTripsScheduled,
                    'today_trips_completed' => $todayTripsCompleted,
                ],

                'collection_summary' => [
                    'total_logs' => $logsTotal,
                    'total_tons_collected' => round($logsTons, 2),
                    'today_tons_collected' => round($todayTons, 2),
                    'pileup_reports_count' => (int) ($pileupAgg->total_count ?? 0),
                    'pileup_total_tonnage' => round((float) ($pileupAgg->total_tonnage ?? 0), 2),
                    'pileup_total_volume_m3' => round((float) ($pileupAgg->total_volume ?? 0), 2),
                ],

                'reports_by_status' => $reportsByStatus,

                'trucks_by_status' => $trucksByStatus,

                'active_truck_zones' => $activeTruckZones,

                'employee_attendance' => $employeeAttendance,

                'barangay_stats' => $this->barangayStats(),

                'market_compliance' => [
                    'total_inspections' => $vendorInspection['total_inspections'],
                    'flagged_markets'   => $vendorInspection['flagged_inspections'],
                    'threshold'         => InspectionController::COMPLIANCE_FLAG_THRESHOLD,
                ],

                // Expanded Cross-Module Analytics
                'waste_analytics' => $this->wasteAnalytics($allLogs),
                'route_schedule_analytics' => $this->routeScheduleAnalytics(),
                'barangay_overcapacity' => $this->barangayOvercapacityAnalytics(),
                'vendor_inspection_analytics' => $vendorInspection,
                'reports_analytics' => $this->reportsAnalytics($allReports),
                'attendance_analytics' => $this->attendanceAnalytics($fieldPersonnel, $allAttendance, $attendanceByUser),
                'contractor_analytics' => $contractorAnalytics,
            ];
        };

        $bypassCache = $request->boolean('fresh') || app()->runningUnitTests();
        $payload = $bypassCache
            ? $buildPayload()
            : Cache::remember('analytics_overview_payload_v3', 10, $buildPayload);

        return response()->json($payload);
    }


    /*
    |--------------------------------------------------------------------------
    | BARANGAY ANALYTICS — Drill-Down Endpoint
    |--------------------------------------------------------------------------
    |
    | Returns all barangays grouped into CDO zones, with vendor/report counts
    | and GPS coordinates for the static location map pin.
    |
    */

    public function barangayAnalytics()
    {
        $barangays = Barangay::withCount(['vendors', 'reports'])
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $zones = [
            'All Barangays (Barangay 1-40)' => [
                'zone'          => 'All Barangays (Barangay 1-40)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Sector North (Barangay 1-10)' => [
                'zone'          => 'Sector North (Barangay 1-10)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Sector South (Barangay 11-20)' => [
                'zone'          => 'Sector South (Barangay 11-20)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Sector East (Barangay 21-30)' => [
                'zone'          => 'Sector East (Barangay 21-30)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Sector West (Barangay 31-40)' => [
                'zone'          => 'Sector West (Barangay 31-40)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Cogon Market Zone' => [
                'zone'          => 'Cogon Market Zone',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Carmen Market Zone' => [
                'zone'          => 'Carmen Market Zone',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
            'Expanded Barangays (Outside 1-40)' => [
                'zone'          => 'Expanded Barangays (Outside 1-40)',
                'barangays'     => [],
                'total_vendors' => 0,
                'total_reports' => 0,
            ],
        ];

        foreach ($barangays as $brgy) {
            $item = [
                'id'          => $brgy->id,
                'name'        => $brgy->name,
                'code'        => $brgy->code,
                'vendors'     => $brgy->vendors_count,
                'reports'     => $brgy->reports_count,
                'latitude'    => $brgy->latitude,
                'longitude'   => $brgy->longitude,
                'description' => $brgy->description,
            ];

            // Barangay 1 to 40 assignment
            if (preg_match('/^Barangay\s+([1-9]|[1-3][0-9]|40)\b/i', $brgy->name, $m)) {
                $num = (int) $m[1];
                $zones['All Barangays (Barangay 1-40)']['barangays'][] = $item;
                $zones['All Barangays (Barangay 1-40)']['total_vendors'] += $brgy->vendors_count;
                $zones['All Barangays (Barangay 1-40)']['total_reports'] += $brgy->reports_count;

                if ($num >= 1 && $num <= 10) {
                    $zones['Sector North (Barangay 1-10)']['barangays'][] = $item;
                    $zones['Sector North (Barangay 1-10)']['total_vendors'] += $brgy->vendors_count;
                    $zones['Sector North (Barangay 1-10)']['total_reports'] += $brgy->reports_count;
                } elseif ($num >= 11 && $num <= 20) {
                    $zones['Sector South (Barangay 11-20)']['barangays'][] = $item;
                    $zones['Sector South (Barangay 11-20)']['total_vendors'] += $brgy->vendors_count;
                    $zones['Sector South (Barangay 11-20)']['total_reports'] += $brgy->reports_count;
                } elseif ($num >= 21 && $num <= 30) {
                    $zones['Sector East (Barangay 21-30)']['barangays'][] = $item;
                    $zones['Sector East (Barangay 21-30)']['total_vendors'] += $brgy->vendors_count;
                    $zones['Sector East (Barangay 21-30)']['total_reports'] += $brgy->reports_count;
                } elseif ($num >= 31 && $num <= 40) {
                    $zones['Sector West (Barangay 31-40)']['barangays'][] = $item;
                    $zones['Sector West (Barangay 31-40)']['total_vendors'] += $brgy->vendors_count;
                    $zones['Sector West (Barangay 31-40)']['total_reports'] += $brgy->reports_count;
                }
            } else {
                $zones['Expanded Barangays (Outside 1-40)']['barangays'][] = $item;
                $zones['Expanded Barangays (Outside 1-40)']['total_vendors'] += $brgy->vendors_count;
                $zones['Expanded Barangays (Outside 1-40)']['total_reports'] += $brgy->reports_count;
            }

            // Markets assignment
            $lower = strtolower($brgy->name);
            if (str_contains($lower, 'cogon') || in_array($brgy->name, ['Barangay 33', 'Barangay 39', 'Barangay 40'])) {
                $zones['Cogon Market Zone']['barangays'][] = $item;
                $zones['Cogon Market Zone']['total_vendors'] += $brgy->vendors_count;
                $zones['Cogon Market Zone']['total_reports'] += $brgy->reports_count;
            }
            if (str_contains($lower, 'carmen')) {
                $zones['Carmen Market Zone']['barangays'][] = $item;
                $zones['Carmen Market Zone']['total_vendors'] += $brgy->vendors_count;
                $zones['Carmen Market Zone']['total_reports'] += $brgy->reports_count;
            }
        }

        $filtered = array_values(array_filter($zones, fn ($z) => count($z['barangays']) > 0));

        return response()->json([
            'success' => true,
            'message' => 'Barangay analytics retrieved successfully.',
            'zones'   => $filtered,
            'totals'  => [
                'barangays' => $barangays->count(),
                'vendors'   => $barangays->sum('vendors_count'),
                'reports'   => $barangays->sum('reports_count'),
            ],
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | EMPLOYEE PERFORMANCE (attendance-based)
    |--------------------------------------------------------------------------
    */

    private function employeeAttendanceSummary()
    {
        $employees = User::whereHas('roles', fn ($q) => $q->where('name', 'driver'))->get();

        return $employees->map(function ($employee) {
            $records = Attendance::where('user_id', $employee->id)->get();

            return [
                'id'         => $employee->id,
                'name'       => $employee->name,
                'present'    => $records->where('status', 'present')->count(),
                'late'       => $records->where('status', 'late')->count(),
                'absent'     => $records->where('status', 'absent')->count(),
                'on_leave'   => $records->where('status', 'on_leave')->count(),
                'total_days' => $records->count(),
            ];
        })->values();
    }


    /*
    |--------------------------------------------------------------------------
    | BARANGAY-LEVEL ANALYTICS
    |--------------------------------------------------------------------------
    */

    private function barangayStats()
    {
        $barangays = Barangay::withCount(['vendors', 'reports'])->get();

        return $barangays->map(function ($barangay) {
            return [
                'id'      => $barangay->id,
                'name'    => $barangay->name,
                'vendors' => $barangay->vendors_count,
                'reports' => $barangay->reports_count,
            ];
        })->values();
    }


    /*
    |--------------------------------------------------------------------------
    | MARKET COMPLIANCE SUMMARY
    |--------------------------------------------------------------------------
    */

    private function marketCompliance()
    {
        $flagged = Inspection::where('total_score', '<=', InspectionController::COMPLIANCE_FLAG_THRESHOLD)->count();
        $total   = Inspection::count();

        return [
            'total_inspections' => $total,
            'flagged_markets'   => $flagged,
            'threshold'         => InspectionController::COMPLIANCE_FLAG_THRESHOLD,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: WASTE TRENDS, COMPOSITION & TOP LOCATIONS
    |--------------------------------------------------------------------------
    */

    private function wasteAnalytics($prefetchedLogs = null): array
    {
        $logs = $prefetchedLogs ?? CollectionLog::get([
            'barangay_name',
            'amount_collected',
            'unit',
            'waste_type',
            'is_finalized',
            'server_timestamp',
            'created_at',
        ]);

        $today = Carbon::now('Asia/Manila')->startOfDay();
        $dailyMap = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $key = $day->toDateString();
            $dailyMap[$key] = [
                'date' => $key,
                'label' => $day->format('M j'),
                'day_short' => $day->format('D'),
                'tons' => 0.0,
                'logs_count' => 0,
            ];
        }

        $typeMap = [];
        $locationMap = [];
        $totalTons = 0.0;
        $finalizedTons = 0.0;
        $pendingTons = 0.0;
        $finalizedLogs = 0;
        $pendingLogs = 0;

        foreach ($logs as $log) {
            $tons = CollectionDssSyncService::toMetricTons((float) $log->amount_collected, $log->unit);
            $totalTons += $tons;

            if ($log->is_finalized) {
                $finalizedTons += $tons;
                $finalizedLogs++;
            } else {
                $pendingTons += $tons;
                $pendingLogs++;
            }

            $ts = $log->server_timestamp ?? $log->created_at;
            if ($ts) {
                $dateKey = Carbon::parse($ts)->timezone('Asia/Manila')->toDateString();
                if (isset($dailyMap[$dateKey])) {
                    $dailyMap[$dateKey]['tons'] += $tons;
                    $dailyMap[$dateKey]['logs_count']++;
                }
            }

            $typeName = trim((string) ($log->waste_type ?: 'Residual'));
            if (!isset($typeMap[$typeName])) {
                $typeMap[$typeName] = ['type' => $typeName, 'tons' => 0.0, 'count' => 0];
            }
            $typeMap[$typeName]['tons'] += $tons;
            $typeMap[$typeName]['count']++;

            $locName = trim((string) ($log->barangay_name ?: 'Unassigned Zone'));
            if (!isset($locationMap[$locName])) {
                $locationMap[$locName] = ['location' => $locName, 'tons' => 0.0, 'logs_count' => 0];
            }
            $locationMap[$locName]['tons'] += $tons;
            $locationMap[$locName]['logs_count']++;
        }

        $dailyTrend = array_values(array_map(function ($d) {
            $d['tons'] = round($d['tons'], 2);
            return $d;
        }, $dailyMap));

        usort($typeMap, fn ($a, $b) => $b['tons'] <=> $a['tons']);
        $byWasteType = array_values(array_map(function ($item) use ($totalTons) {
            $item['tons'] = round($item['tons'], 2);
            $item['pct'] = $totalTons > 0 ? round(($item['tons'] / $totalTons) * 100, 1) : 0.0;
            return $item;
        }, $typeMap));

        usort($locationMap, fn ($a, $b) => $b['tons'] <=> $a['tons']);
        $topLocations = array_slice(array_values(array_map(function ($item) {
            $item['tons'] = round($item['tons'], 2);
            return $item;
        }, $locationMap)), 0, 5);

        return [
            'total_logs' => $finalizedLogs + $pendingLogs,
            'total_tons' => round($totalTons, 2),
            'finalized_tons' => round($finalizedTons, 2),
            'pending_tons' => round($pendingTons, 2),
            'finalized_logs' => $finalizedLogs,
            'pending_logs' => $pendingLogs,
            'daily_trend' => $dailyTrend,
            'by_waste_type' => $byWasteType,
            'top_locations' => $topLocations,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: COLLECTION ROUTES & SCHEDULES EXECUTION
    |--------------------------------------------------------------------------
    */

    private function routeScheduleAnalytics(): array
    {
        $routes = CollectionRoute::with([
            'truck:id,truck_number,plate_number,status',
            'stops:id,collection_route_id,stop_order',
        ])->get([
            'id',
            'route_name',
            'truck_id',
            'collection_stops',
            'collection_date',
            'status',
        ]);

        $todayStr = Carbon::now('Asia/Manila')->toDateString();
        $scheduled = 0;
        $ongoing = 0;
        $completed = 0;
        $delayed = 0;
        $cancelled = 0;
        $todayRoutes = 0;
        $totalStops = 0;
        $completedStops = 0;
        $routeTruckConflicts = [];
        $routeDates = [];

        foreach ($routes as $rt) {
            $st = strtolower((string) ($rt->status ?? 'scheduled'));
            if ($st === 'completed') {
                $completed++;
            } elseif ($st === 'ongoing' || $st === 'in_progress') {
                $ongoing++;
                if ($rt->truck && strtolower((string) ($rt->truck->status ?? '')) !== 'on_route') {
                    $routeTruckConflicts[] = [
                        'route_id' => $rt->id,
                        'route_name' => $rt->route_name ?: "Route #{$rt->id}",
                        'route_status' => $st,
                        'collection_date' => $rt->collection_date ? Carbon::parse($rt->collection_date)->toDateString() : null,
                        'truck_id' => $rt->truck->id,
                        'truck_number' => $rt->truck->truck_number,
                        'plate_number' => $rt->truck->plate_number,
                        'truck_status' => $rt->truck->status ?? 'available',
                    ];
                }
            } elseif ($st === 'delayed') {
                $delayed++;
            } elseif ($st === 'cancelled') {
                $cancelled++;
            } else {
                $scheduled++;
            }

            $rtDate = $rt->collection_date ? Carbon::parse($rt->collection_date)->toDateString() : null;
            if ($rtDate) {
                $routeDates[] = $rtDate;
                if ($rtDate === $todayStr) {
                    $todayRoutes++;
                }
            }

            // Prefer JSON collection_stops when populated, otherwise fall back to relational collection_route_stops
            $stops = is_array($rt->collection_stops) && count($rt->collection_stops) > 0
                ? $rt->collection_stops
                : null;

            if ($stops !== null) {
                $totalStops += count($stops);
                foreach ($stops as $s) {
                    if (is_array($s) && strtolower((string) ($s['status'] ?? '')) === 'completed') {
                        $completedStops++;
                    }
                }
            } elseif ($rt->relationLoaded('stops') && $rt->stops->isNotEmpty()) {
                $stopCount = $rt->stops->count();
                $totalStops += $stopCount;
                if ($st === 'completed') {
                    $completedStops += $stopCount;
                }
            }
        }

        $totalRoutes = $routes->count();
        $activeDenom = max(0, $totalRoutes - $cancelled);
        $completionRate = $activeDenom > 0 ? round(($completed / $activeDenom) * 100, 1) : null;
        $stopsCompletionPct = $totalStops > 0 ? round(($completedStops / $totalStops) * 100, 1) : null;

        sort($routeDates);
        $dateRange = count($routeDates) > 0
            ? ['start' => $routeDates[0], 'end' => $routeDates[count($routeDates) - 1]]
            : null;

        $upcomingSchedules = 0;
        try {
            $upcomingSchedules = CollectionSchedule::whereDate('date', '>=', $todayStr)->count();
        } catch (\Throwable) {
        }

        return [
            'total_routes' => $totalRoutes,
            'scheduled' => $scheduled,
            'ongoing' => $ongoing,
            'completed' => $completed,
            'delayed' => $delayed,
            'cancelled' => $cancelled,
            'today_routes_count' => $todayRoutes,
            'upcoming_schedules_count' => $upcomingSchedules,
            'completion_rate_pct' => $completionRate,
            'total_stops' => $totalStops,
            'completed_stops' => $completedStops,
            'stops_completion_pct' => $stopsCompletionPct,
            'route_truck_conflicts' => $routeTruckConflicts,
            'date_range' => $dateRange,
        ];
    }

    /**
     * Identify barangays currently experiencing route or disposal capacity overload.
     */
    private function barangayOvercapacityAnalytics(): array
    {
        $todayStr = Carbon::now('Asia/Manila')->toDateString();

        $activeRoutes = CollectionRoute::with([
            'truck:id,truck_number,plate_number,truck_type,capacity_tons,capacity,current_load_tons,status',
            'barangay:id,name,historical_daily_tons',
        ])
            ->where(function ($q) use ($todayStr) {
                $q->whereDate('collection_date', '>=', $todayStr)
                    ->orWhereIn('status', ['ongoing', 'in_progress', 'delayed']);
            })
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->orderByDesc('id')
            ->get();

        $historicalLookup = Barangay::where('is_active', true)
            ->get(['name', 'historical_daily_tons'])
            ->mapWithKeys(fn ($b) => [mb_strtolower(trim((string) $b->name)) => (float) ($b->historical_daily_tons ?? 0)]);

        $overcapacityMap = [];
        $totalOverflowTons = 0.0;
        $maxUtilPct = 0;

        foreach ($activeRoutes as $rt) {
            $truckCap = $rt->truck
                ? ($rt->truck->capacity_tons !== null && (float) $rt->truck->capacity_tons > 0
                    ? (float) $rt->truck->capacity_tons
                    : Truck::parseCapacityTons($rt->truck->capacity, $rt->truck->truck_type))
                : 6.5;
            $truckCap = max(0.5, (float) $truckCap);

            $stops = is_array($rt->collection_stops) ? $rt->collection_stops : [];
            $stopNames = [];
            $historicalSum = 0.0;
            foreach ($stops as $s) {
                $name = is_array($s) ? trim((string) ($s['name'] ?? $s['location_name'] ?? '')) : trim((string) $s);
                if ($name !== '') {
                    $stopNames[] = $name;
                    $historicalSum += (float) ($historicalLookup->get(mb_strtolower($name), 0.0));
                }
            }
            if (empty($stopNames) && $rt->barangay?->name) {
                $stopNames[] = trim((string) $rt->barangay->name);
                $historicalSum += (float) ($rt->barangay->historical_daily_tons ?? 0.0);
            }

            $expectedTons = (float) ($rt->expected_tonnage ?? 0);
            if ($expectedTons <= 0 && $historicalSum > 0) {
                $expectedTons = $historicalSum;
            }
            $currentLoad = (float) ($rt->truck?->current_load_tons ?? 0);
            $effectiveLoad = max($expectedTons, $currentLoad);
            $utilPct = (int) round(($effectiveLoad / $truckCap) * 100);
            $isOverloaded = (bool) $rt->capacity_overloaded || ($effectiveLoad > $truckCap);

            if (!$isOverloaded) {
                continue;
            }

            $overflow = max(0.0, round($effectiveLoad - $truckCap, 2));
            $totalOverflowTons += $overflow;
            if ($utilPct > $maxUtilPct) {
                $maxUtilPct = $utilPct;
            }

            $tripCode = 'TRIP-' . str_pad((string) $rt->id, 4, '0', STR_PAD_LEFT);
            foreach ($stopNames as $bName) {
                $key = mb_strtolower($bName);
                if (!isset($overcapacityMap[$key]) || $utilPct > $overcapacityMap[$key]['utilization_pct']) {
                    $overcapacityMap[$key] = [
                        'barangay_name' => $bName,
                        'route_id' => $rt->id,
                        'trip_code' => $tripCode,
                        'route_name' => $rt->route_name ?: $tripCode,
                        'truck_id' => $rt->truck_id,
                        'truck_plate' => $rt->truck?->plate_number ?: ($rt->truck?->truck_number ?: 'Unassigned'),
                        'expected_tons' => round($effectiveLoad, 2),
                        'truck_capacity_tons' => round($truckCap, 2),
                        'overflow_tons' => $overflow,
                        'utilization_pct' => max(100, $utilPct),
                        'capacity_overloaded' => (bool) $rt->capacity_overloaded,
                    ];
                }
            }
        }

        $items = array_values($overcapacityMap);
        usort($items, fn ($a, $b) => $b['utilization_pct'] <=> $a['utilization_pct'] ?: $b['overflow_tons'] <=> $a['overflow_tons']);

        return [
            'count' => count($items),
            'total_overflow_tons' => round($totalOverflowTons, 2),
            'max_utilization_pct' => $maxUtilPct,
            'primary_barangay' => $items[0]['barangay_name'] ?? null,
            'summary_names' => !empty($items)
                ? implode(', ', array_map(fn ($i) => $i['barangay_name'], array_slice($items, 0, 3)))
                    . (count($items) > 3 ? ' +' . (count($items) - 3) . ' more' : '')
                : 'None',
            'barangays' => $items,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: MARKET VENDORS, INSPECTIONS & VIOLATIONS
    |--------------------------------------------------------------------------
    */

    private function vendorInspectionAnalytics(): array
    {
        $vendors = Vendor::get(['id', 'status', 'compliance_score', 'compliance_grade', 'market']);
        $inspections = Inspection::orderByDesc('inspected_at')
            ->orderByDesc('id')
            ->get(['id', 'vendor_id', 'total_score', 'status', 'decision', 'inspected_at']);

        // Group inspections by vendor so vendors with un-synced compliance_grade ('N/A'/null) derive their current grade from their latest completed inspection
        $inspectionsByVendor = $inspections->groupBy('vendor_id');

        $totalVendors = $vendors->count();
        $approvedVendors = 0;
        $pendingVendors = 0;
        $suspendedVendors = 0;
        $gradeDist = ['A' => 0, 'B' => 0, 'C' => 0];
        $ungradedVendors = 0;

        foreach ($vendors as $v) {
            $st = strtolower((string) ($v->status ?? 'pending'));
            if (in_array($st, ['approved', 'active', 'compliant'], true)) {
                $approvedVendors++;
            } elseif (in_array($st, ['suspended', 'rejected', 'non_compliant', 'flagged'], true)) {
                $suspendedVendors++;
            } else {
                $pendingVendors++;
            }

            $g = strtoupper(trim((string) ($v->compliance_grade ?? '')));
            if (!isset($gradeDist[$g]) && !in_array($g, ['D', 'F'], true)) {
                $vendorInspections = $inspectionsByVendor->get($v->id, collect());
                $latest = $vendorInspections->first(
                    fn ($i) => strtolower((string) $i->status) === 'completed' && strtolower((string) $i->decision) === 'accepted'
                ) ?: $vendorInspections->first(
                    fn ($i) => strtolower((string) $i->status) === 'completed'
                ) ?: $vendorInspections->first();

                if ($latest && $latest->total_score !== null) {
                    $g = VendorComplianceService::calculateGradeLetter((int) $latest->total_score);
                }
            }

            if (isset($gradeDist[$g])) {
                $gradeDist[$g]++;
            } elseif (in_array($g, ['D', 'F'], true)) {
                $gradeDist['C']++;
            } else {
                $ungradedVendors++;
            }
        }

        $totalInspections = $inspections->count();
        $flaggedInspections = $inspections->filter(
            fn ($i) => (int) ($i->total_score ?? 0) <= InspectionController::COMPLIANCE_FLAG_THRESHOLD
        )->count();
        $passedInspections = max(0, $totalInspections - $flaggedInspections);
        $avgScore = $totalInspections > 0
            ? round((float) $inspections->avg('total_score'), 1)
            : null;
        $passRatePct = $totalInspections > 0
            ? round(($passedInspections / $totalInspections) * 100, 1)
            : null;

        $totalViolations = 0;
        $openViolations = 0;
        $resolvedViolations = 0;
        $totalPenalties = 0.0;
        try {
            $violations = Violation::get(['status', 'penalty']);
            $totalViolations = $violations->count();
            foreach ($violations as $vl) {
                $vst = strtolower((string) ($vl->status ?? 'pending'));
                if (in_array($vst, ['resolved', 'closed', 'paid'], true)) {
                    $resolvedViolations++;
                } else {
                    $openViolations++;
                }
                if ($vl->penalty !== null && $vl->penalty !== '') {
                    $numeric = (float) preg_replace('/[^0-9.]/', '', (string) $vl->penalty);
                    $totalPenalties += $numeric;
                }
            }
        } catch (\Throwable) {
        }

        return [
            'total_vendors' => $totalVendors,
            'approved_vendors' => $approvedVendors,
            'pending_vendors' => $pendingVendors,
            'suspended_vendors' => $suspendedVendors,
            'total_inspections' => $totalInspections,
            'passed_inspections' => $passedInspections,
            'flagged_inspections' => $flaggedInspections,
            'pass_rate_pct' => $passRatePct,
            'avg_compliance_score' => $avgScore,
            'threshold' => InspectionController::COMPLIANCE_FLAG_THRESHOLD,
            'grade_distribution' => $gradeDist,
            'ungraded_vendors' => $ungradedVendors,
            'total_violations' => $totalViolations,
            'open_violations' => $openViolations,
            'resolved_violations' => $resolvedViolations,
            'total_penalties_php' => round($totalPenalties, 2),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: CITIZEN & DRIVER FIELD REPORTS
    |--------------------------------------------------------------------------
    */

    private function reportsAnalytics($prefetchedReports = null): array
    {
        $reports = $prefetchedReports ?? Report::with('barangay:id,name')
            ->get(['id', 'barangay_id', 'title', 'location', 'status', 'created_at', 'updated_at']);

        $total = $reports->count();
        $pending = 0;
        $inProgress = 0;
        $resolved = 0;
        $rejected = 0;
        $driverFieldIssues = 0;
        $brgyCounts = [];
        $turnaroundHoursList = [];
        $reportDates = [];

        foreach ($reports as $r) {
            if ($r->created_at) {
                $reportDates[] = Carbon::parse($r->created_at)->timezone('Asia/Manila')->toDateString();
            }
            $st = strtolower((string) ($r->status ?? 'pending'));
            if (in_array($st, ['resolved', 'completed', 'closed'], true)) {
                $resolved++;
                if ($r->created_at && $r->updated_at) {
                    $hrs = max(0.1, round($r->created_at->diffInMinutes($r->updated_at) / 60, 1));
                    $turnaroundHoursList[] = $hrs;
                }
            } elseif (in_array($st, ['in_progress', 'ongoing', 'investigating', 'reviewed'], true)) {
                $inProgress++;
            } elseif (in_array($st, ['rejected', 'dismissed'], true)) {
                $rejected++;
            } else {
                $pending++;
            }

            if (str_contains(strtolower((string) $r->title), 'driver')) {
                $driverFieldIssues++;
            }

            $bName = $r->barangay?->name ?: (trim((string) $r->location) ?: 'General CDO');
            $brgyCounts[$bName] = ($brgyCounts[$bName] ?? 0) + 1;
        }

        arsort($brgyCounts);
        $topBarangays = [];
        foreach (array_slice($brgyCounts, 0, 5, true) as $name => $count) {
            $topBarangays[] = ['name' => $name, 'count' => $count];
        }

        $avgTurnaroundHours = count($turnaroundHoursList) > 0
            ? round(array_sum($turnaroundHoursList) / count($turnaroundHoursList), 1)
            : null;

        sort($reportDates);
        $dateRange = count($reportDates) > 0
            ? ['start' => $reportDates[0], 'end' => $reportDates[count($reportDates) - 1]]
            : null;

        return [
            'total_reports' => $total,
            'pending' => $pending,
            'in_progress' => $inProgress,
            'resolved' => $resolved,
            'rejected' => $rejected,
            'resolution_rate_pct' => $total > 0 ? round(($resolved / $total) * 100, 1) : null,
            'avg_turnaround_hours' => $avgTurnaroundHours,
            'driver_field_issues' => $driverFieldIssues,
            'top_barangays' => $topBarangays,
            'date_range' => $dateRange,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: WORKFORCE & DRIVER ATTENDANCE
    |--------------------------------------------------------------------------
    */

    private function attendanceAnalytics($prefetchedPersonnel = null, $prefetchedAttendance = null, $prefetchedGrouped = null): array
    {
        $drivers = $prefetchedPersonnel ?? User::whereHas('roles', fn ($q) => $q->whereIn('name', ['driver', 'employee']))
            ->orderBy('name')
            ->get(['id', 'name', 'employee_code', 'assigned_zone']);

        $allAttendance = $prefetchedAttendance ?? Attendance::get(['user_id', 'status', 'date']);
        $todayStr = Carbon::now('Asia/Manila')->toDateString();

        $present = $allAttendance->where('status', 'present')->count();
        $late = $allAttendance->where('status', 'late')->count();
        $absent = $allAttendance->where('status', 'absent')->count();
        $onLeave = $allAttendance->where('status', 'on_leave')->count();
        $totalRecords = $allAttendance->count();
        $loggedStaffCount = $allAttendance->pluck('user_id')->filter()->unique()->count();

        $normalizeDateStr = function ($att): ?string {
            $raw = method_exists($att, 'getRawOriginal') ? $att->getRawOriginal('date') : null;
            if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}/', $raw, $m)) {
                return $m[0];
            }
            if ($att->date) {
                return Carbon::parse($att->date)->timezone('Asia/Manila')->toDateString();
            }
            return null;
        };

        $attDates = [];
        $todayRecords = $allAttendance->filter(function ($a) use ($todayStr, $normalizeDateStr, &$attDates) {
            $dStr = $normalizeDateStr($a);
            if ($dStr) {
                $attDates[] = $dStr;
            }
            return $dStr === $todayStr;
        });

        sort($attDates);
        $dateRange = count($attDates) > 0
            ? ['start' => $attDates[0], 'end' => $attDates[count($attDates) - 1]]
            : null;

        $grouped = $prefetchedGrouped ?? $allAttendance->groupBy('user_id');
        $roster = $drivers->map(function ($emp) use ($grouped) {
            $recs = $grouped->get($emp->id, collect());
            return [
                'id' => $emp->id,
                'name' => $emp->name,
                'employee_code' => $emp->employee_code,
                'assigned_zone' => $emp->assigned_zone,
                'present' => $recs->where('status', 'present')->count(),
                'late' => $recs->where('status', 'late')->count(),
                'absent' => $recs->where('status', 'absent')->count(),
                'on_leave' => $recs->where('status', 'on_leave')->count(),
                'total_days' => $recs->count(),
            ];
        })->values();

        return [
            'total_personnel' => $drivers->count(),
            'logged_staff_count' => $loggedStaffCount,
            'total_records' => $totalRecords,
            'present' => $present,
            'late' => $late,
            'absent' => $absent,
            'on_leave' => $onLeave,
            'attendance_rate_pct' => $totalRecords > 0 ? round((($present + $late) / $totalRecords) * 100, 1) : null,
            'today_date' => $todayStr,
            'today_records' => $todayRecords->count(),
            'today_present' => $todayRecords->where('status', 'present')->count(),
            'today_late' => $todayRecords->where('status', 'late')->count(),
            'today_absent' => $todayRecords->where('status', 'absent')->count(),
            'today_on_leave' => $todayRecords->where('status', 'on_leave')->count(),
            'date_range' => $dateRange,
            'roster' => $roster,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CROSS-MODULE ANALYTICS: CONTRACTORS & HAULING PARTNERS
    |--------------------------------------------------------------------------
    */

    private function contractorAnalytics($prefetchedTrucks = null): array
    {
        $contractors = Contractor::withCount('trucks')->get(['id', 'contractor_code', 'company_name', 'status']);
        $totalContractors = $contractors->count();
        $activeContractors = $contractors->filter(fn ($c) => strtolower((string) ($c->status ?? 'active')) === 'active')->count();

        $contracts = Contract::get(['contractor_id', 'contract_value', 'performance', 'status']);
        $totalContracts = $contracts->count();
        $activeContracts = $contracts->filter(fn ($c) => strtolower((string) ($c->status ?? 'active')) === 'active')->count();
        $totalValue = (float) $contracts->sum('contract_value');
        $avgPerf = $totalContracts > 0 ? round((float) $contracts->avg('performance'), 1) : null;

        if ($prefetchedTrucks !== null) {
            $contractorTrucks = $prefetchedTrucks->filter(fn ($t) => !empty($t->contractor_id))->count();
            $inHouseTrucks = $prefetchedTrucks->count() - $contractorTrucks;
        } else {
            $contractorTrucks = Truck::whereNotNull('contractor_id')->count();
            $inHouseTrucks = Truck::whereNull('contractor_id')->count();
        }

        $contractsByContractor = $contracts->groupBy('contractor_id');
        $partners = $contractors->map(function ($c) use ($contractsByContractor) {
            $cList = $contractsByContractor->get($c->id, collect());
            return [
                'id' => $c->id,
                'code' => $c->contractor_code,
                'company_name' => $c->company_name,
                'status' => $c->status ?: 'active',
                'trucks_count' => (int) ($c->trucks_count ?? 0),
                'contracts_count' => $cList->count(),
                'contract_value' => round((float) $cList->sum('contract_value'), 2),
                'avg_performance' => $cList->count() > 0 ? round((float) $cList->avg('performance'), 1) : 0.0,
            ];
        })->sortByDesc('trucks_count')->take(5)->values();

        return [
            'total_contractors' => $totalContractors,
            'active_contractors' => $activeContractors,
            'inactive_contractors' => max(0, $totalContractors - $activeContractors),
            'total_contracts' => $totalContracts,
            'active_contracts' => $activeContracts,
            'total_contract_value' => round($totalValue, 2),
            'avg_performance_score' => $avgPerf,
            'in_house_trucks' => $inHouseTrucks,
            'contractor_trucks' => $contractorTrucks,
            'partners' => $partners,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | EXPECTED HISTORICAL AVERAGE VS ACTUAL RECORDED WEIGHT COMPARISON
    |--------------------------------------------------------------------------
    */

    public function weightComparison(Request $request)
    {
        $days = max(1, min(90, (int) $request->query('days', 7)));
        $since = Carbon::now('Asia/Manila')->subDays($days)->startOfDay();

        $barangays = Barangay::where('is_active', true)->orderBy('id')->get(['id', 'name', 'code']);

        // Historical baseline per barangay from clenro_pileup_reports (grouped by location_zone)
        $historicalByZone = ClenroPileupReport::selectRaw('LOWER(location_zone) as zone_key, AVG(estimated_tonnage) as avg_tons, COUNT(*) as sample_count')
            ->whereNotNull('location_zone')
            ->groupByRaw('LOWER(location_zone)')
            ->get()
            ->keyBy('zone_key');

        // Actual logs in the selected window
        $recentLogs = CollectionLog::where('created_at', '>=', $since)
            ->get(['barangay_id', 'barangay_name', 'amount_collected', 'unit']);

        $actualByBrgyId = [];
        foreach ($recentLogs as $log) {
            $bId = $log->barangay_id;
            if (!$bId && $log->barangay_name) {
                $matched = $barangays->first(fn ($b) => strcasecmp($b->name, $log->barangay_name) === 0);
                $bId = $matched?->id;
            }
            if ($bId) {
                $tons = CollectionDssSyncService::toMetricTons((float) $log->amount_collected, $log->unit);
                $actualByBrgyId[$bId] = ($actualByBrgyId[$bId] ?? 0.0) + $tons;
            }
        }

        $rows = $barangays->map(function ($b) use ($historicalByZone, $actualByBrgyId) {
            $hist = $historicalByZone->get(strtolower(trim($b->name)));
            $expectedAvg = $hist ? round((float) $hist->avg_tons, 2) : 0.0;
            $actualTons = round((float) ($actualByBrgyId[$b->id] ?? 0.0), 2);
            $varianceTons = round($actualTons - $expectedAvg, 2);
            $variancePct = $expectedAvg > 0 ? round(($varianceTons / $expectedAvg) * 100, 1) : 0.0;

            $anomaly = 'normal';
            if ($expectedAvg > 0 && $actualTons <= 0) {
                $anomaly = 'missed_or_zero';
            } elseif ($expectedAvg > 0 && $variancePct <= -25) {
                $anomaly = 'under_collected';
            } elseif ($expectedAvg > 0 && $variancePct >= 25) {
                $anomaly = 'over_collected';
            }

            return [
                'barangay_id' => $b->id,
                'barangay_name' => $b->name,
                'code' => $b->code,
                'expected_avg_tons' => $expectedAvg,
                'actual_recorded_tons' => $actualTons,
                'variance_tons' => $varianceTons,
                'variance_percent' => $variancePct,
                'sample_count' => $hist ? (int) $hist->sample_count : 0,
                'anomaly_flag' => $anomaly,
                'needs_verification' => $anomaly !== 'normal',
            ];
        })->values();

        return response()->json([
            'success' => true,
            'window_days' => $days,
            'anomalies_count' => $rows->where('needs_verification', true)->count(),
            'data' => $rows,
        ]);
    }
}
