<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use App\Models\CheckpointQrScan;
use App\Models\CollectionCheckpoint;
use App\Models\CollectionSchedule;
use App\Models\CollectionTrip;
use App\Models\DisposalRecord;
use App\Models\DssRecommendation;
use App\Models\HotspotConfig;
use App\Models\Report;
use App\Models\RoadClosure;
use App\Models\TripIncident;
use App\Models\TripReassignment;
use App\Models\TripVerificationRecord;
use App\Models\Truck;
use App\Services\DssNotificationService;
use App\Services\DssRecommendationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DssDashboardController extends Controller
{
    public function __construct(private DssRecommendationService $dssService)
    {
    }

    /**
     * CLENRO Super Admin DSS Dashboard.
     */
    public function clenroOverview(Request $request)
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $tripQuery = CollectionTrip::query();
        if ($dateFrom) {
            $tripQuery->whereDate('collection_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $tripQuery->whereDate('collection_date', '<=', $dateTo);
        }

        // A. Collection Overview
        $collectionOverview = [
            'total_scheduled' => (clone $tripQuery)->count(),
            'to_dispatch' => (clone $tripQuery)->where('status', 'to_dispatch')->count(),
            'in_transit' => (clone $tripQuery)->where('status', 'in_transit')->count(),
            'out_for_collection' => (clone $tripQuery)->where('status', 'out_for_collection')->count(),
            'in_progress' => (clone $tripQuery)->whereIn('status', ['out_for_collection', 'in_progress'])->count(),
            'completed' => (clone $tripQuery)->where('status', 'completed')->count(),
            'delayed' => (clone $tripQuery)->where('is_delayed', true)->count(),
            'with_incidents' => (clone $tripQuery)->whereHas('incidents')->count(),
        ];

        // B. Fleet Overview
        $activeTrucks = Truck::where('is_active', true);
        $fleetOverview = [
            'total_vehicles' => (clone $activeTrucks)->count(),
            'available' => (clone $activeTrucks)->where('status', 'available')->where('maintenance_status', '!=', 'in_maintenance')->count(),
            'assigned_on_route' => (clone $activeTrucks)->where('status', 'on_route')->count(),
            'in_maintenance' => (clone $activeTrucks)->where('maintenance_status', 'in_maintenance')->count(),
            'maintenance_needed' => (clone $activeTrucks)->where('maintenance_status', 'maintenance_needed')->count(),
            'no_maintenance_needed' => (clone $activeTrucks)->where('maintenance_status', 'no_maintenance_needed')->count(),
        ];

        // C. Capacity Monitoring (50%, 70%, 100% ONLY)
        $activeTripQuery = CollectionTrip::whereIn('status', ['in_transit', 'out_for_collection', 'in_progress', 'exception']);
        $capacityMonitoring = [
            'at_50' => (clone $activeTripQuery)->where('latest_capacity_pct', 50)->count(),
            'at_70' => (clone $activeTripQuery)->where('latest_capacity_pct', 70)->count(),
            'at_100' => (clone $activeTripQuery)->where('latest_capacity_pct', 100)->count(),
            'pending_reassignments' => TripReassignment::with([
                'originalTrip.barangay:id,name',
                'originalTruck:id,truck_number,plate_number',
                'backupTruck:id,truck_number,plate_number,size,capacity_tons',
            ])->where('status', 'pending_approval')->latest()->get(),
        ];

        // D. DSS Recommendations
        $recommendations = DssRecommendation::with(['truck:id,truck_number,plate_number', 'barangay:id,name'])
            ->where('status', 'pending')
            ->orderByRaw("FIELD(priority, 'critical', 'high', 'medium', 'low')")
            ->latest()
            ->limit(15)
            ->get();

        // E. Alerts and Exceptions
        $alerts = [
            'delayed_trips' => CollectionTrip::with(['truck:id,truck_number', 'barangay:id,name'])
                ->where('is_delayed', true)
                ->where('status', '!=', 'completed')
                ->latest()->limit(10)->get(),
            'open_incidents' => TripIncident::with(['trip:id,trip_code,barangay_id', 'trip.barangay:id,name', 'truck:id,truck_number', 'lastCheckpoint:id,name'])
                ->whereIn('status', ['open', 'reviewed'])
                ->latest('reported_at')->limit(10)->get(),
            'active_road_closures' => RoadClosure::with(['barangay:id,name', 'checkpoint:id,name'])
                ->where('status', 'active')
                ->latest()->limit(10)->get(),
            'full_trucks' => CollectionTrip::with(['truck:id,truck_number,plate_number', 'barangay:id,name'])
                ->where('is_full', true)
                ->where('status', '!=', 'completed')
                ->latest()->limit(10)->get(),
            'incomplete_disposals' => CollectionTrip::with(['truck:id,truck_number', 'barangay:id,name'])
                ->whereIn('status', ['in_progress', 'out_for_collection', 'exception'])
                ->whereDoesntHave('disposalRecords', fn($q) => $q->where('status', 'verified'))
                ->latest()->limit(10)->get(),
        ];

        // F. Analytics
        $disposalHistory = DisposalRecord::with(['trip.barangay:id,name', 'truck:id,truck_number'])
            ->where('status', 'verified')
            ->latest('weighed_at')
            ->limit(20)
            ->get();

        $totalDisposalKg = (float) DisposalRecord::where('status', 'verified')->sum('net_weight_kg');
        $hotspotSummary = $this->dssService->computeHotspotRankings();

        // G. Manpower & Capacity Rate + Volume Summary
        $driversQuery = \App\Models\User::whereHas('roles', fn ($q) => $q->where('name', 'driver'));
        $totalDrivers = (clone $driversQuery)->count();
        $availableDrivers = (clone $driversQuery)->where('availability_status', 'available')->count();
        $unavailableDrivers = (clone $driversQuery)->whereIn('availability_status', ['unavailable', 'on_leave'])->count();
        $manpowerRatePct = $totalDrivers > 0 ? round(($availableDrivers / $totalDrivers) * 100, 1) : 0;

        $totalFleetCapacityTons = (float) Truck::where('is_active', true)->sum('capacity_tons');
        $availableCapacityTons = (float) Truck::where('is_active', true)
            ->where('maintenance_status', '!=', 'in_maintenance')
            ->where('status', '!=', 'inactive')
            ->sum('capacity_tons');
        $capacityAvailabilityPct = $totalFleetCapacityTons > 0
            ? round(($availableCapacityTons / $totalFleetCapacityTons) * 100, 1)
            : 0;
        $totalCollectedTons = (float) \App\Models\CollectionLog::sum('amount_collected');

        return response()->json([
            'success' => true,
            'collection_overview' => $collectionOverview,
            'fleet_overview' => $fleetOverview,
            'capacity_monitoring' => $capacityMonitoring,
            'recommendations' => $recommendations,
            'alerts' => $alerts,
            'manpower_and_capacity' => [
                'total_drivers' => $totalDrivers,
                'available_drivers' => $availableDrivers,
                'unavailable_drivers' => $unavailableDrivers,
                'manpower_rate_pct' => $manpowerRatePct,
                'total_fleet_capacity_tons' => round($totalFleetCapacityTons, 2),
                'available_capacity_tons' => round($availableCapacityTons, 2),
                'capacity_availability_pct' => $capacityAvailabilityPct,
                'total_collected_tons' => round($totalCollectedTons, 2),
            ],
            'analytics' => [
                'total_disposal_kg' => round($totalDisposalKg, 2),
                'recent_disposals' => $disposalHistory,
                'top_hotspots' => array_slice($hotspotSummary['rankings'], 0, 5),
                'truck_utilization' => Truck::where('is_active', true)
                    ->withCount('trips')
                    ->orderByDesc('trips_count')
                    ->get(['id', 'truck_number', 'plate_number', 'size', 'capacity_tons', 'breakdown_count', 'maintenance_status', 'status']),
            ],
        ]);
    }

    /**
     * Barangay Admin Dashboard (Strictly isolated to user's assigned barangay_id).
     */
    public function barangayOverview(Request $request)
    {
        $user = $request->user();
        $barangayId = $user->isSuperAdmin()
            ? ($request->input('barangay_id') ?? $user->barangay_id)
            : $user->barangay_id;

        if (!$barangayId) {
            return response()->json([
                'success' => false,
                'message' => 'No barangay assigned to this account.',
            ], 422);
        }

        $barangay = Barangay::find($barangayId);
        $schedules = CollectionSchedule::where('barangay_id', $barangayId)->orderBy('date')->get();
        $checkpoints = CollectionCheckpoint::where('barangay_id', $barangayId)
            ->where('is_active', true)
            ->orderBy('sequence_order')
            ->get();

        $trips = CollectionTrip::with([
            'truck:id,truck_number,plate_number,size,status',
            'driver:id,name,phone',
            'checkpointScans.checkpoint:id,name,purok,sequence_order,expected_arrival_time',
            'incidents',
            'disposalRecords',
        ])->where('barangay_id', $barangayId)
            ->orderByDesc('collection_date')
            ->limit(25)
            ->get();

        $complaints = Report::where('barangay_id', $barangayId)->latest()->limit(20)->get();
        $incidents = TripIncident::with(['trip:id,trip_code', 'lastCheckpoint:id,name'])
            ->whereHas('trip', fn($q) => $q->where('barangay_id', $barangayId))
            ->latest('reported_at')
            ->limit(15)
            ->get();

        $closures = RoadClosure::where('barangay_id', $barangayId)->where('status', 'active')->get();
        $hotspot = $this->dssService->computeHotspotRankings((int)$barangayId);

        return response()->json([
            'success' => true,
            'barangay' => $barangay,
            'schedules' => $schedules,
            'checkpoints' => $checkpoints,
            'trips' => $trips,
            'complaints' => $complaints,
            'incidents' => $incidents,
            'road_closures' => $closures,
            'hotspot' => $hotspot['rankings'][0] ?? null,
        ]);
    }

    /**
     * Smart Truck Recommendation endpoint (Super Admin).
     */
    public function recommendTruck(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'barangay_id' => 'required|exists:barangays,id',
            'collection_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Valid barangay_id is required.', 'errors' => $validator->errors()], 422);
        }

        $result = $this->dssService->recommendTruckForBarangay(
            (int)$request->barangay_id,
            $request->input('collection_date')
        );

        return response()->json([
            'success' => true,
            'recommendation' => $result,
        ]);
    }

    /**
     * List & Generate Operational DSS Recommendations (Super Admin).
     */
    public function recommendations(Request $request)
    {
        if ($request->boolean('refresh', false)) {
            $this->dssService->generateOperationalRecommendations();
        }

        $query = DssRecommendation::with(['truck:id,truck_number,plate_number', 'barangay:id,name', 'reviewer:id,name']);
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        return response()->json([
            'success' => true,
            'recommendations' => $query->orderByRaw("FIELD(priority, 'critical', 'high', 'medium', 'low')")->latest()->get(),
        ]);
    }

    public function reviewRecommendation(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:approved,rejected,dismissed',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Invalid status.'], 422);
        }

        $rec = DssRecommendation::find($id);
        if (!$rec) {
            return response()->json(['success' => false, 'message' => 'Recommendation not found.'], 404);
        }

        $rec->update([
            'status' => $request->status,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        ActivityLog::record('dss_recommendation.reviewed', "Marked recommendation '{$rec->title}' as {$request->status}.", $rec);

        return response()->json([
            'success' => true,
            'message' => "Recommendation {$request->status}.",
            'recommendation' => $rec,
        ]);
    }

    /**
     * Three-Way Verification & Billing Audit Reports (Super Admin only).
     */
    public function threeWayVerifications(Request $request)
    {
        // Ensure all recent trips have an evaluated verification record
        $tripsWithoutRecord = CollectionTrip::doesntHave('verificationRecord')->get();
        foreach ($tripsWithoutRecord as $trip) {
            $this->dssService->evaluateThreeWayVerification($trip);
        }

        $query = TripVerificationRecord::with([
            'trip.truck:id,truck_number,plate_number',
            'trip.driver:id,name',
            'trip.barangay:id,name',
            'trip.disposalRecords',
            'reviewer:id,name',
        ]);

        if ($request->filled('verification_status')) {
            $query->where('verification_status', $request->verification_status);
        }

        return response()->json([
            'success' => true,
            'verifications' => $query->latest()->get(),
        ]);
    }

    public function reviewVerification(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'verification_status' => 'required|in:verified,needs_review,incomplete',
            'clenro_remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $record = TripVerificationRecord::find($id);
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Verification record not found.'], 404);
        }

        $record->update([
            'verification_status' => $request->verification_status,
            'clenro_remarks' => $request->clenro_remarks,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        ActivityLog::record('verification.reviewed', "CLENRO reviewed trip verification #{$record->id} -> {$request->verification_status}.", $record);

        return response()->json([
            'success' => true,
            'message' => 'Verification record updated.',
            'verification' => $record,
        ]);
    }

    /**
     * Barangay & Establishment Hotspot Scoring.
     */
    public function hotspots(Request $request)
    {
        $user = $request->user();
        $onlyBarangayId = ($user && $user->isBarangayAdmin()) ? $user->barangay_id : null;
        $data = $this->dssService->computeHotspotRankings($onlyBarangayId);

        return response()->json([
            'success' => true,
            'config' => $data['config'],
            'rankings' => $data['rankings'],
        ]);
    }

    public function updateHotspotConfig(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'weight_complaints' => 'required|numeric|min:0|max:20',
            'weight_missed_collections' => 'required|numeric|min:0|max:20',
            'weight_delayed_collections' => 'required|numeric|min:0|max:20',
            'weight_pileup_reports' => 'required|numeric|min:0|max:20',
            'weight_incidents' => 'required|numeric|min:0|max:20',
            'threshold_moderate' => 'required|numeric|min:1',
            'threshold_high' => 'required|numeric|gt:threshold_moderate',
            'threshold_critical' => 'required|numeric|gt:threshold_high',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Invalid hotspot configuration.', 'errors' => $validator->errors()], 422);
        }

        $config = HotspotConfig::current();
        $config->update(array_merge(
            $request->only([
                'weight_complaints',
                'weight_missed_collections',
                'weight_delayed_collections',
                'weight_pileup_reports',
                'weight_incidents',
                'threshold_moderate',
                'threshold_high',
                'threshold_critical',
            ]),
            ['updated_by' => $request->user()->id]
        ));

        ActivityLog::record('hotspot_config.updated', 'Updated DSS hotspot scoring formula weights.', $config);

        return response()->json([
            'success' => true,
            'message' => 'Hotspot scoring configuration updated.',
            'config' => $config,
        ]);
    }

    /**
     * Delay & Missed Collection Detection using QR scan timestamps.
     */
    public function detectDelays(Request $request)
    {
        $now = now();
        $activeTrips = CollectionTrip::with(['barangay', 'truck', 'checkpointScans'])
            ->whereIn('status', ['to_dispatch', 'in_transit', 'out_for_collection', 'in_progress'])
            ->whereDate('collection_date', '<=', $now->toDateString())
            ->get();

        $delayedList = [];
        foreach ($activeTrips as $trip) {
            $checkpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
                ->where('is_active', true)
                ->orderBy('sequence_order')
                ->get();

            $scannedIds = $trip->checkpointScans->pluck('checkpoint_id')->toArray();
            $overdueCheckpoints = [];

            foreach ($checkpoints as $cp) {
                if (!in_array($cp->id, $scannedIds, true) && $cp->expected_arrival_time) {
                    $expected = Carbon::parse($trip->collection_date->format('Y-m-d') . ' ' . $cp->expected_arrival_time);
                    if ($expected->copy()->addMinutes(15)->lt($now)) {
                        $overdueCheckpoints[] = [
                            'checkpoint_id' => $cp->id,
                            'name' => $cp->name,
                            'expected_arrival_time' => $cp->expected_arrival_time,
                            'minutes_overdue' => (int)$expected->diffInMinutes($now),
                        ];
                    }
                }
            }

            if (!empty($overdueCheckpoints)) {
                if (!$trip->is_delayed) {
                    $trip->update(['is_delayed' => true]);
                    DssNotificationService::notifyClenro(
                        "Delay Detected: {$trip->trip_code}",
                        "Trip {$trip->trip_code} in {$trip->barangay->name} has " . count($overdueCheckpoints) . " overdue checkpoint(s).",
                        'advisory',
                        ['trip_id' => $trip->id]
                    );
                    DssNotificationService::notifyBarangayAdmins(
                        $trip->barangay_id,
                        "Collection Delay Alert",
                        "Expected collection checkpoints in {$trip->barangay->name} are overdue.",
                        'advisory',
                        ['trip_id' => $trip->id]
                    );
                }

                $delayedList[] = [
                    'trip_id' => $trip->id,
                    'trip_code' => $trip->trip_code,
                    'barangay' => $trip->barangay?->name,
                    'truck' => $trip->truck?->truck_number,
                    'status' => $trip->status,
                    'overdue_checkpoints' => $overdueCheckpoints,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'delayed_count' => count($delayedList),
            'delayed_trips' => $delayedList,
        ]);
    }

    /**
     * Resident Collection Timeline (for Resident Web/Mobile).
     */
    public function residentTimeline(Request $request)
    {
        $user = $request->user();
        $barangayId = $request->input('barangay_id') ?? $user?->barangay_id;

        if (!$barangayId) {
            return response()->json(['success' => true, 'trips' => [], 'schedules' => []]);
        }

        $trips = CollectionTrip::with([
            'truck:id,truck_number,plate_number,size',
            'checkpointScans.checkpoint:id,name,purok,sequence_order,expected_arrival_time',
            'incidents:id,trip_id,category,description,reported_at',
        ])->where('barangay_id', $barangayId)
            ->orderByDesc('collection_date')
            ->limit(10)
            ->get();

        $schedules = CollectionSchedule::where('barangay_id', $barangayId)
            ->where('active', true)
            ->orderBy('date')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'barangay_id' => (int)$barangayId,
            'trips' => $trips,
            'schedules' => $schedules,
        ]);
    }

    // ─── MASTER OVERVIEW (All-in-one CLENRO dashboard) ─────────────────────
    public function masterOverview(\Illuminate\Http\Request $request)
    {
        $today = now()->toDateString();

        $summary = [
            'total_trucks' => \Illuminate\Support\Facades\DB::table('trucks')->where('is_active', true)->count(),
            'available_trucks' => \Illuminate\Support\Facades\DB::table('trucks')->where('status', 'available')->where('maintenance_status', '!=', 'in_maintenance')->where('is_active', true)->count(),
            'active_trips' => \Illuminate\Support\Facades\DB::table('collection_trips')->whereIn('status', ['to_dispatch', 'in_transit', 'out_for_collection', 'in_progress'])->count(),
            'completed_today' => \Illuminate\Support\Facades\DB::table('collection_trips')->where('status', 'completed')->whereDate('completed_at', $today)->count(),
            'delayed_trips' => \Illuminate\Support\Facades\DB::table('collection_trips')->where('is_delayed', true)->whereNotIn('status', ['completed', 'cancelled'])->count(),
            'emergency_reports' => \Illuminate\Support\Facades\DB::table('collection_trips')->where('status', 'exception')->count(),
            'full_capacity_alerts' => \Illuminate\Support\Facades\DB::table('collection_trips')->where('is_full', true)->whereNotIn('status', ['completed', 'cancelled'])->count(),
            'pending_reassignments' => \Illuminate\Support\Facades\DB::table('trip_reassignments')->where('status', 'pending_approval')->count(),
            'total_waste_today_tons' => round(((float) (\Illuminate\Support\Facades\DB::table('disposal_records')->where('status', 'verified')->whereDate('weighed_at', $today)->sum('net_weight_kg') ?? 0)) / 1000, 3),
            'total_waste_month_tons' => round(((float) (\Illuminate\Support\Facades\DB::table('disposal_records')->where('status', 'verified')->whereYear('weighed_at', now()->year)->whereMonth('weighed_at', now()->month)->sum('net_weight_kg') ?? 0)) / 1000, 3),
        ];

        // Live active trips
        $liveTrips = \Illuminate\Support\Facades\DB::table('collection_trips as ct')
            ->leftJoin('trucks as t', 'ct.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->leftJoin('checkpoint_qr_scans as last_scan', function($join) {
                $join->on('last_scan.trip_id', '=', 'ct.id')
                     ->where('last_scan.id', '=', \Illuminate\Support\Facades\DB::raw(
                         '(SELECT MAX(id) FROM checkpoint_qr_scans WHERE trip_id = ct.id)'
                     ));
            })
            ->leftJoin('collection_checkpoints as cp', 'last_scan.checkpoint_id', '=', 'cp.id')
            ->whereIn('ct.status', ['to_dispatch', 'in_transit', 'out_for_collection', 'in_progress', 'exception'])
            ->select([
                'ct.id', 'ct.trip_code', 'ct.trip_qr_code', 'ct.status',
                'ct.collection_date', 'ct.disposal_destination', 'ct.final_destination_type', 'ct.latest_capacity_pct',
                'ct.is_full', 'ct.is_delayed', 'ct.started_at', 'ct.crew_count',
                't.truck_number', 't.plate_number', 't.capacity_tons',
                'd.name as driver_name',
                'b.name as barangay_name',
                'cp.name as last_checkpoint',
                'last_scan.scanned_at as last_scan_time',
            ])
            ->orderBy('ct.collection_date', 'desc')
            ->orderBy('ct.id', 'desc')
            ->get();

        // Recent alerts
        $alerts = collect();
        foreach (\Illuminate\Support\Facades\DB::table('collection_trips')->where('is_full', true)->whereNotIn('status', ['completed', 'cancelled'])->select('id','trip_code','latest_capacity_pct')->get() as $trip) {
            $alerts->push(['level' => 'critical', 'type' => 'full_capacity', 'message' => "Trip {$trip->trip_code} is at {$trip->latest_capacity_pct}% capacity.", 'trip_id' => $trip->id]);
        }
        foreach (\Illuminate\Support\Facades\DB::table('collection_trips')->where('status', 'exception')->select('id','trip_code')->get() as $trip) {
            $alerts->push(['level' => 'critical', 'type' => 'emergency', 'message' => "Exception/incident reported on trip {$trip->trip_code}.", 'trip_id' => $trip->id]);
        }
        foreach (\Illuminate\Support\Facades\DB::table('collection_trips')->where('is_delayed', true)->whereNotIn('status', ['completed', 'cancelled', 'exception'])->select('id','trip_code')->get() as $trip) {
            $alerts->push(['level' => 'warning', 'type' => 'delay', 'message' => "Trip {$trip->trip_code} is delayed.", 'trip_id' => $trip->id]);
        }

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'live_trips' => $liveTrips,
            'alerts' => $alerts->values(),
        ]);
    }

    // ─── LIVE TRIPS (lighter endpoint for polling) ────────────────────────
    public function liveTrips(\Illuminate\Http\Request $request)
    {
        $trips = \Illuminate\Support\Facades\DB::table('collection_trips as ct')
            ->leftJoin('trucks as t', 'ct.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->whereIn('ct.status', ['to_dispatch', 'in_transit', 'out_for_collection', 'in_progress', 'exception'])
            ->where('ct.collection_date', '>=', now()->subDays(1)->toDateString())
            ->select([
                'ct.id', 'ct.trip_code', 'ct.trip_qr_code', 'ct.status', 'ct.collection_date',
                'ct.latest_capacity_pct', 'ct.is_full', 'ct.is_delayed', 'ct.disposal_destination',
                'ct.started_at', 'ct.crew_names', 'ct.crew_count',
                't.truck_number', 't.plate_number', 't.capacity_tons',
                'd.name as driver_name', 'd.phone as driver_phone',
                'b.name as barangay_name',
            ])
            ->orderBy('ct.collection_date', 'desc')
            ->get();

        return response()->json(['success' => true, 'trips' => $trips, 'count' => $trips->count()]);
    }

    // ─── TRIP TIMELINE (Ordered drill-down events for a trip) ─────────────
    public function tripTimeline(\Illuminate\Http\Request $request, $id)
    {
        $trip = CollectionTrip::with([
            'truck:id,truck_number,plate_number,qr_code',
            'driver:id,name',
            'barangay:id,name',
            'checkpointScans.checkpoint:id,name,purok,sequence_order,qr_code',
            'capacityLogs',
            'incidents.reporter:id,name',
            'reassignments.backupTruck:id,truck_number,plate_number',
            'disposalRecords.staff:id,name',
        ])->find($id);

        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $events = [];

        if ($trip->dispatched_at || $trip->created_at) {
            $events[] = [
                'timestamp' => ($trip->dispatched_at ?? $trip->created_at)->toIso8601String(),
                'stage' => 'dispatch',
                'title' => "Trip {$trip->trip_code} Dispatched",
                'detail' => "Truck {$trip->truck?->truck_number} · Driver {$trip->driver?->name} · {$trip->barangay?->name}",
            ];
        }

        if ($trip->started_at) {
            $events[] = [
                'timestamp' => $trip->started_at->toIso8601String(),
                'stage' => 'truck_qr',
                'title' => 'Truck QR Verified at Depot',
                'detail' => "Truck {$trip->truck?->truck_number} departed depot.",
            ];
        }

        foreach ($trip->checkpointScans as $scan) {
            $events[] = [
                'timestamp' => $scan->scanned_at ? Carbon::parse($scan->scanned_at)->toIso8601String() : now()->toIso8601String(),
                'stage' => 'checkpoint',
                'title' => 'Checkpoint QR Scanned: ' . ($scan->checkpoint?->name ?? '#' . $scan->checkpoint_id),
                'detail' => "Status: {$scan->status} (delay {$scan->delay_minutes} min)",
            ];
        }

        foreach ($trip->capacityLogs as $cap) {
            $events[] = [
                'timestamp' => $cap->recorded_at ? Carbon::parse($cap->recorded_at)->toIso8601String() : now()->toIso8601String(),
                'stage' => 'capacity',
                'title' => "Capacity Reported: {$cap->capacity_percentage}%",
                'detail' => $cap->notes ?: "Remaining checkpoints: {$cap->remaining_checkpoints_count}",
            ];
        }

        foreach ($trip->incidents as $inc) {
            $events[] = [
                'timestamp' => $inc->reported_at ? Carbon::parse($inc->reported_at)->toIso8601String() : now()->toIso8601String(),
                'stage' => 'incident',
                'title' => 'Incident: ' . ucwords(str_replace('_', ' ', $inc->category)),
                'detail' => $inc->description,
            ];
        }

        $rejections = \Illuminate\Support\Facades\DB::table('collection_rejection_audits')
            ->where('trip_id', $trip->id)
            ->get();
        foreach ($rejections as $rej) {
            $events[] = [
                'timestamp' => Carbon::parse($rej->created_at)->toIso8601String(),
                'stage' => 'rejection',
                'title' => 'Waste Rejected: ' . ($rej->rejection_label ?? $rej->rejection_reason),
                'detail' => $rej->description ?: 'Non-compliant waste rejected at collection point.',
            ];
        }

        foreach ($trip->reassignments as $reas) {
            $events[] = [
                'timestamp' => Carbon::parse($reas->created_at)->toIso8601String(),
                'stage' => 'reassignment',
                'title' => "Backup Truck Reassignment ({$reas->status})",
                'detail' => "Backup: {$reas->backupTruck?->truck_number} — {$reas->reason}",
            ];
        }

        foreach ($trip->disposalRecords as $disp) {
            $events[] = [
                'timestamp' => $disp->weighed_at ? Carbon::parse($disp->weighed_at)->toIso8601String() : Carbon::parse($disp->created_at)->toIso8601String(),
                'stage' => 'disposal',
                'title' => "Disposal Verified ({$disp->status})",
                'detail' => "{$disp->destination_name} — Net Weight: {$disp->net_weight_kg} kg",
            ];
        }

        usort($events, fn($a, $b) => strcmp($a['timestamp'], $b['timestamp']));

        return response()->json([
            'success' => true,
            'trip' => $trip,
            'timeline' => $events,
        ]);
    }

    // ─── BARANGAY PERFORMANCE / HOTSPOT ──────────────────────────────────
    public function barangayPerformance(\Illuminate\Http\Request $request)
    {
        $dateFrom = $request->input('date_from', now()->subDays(90)->toDateString());
        $dateTo   = $request->input('date_to', now()->toDateString());

        $performance = \Illuminate\Support\Facades\DB::table('barangays as b')
            ->leftJoin('collection_trips as ct', function($join) use ($dateFrom, $dateTo) {
                $join->on('ct.barangay_id', '=', 'b.id')
                     ->whereBetween('ct.collection_date', [$dateFrom, $dateTo]);
            })
            ->leftJoin('collection_rejection_audits as ra', 'ra.barangay_id', '=', 'b.id')
            ->leftJoin('trip_incidents as ti', 'ti.trip_id', '=', 'ct.id')
            ->where('b.is_active', true)
            ->groupBy('b.id', 'b.name', 'b.route_number', 'b.code')
            ->select([
                'b.id as barangay_id',
                'b.name as barangay_name',
                'b.route_number',
                'b.code as barangay_code',
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ct.id) as total_trips'),
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT CASE WHEN ct.status = "completed" THEN ct.id END) as completed_trips'),
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ra.id) as rejection_count'),
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ti.id) as incident_count'),
                \Illuminate\Support\Facades\DB::raw('AVG(ct.latest_capacity_pct) as avg_capacity_pct'),
            ])
            ->orderBy('rejection_count', 'desc')
            ->get()
            ->map(function($row) {
                // Calculate performance score (lower = worse)
                $completionRate = $row->total_trips > 0 ? ($row->completed_trips / $row->total_trips) * 100 : 0;
                $row->completion_rate = round($completionRate, 1);
                $row->performance_score = max(0, round($completionRate - ($row->rejection_count * 2) - ($row->incident_count * 3), 1));
                $row->risk_level = $row->rejection_count >= 5 ? 'high' : ($row->rejection_count >= 2 ? 'moderate' : 'low');
                return $row;
            });

        return response()->json([
            'success' => true,
            'performance' => $performance,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ]);
    }

    // ─── TRUCK UTILIZATION ────────────────────────────────────────────────
    public function truckUtilization(\Illuminate\Http\Request $request)
    {
        $dateFrom = $request->input('date_from', now()->subDays(30)->toDateString());
        $dateTo   = $request->input('date_to', now()->toDateString());

        $utilization = \Illuminate\Support\Facades\DB::table('trucks as t')
            ->leftJoin('collection_trips as ct', function($join) use ($dateFrom, $dateTo) {
                $join->on('ct.truck_id', '=', 't.id')
                     ->whereBetween('ct.collection_date', [$dateFrom, $dateTo]);
            })
            ->leftJoin('disposal_records as dr', 'dr.truck_id', '=', 't.id')
            ->leftJoin('vehicle_maintenance_records as vm', 'vm.truck_id', '=', 't.id')
            ->where('t.is_active', true)
            ->groupBy('t.id', 't.truck_number', 't.plate_number', 't.truck_type', 't.capacity_tons', 't.status', 't.maintenance_status', 't.breakdown_count')
            ->select([
                't.id',
                't.truck_number',
                't.plate_number',
                't.truck_type',
                't.capacity_tons',
                't.status',
                't.maintenance_status',
                't.breakdown_count',
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ct.id) as total_trips'),
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT CASE WHEN ct.status = "completed" THEN ct.id END) as completed_trips'),
                \Illuminate\Support\Facades\DB::raw('COALESCE(SUM(dr.net_weight_kg), 0) / 1000 as total_waste_tons'),
                \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT vm.id) as maintenance_records'),
            ])
            ->orderBy('total_trips', 'desc')
            ->get()
            ->map(function($row) {
                $row->utilization_rate = $row->total_trips > 0 ? round(($row->completed_trips / $row->total_trips) * 100, 1) : 0;
                $row->total_waste_tons = round($row->total_waste_tons ?? 0, 3);
                $row->needs_attention = $row->breakdown_count >= 3 || $row->maintenance_status === 'maintenance_needed';
                return $row;
            });

        return response()->json([
            'success' => true,
            'utilization' => $utilization,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ]);
    }
}