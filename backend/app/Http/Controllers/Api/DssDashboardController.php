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

        return response()->json([
            'success' => true,
            'collection_overview' => $collectionOverview,
            'fleet_overview' => $fleetOverview,
            'capacity_monitoring' => $capacityMonitoring,
            'recommendations' => $recommendations,
            'alerts' => $alerts,
            'analytics' => [
                'total_disposal_kg' => round($totalDisposalKg, 2),
                'recent_disposals' => $disposalHistory,
                'top_hotspots' => array_slice($hotspotSummary['rankings'], 0, 5),
                'truck_utilization' => Truck::where('is_active', true)
                    ->withCount('trips')
                    ->orderByDesc('trips_count')
                    ->get(['id', 'truck_number', 'plate_number', 'size', 'breakdown_count', 'maintenance_status', 'status']),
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
}
