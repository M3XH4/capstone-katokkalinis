<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CheckpointQrScan;
use App\Models\CollectionCheckpoint;
use App\Models\CollectionTrip;
use App\Models\DisposalRecord;
use App\Models\DssRecommendation;
use App\Models\RoadClosure;
use App\Models\TripCapacityLog;
use App\Models\TripIncident;
use App\Models\TripReassignment;
use App\Models\Truck;
use App\Models\User;
use App\Services\DssNotificationService;
use App\Services\DssRecommendationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class DssTripController extends Controller
{
    public function __construct(private DssRecommendationService $dssService)
    {
    }

    /**
     * List trips with strict role-based data isolation.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = CollectionTrip::with([
            'truck:id,truck_number,plate_number,size,capacity_tons,qr_code,status,maintenance_status',
            'driver:id,name,email,phone',
            'barangay:id,name',
            'checkpointScans.checkpoint:id,name,purok,sequence_order,expected_arrival_time',
            'capacityLogs',
            'incidents',
            'reassignments.backupTruck:id,truck_number,plate_number,size',
            'disposalRecords',
            'verificationRecord',
        ]);

        // Strict backend data isolation
        if ($user->isSuperAdmin()) {
            if ($request->filled('barangay_id')) {
                $query->where('barangay_id', $request->barangay_id);
            }
        } elseif ($user->isBarangayAdmin()) {
            if (!$user->barangay_id) {
                return response()->json(['success' => true, 'count' => 0, 'trips' => []]);
            }
            $query->where('barangay_id', $user->barangay_id);
        } elseif ($user->isDriver()) {
            $query->where('driver_id', $user->id);
        } elseif ($user->isMrfStaff()) {
            // MRF staff see incoming active trips or trips they verified
            $query->whereIn('status', ['in_transit', 'out_for_collection', 'in_progress', 'completed', 'exception']);
        } elseif ($user->isResident()) {
            if ($user->barangay_id) {
                $query->where('barangay_id', $user->barangay_id);
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date')) {
            $query->whereDate('collection_date', $request->date);
        }

        $trips = $query->orderByDesc('collection_date')->orderByDesc('id')->get();

        // Attach checkpoint progress summary for each trip
        $trips->transform(function (CollectionTrip $trip) {
            $totalCheckpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
                ->where('is_active', true)
                ->count();
            $scannedCount = $trip->checkpointScans->count();
            $trip->total_checkpoints = $totalCheckpoints;
            $trip->scanned_checkpoints = $scannedCount;
            $trip->progress_percentage = $totalCheckpoints > 0
                ? (int) round(($scannedCount / $totalCheckpoints) * 100)
                : 0;
            return $trip;
        });

        return response()->json([
            'success' => true,
            'count' => $trips->count(),
            'trips' => $trips,
        ]);
    }

    /**
     * Get single trip details with remaining checkpoints.
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();
        $trip = CollectionTrip::with([
            'truck:id,truck_number,plate_number,size,capacity_tons,qr_code,status,maintenance_status',
            'driver:id,name,email,phone',
            'barangay:id,name',
            'checkpointScans.checkpoint',
            'capacityLogs',
            'incidents.lastCheckpoint',
            'incidents.reporter:id,name',
            'reassignments.backupTruck:id,truck_number,plate_number,size',
            'reassignments.backupDriver:id,name',
            'disposalRecords.staff:id,name',
            'verificationRecord',
        ])->find($id);

        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        // Enforce role/barangay isolation
        if ($user->isBarangayAdmin() && (int)$trip->barangay_id !== (int)$user->barangay_id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }
        if ($user->isDriver() && (int)$trip->driver_id !== (int)$user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden. You can only access your assigned trips.'], 403);
        }

        $allCheckpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
            ->where('is_active', true)
            ->orderBy('sequence_order')
            ->get();

        $scannedIds = $trip->checkpointScans->pluck('checkpoint_id')->toArray();
        $remaining = $allCheckpoints->filter(fn($cp) => !in_array($cp->id, $scannedIds, true))->values();

        return response()->json([
            'success' => true,
            'trip' => $trip,
            'all_checkpoints' => $allCheckpoints,
            'remaining_checkpoints' => $remaining,
        ]);
    }

    /**
     * STAGE 1 (Admin Dispatch): Create and dispatch a collection trip (Super Admin only).
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'truck_id' => 'required|exists:trucks,id',
            'driver_id' => 'required|exists:users,id',
            'barangay_id' => 'required|exists:barangays,id',
            'schedule_id' => 'nullable|exists:collection_schedules,id',
            'route_id' => 'nullable|exists:collection_routes,id',
            'collection_date' => 'required|date',
            'expected_start_time' => 'nullable|date_format:H:i',
            'expected_end_time' => 'nullable|date_format:H:i',
            'disposal_destination' => 'nullable|string|max:150',
            'final_destination_type' => 'nullable|in:sanitary_landfill,mrf,transfer_station,other',
            'crew_names' => 'nullable|string',
            'crew_count' => 'nullable|integer|min:0|max:50',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $truck = Truck::find($request->truck_id);
        if (!$truck || !$truck->is_active || $truck->maintenance_status === 'in_maintenance' || $truck->status === 'inactive') {
            return response()->json([
                'success' => false,
                'message' => 'Selected truck is unavailable or marked In Maintenance and cannot be assigned.',
            ], 422);
        }

        // Enforce 1 Truck + 1 Driver = 1 Complete Process & check driver availability
        $driver = User::find($request->driver_id);
        if (!$driver || in_array($driver->availability_status, ['unavailable', 'on_leave'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Selected driver is currently marked unavailable or on leave. Please choose an available driver or reschedule.',
            ], 422);
        }

        $activeStatuses = [
            CollectionTrip::STATUS_TO_DISPATCH,
            CollectionTrip::STATUS_IN_TRANSIT,
            CollectionTrip::STATUS_OUT_FOR_COLLECTION,
            CollectionTrip::STATUS_IN_PROGRESS,
        ];

        $allowSameVehicleDiffPlace = $request->boolean('allow_same_vehicle_different_place', false);
        if (!$allowSameVehicleDiffPlace) {
            $driverBusy = CollectionTrip::where('driver_id', $driver->id)
                ->whereDate('collection_date', $request->collection_date)
                ->whereIn('status', $activeStatuses)
                ->first();
            if ($driverBusy) {
                return response()->json([
                    'success' => false,
                    'message' => "Driver {$driver->name} already has an active trip ({$driverBusy->trip_code}) on {$request->collection_date}. Enable 'Same Vehicle, Different Place' to queue a sequential stop.",
                ], 422);
            }

            $truckBusy = CollectionTrip::where('truck_id', $truck->id)
                ->whereDate('collection_date', $request->collection_date)
                ->whereIn('status', $activeStatuses)
                ->first();
            if ($truckBusy) {
                return response()->json([
                    'success' => false,
                    'message' => "Truck {$truck->truck_number} already has an active trip ({$truckBusy->trip_code}) on {$request->collection_date}. Enable 'Same Vehicle, Different Place' to queue a sequential stop.",
                ], 422);
            }
        }

        // Check proactive road closures before dispatch
        $activeClosures = RoadClosure::where('barangay_id', $request->barangay_id)
            ->where('status', 'active')
            ->get();

        $trip = DB::transaction(function () use ($request, $truck) {
            $tripCode = CollectionTrip::generateTripCode();
            $crewNamesStr = trim((string) ($request->crew_names ?? ''));
            $inferredCrewCount = $crewNamesStr !== '' ? count(array_filter(array_map('trim', explode(',', $crewNamesStr)))) : 0;
            $trip = CollectionTrip::create([
                'trip_code' => $tripCode,
                'schedule_id' => $request->schedule_id,
                'route_id' => $request->route_id,
                'truck_id' => $truck->id,
                'driver_id' => $request->driver_id,
                'crew_names' => $request->crew_names,
                'crew_count' => $request->filled('crew_count') ? (int) $request->crew_count : $inferredCrewCount,
                'barangay_id' => $request->barangay_id,
                'collection_date' => $request->collection_date,
                'expected_start_time' => $request->expected_start_time ? $request->expected_start_time . ':00' : null,
                'expected_end_time' => $request->expected_end_time ? $request->expected_end_time . ':00' : null,
                'disposal_destination' => $request->input('disposal_destination', 'Sanitary Landfill'),
                'final_destination_type' => $request->input('final_destination_type', 'sanitary_landfill'),
                'status' => CollectionTrip::STATUS_TO_DISPATCH,
                'trip_qr_code' => CollectionTrip::generateTripQrCode($tripCode),
                'dispatched_at' => now(),
                'assigned_by' => $request->user()?->id,
                'notes' => $request->notes,
            ]);

            ActivityLog::record(
                'trip.dispatched',
                "Dispatched trip {$trip->trip_code} with truck {$truck->truck_number}.",
                $trip
            );

            return $trip;
        });

        DssNotificationService::notifyUser(
            $trip->driver_id,
            "New Trip Assigned: {$trip->trip_code}",
            "You are assigned to {$trip->barangay->name} on {$trip->collection_date} with truck {$truck->truck_number}. Scan truck QR at depot to begin.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Collection Trip Scheduled: {$trip->trip_code}",
            "Truck {$truck->truck_number} ({$truck->plate_number}) scheduled for {$trip->collection_date}.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Collection trip dispatched successfully.',
            'trip' => $trip->load(['truck', 'driver:id,name,email', 'barangay:id,name']),
            'road_closure_warnings' => $activeClosures,
        ], 201);
    }

    /**
     * STAGE 1 (Driver Scan): Scan assigned truck QR code at depot (TO DISPATCH -> IN TRANSIT).
     */
    public function scanTruckQr(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'qr_code' => 'required|string|max:150',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Truck QR code is required.'], 422);
        }

        $user = $request->user();
        $trip = CollectionTrip::with(['truck', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        if ($user->isDriver() && (int)$trip->driver_id !== (int)$user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized. This trip is not assigned to you.'], 403);
        }

        if ($trip->status !== CollectionTrip::STATUS_TO_DISPATCH) {
            return response()->json([
                'success' => false,
                'message' => "Trip {$trip->trip_code} is already in '{$trip->status}' status.",
            ], 422);
        }

        $scannedQr = trim($request->qr_code);
        if (!$trip->truck || strcasecmp($trip->truck->qr_code ?? '', $scannedQr) !== 0) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid truck QR code! The scanned QR code does not match the truck assigned to this trip.',
            ], 422);
        }

        DB::transaction(function () use ($trip) {
            $trip->update([
                'status' => CollectionTrip::STATUS_IN_TRANSIT,
                'started_at' => now(),
            ]);

            $trip->truck->update(['status' => 'on_route']);

            ActivityLog::record(
                'trip.truck_qr_scanned',
                "Driver scanned truck QR {$trip->truck->qr_code}; trip {$trip->trip_code} is now IN TRANSIT.",
                $trip
            );
        });

        DssNotificationService::notifyClenro(
            "Trip Started: {$trip->trip_code}",
            "Truck {$trip->truck->truck_number} scanned at depot and is now IN TRANSIT to {$trip->barangay->name}.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Truck En Route: {$trip->truck->truck_number}",
            "Collection truck {$trip->truck->truck_number} has departed the depot for {$trip->barangay->name}.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Truck QR verified! Trip is now IN TRANSIT.',
            'trip' => $trip->fresh(['truck', 'barangay', 'driver:id,name']),
        ]);
    }

    /**
     * STAGE 2: Scan fixed checkpoint QR code (OUT FOR COLLECTION).
     */
    public function scanCheckpointQr(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'qr_code' => 'required|string|max:150',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Checkpoint QR code is required.'], 422);
        }

        $user = $request->user();
        $trip = CollectionTrip::with(['truck', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        if ($user->isDriver() && (int)$trip->driver_id !== (int)$user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if (!in_array($trip->status, [
            CollectionTrip::STATUS_IN_TRANSIT,
            CollectionTrip::STATUS_OUT_FOR_COLLECTION,
            CollectionTrip::STATUS_IN_PROGRESS,
        ], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Trip must be started (IN TRANSIT) before scanning collection checkpoints.',
            ], 422);
        }

        $checkpoint = CollectionCheckpoint::where('qr_code', trim($request->qr_code))
            ->where('is_active', true)
            ->first();

        if (!$checkpoint || (int)$checkpoint->barangay_id !== (int)$trip->barangay_id) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid checkpoint QR code! This checkpoint does not belong to the assigned barangay route.',
            ], 422);
        }

        $alreadyScanned = CheckpointQrScan::where('trip_id', $trip->id)
            ->where('checkpoint_id', $checkpoint->id)
            ->exists();

        if ($alreadyScanned) {
            return response()->json([
                'success' => false,
                'message' => "Duplicate scan rejected: Checkpoint '{$checkpoint->name}' was already verified for this trip.",
            ], 409);
        }

        $now = now();
        $delayMinutes = 0;
        $scanStatus = 'on_time';

        if ($checkpoint->expected_arrival_time) {
            $expected = Carbon::parse($trip->collection_date->format('Y-m-d') . ' ' . $checkpoint->expected_arrival_time);
            $diff = $expected->diffInMinutes($now, false);
            if ($diff > 15) {
                $delayMinutes = (int)$diff;
                $scanStatus = 'delayed';
            }
        }

        $scan = DB::transaction(function () use ($trip, $checkpoint, $user, $now, $delayMinutes, $scanStatus, $request) {
            $scan = CheckpointQrScan::create([
                'trip_id' => $trip->id,
                'checkpoint_id' => $checkpoint->id,
                'truck_id' => $trip->truck_id,
                'scanned_by' => $user->id,
                'scanned_at' => $now,
                'expected_time' => $checkpoint->expected_arrival_time,
                'delay_minutes' => $delayMinutes,
                'status' => $scanStatus,
                'notes' => $request->notes,
            ]);

            $updates = [
                'status' => $trip->status === CollectionTrip::STATUS_IN_TRANSIT
                    ? CollectionTrip::STATUS_OUT_FOR_COLLECTION
                    : $trip->status,
            ];
            if ($scanStatus === 'delayed') {
                $updates['is_delayed'] = true;
            }
            $trip->update($updates);

            ActivityLog::record(
                'trip.checkpoint_scanned',
                "Checkpoint '{$checkpoint->name}' verified for trip {$trip->trip_code} ({$scanStatus}).",
                $trip
            );

            return $scan;
        });

        if ($scanStatus === 'delayed') {
            DssNotificationService::notifyClenro(
                "Checkpoint Delay: {$trip->trip_code}",
                "Checkpoint '{$checkpoint->name}' in {$trip->barangay->name} was scanned {$delayMinutes} mins late.",
                'advisory',
                ['trip_id' => $trip->id, 'checkpoint_id' => $checkpoint->id]
            );
            DssNotificationService::notifyBarangayAdmins(
                $trip->barangay_id,
                "Collection Delay Notice",
                "Truck {$trip->truck->truck_number} arrived {$delayMinutes} mins behind schedule at {$checkpoint->name}.",
                'advisory',
                ['trip_id' => $trip->id]
            );
        } else {
            DssNotificationService::notifyBarangayResidents(
                $trip->barangay_id,
                "Collection Progress Update",
                "Garbage collection completed at {$checkpoint->name} ({$trip->barangay->name}).",
                'schedule',
                ['trip_id' => $trip->id]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Checkpoint '{$checkpoint->name}' verified!",
            'scan' => $scan->load('checkpoint'),
            'trip' => $trip->fresh(['checkpointScans.checkpoint']),
        ]);
    }

    /**
     * STAGE 3: Record truck load capacity (50%, 70%, 100% ONLY — strictly rejects 25%).
     */
    public function recordCapacity(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'capacity_percentage' => 'required|integer|in:50,70,100',
            'notes' => 'nullable|string',
        ], [
            'capacity_percentage.in' => 'Capacity must be 50%, 70%, or 100% only.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid capacity percentage. Allowed values are 50, 70, and 100 only.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $trip = CollectionTrip::with(['truck', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        if ($user->isDriver() && (int)$trip->driver_id !== (int)$user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        $pct = (int)$request->capacity_percentage;
        $totalCheckpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
            ->where('is_active', true)
            ->count();
        $scannedCount = CheckpointQrScan::where('trip_id', $trip->id)->count();
        $remainingCount = max(0, $totalCheckpoints - $scannedCount);

        $log = DB::transaction(function () use ($trip, $user, $pct, $remainingCount, $request) {
            $log = TripCapacityLog::create([
                'trip_id' => $trip->id,
                'truck_id' => $trip->truck_id,
                'recorded_by' => $user->id,
                'capacity_percentage' => $pct,
                'remaining_checkpoints_count' => $remainingCount,
                'notes' => $request->notes,
                'recorded_at' => now(),
            ]);

            $trip->update([
                'latest_capacity_pct' => $pct,
                'is_full' => $pct === 100,
                'status' => $trip->status === CollectionTrip::STATUS_TO_DISPATCH
                    ? $trip->status
                    : CollectionTrip::STATUS_IN_PROGRESS,
            ]);

            ActivityLog::record(
                'trip.capacity_recorded',
                "Truck {$trip->truck->truck_number} capacity recorded at {$pct}% for trip {$trip->trip_code}.",
                $trip
            );

            return $log;
        });

        $backupRecommendation = null;

        if ($pct === 70) {
            DssNotificationService::notifyClenro(
                "70% Capacity Alert: {$trip->truck->truck_number}",
                "Truck {$trip->truck->truck_number} reached 70% capacity in {$trip->barangay->name} with {$remainingCount} remaining checkpoints.",
                'advisory',
                ['trip_id' => $trip->id, 'capacity' => 70]
            );

            if ($remainingCount >= 2) {
                $backupRecommendation = $this->dssService->recommendBackupForTrip($trip, 'capacity_70');
            }
        } elseif ($pct === 100) {
            $backupRecommendation = $this->dssService->recommendBackupForTrip($trip, 'capacity_100');

            // Create pending reassignment request for CLENRO approval (never auto-dispatches!)
            if (!empty($backupRecommendation['recommended_backup_truck'])) {
                $backupTruck = $backupRecommendation['recommended_backup_truck'];
                TripReassignment::create([
                    'original_trip_id' => $trip->id,
                    'original_truck_id' => $trip->truck_id,
                    'backup_truck_id' => $backupTruck->id,
                    'backup_driver_id' => $backupTruck->driver_id,
                    'trigger_type' => 'capacity_100',
                    'reason' => "Truck reached 100% FULL capacity with {$remainingCount} remaining checkpoints.",
                    'remaining_checkpoint_ids' => $backupRecommendation['remaining_checkpoints']->pluck('id')->toArray(),
                    'perimeter_dropoff_point' => $backupRecommendation['perimeter_dropoff_point'],
                    'status' => 'pending_approval',
                    'requested_by' => $user->id,
                ]);
            }

            DssNotificationService::notifyClenro(
                "FULL TRUCK ALERT (100%): {$trip->truck->truck_number}",
                "Truck {$trip->truck->truck_number} is FULL (100%) in {$trip->barangay->name}. {$remainingCount} checkpoints remain. Review backup truck recommendation.",
                'advisory',
                ['trip_id' => $trip->id, 'capacity' => 100]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Truck capacity recorded at {$pct}%.",
            'capacity_log' => $log,
            'backup_recommendation' => $backupRecommendation,
            'trip' => $trip->fresh(['capacityLogs']),
        ]);
    }

    /**
     * Incident & Exception Reporting (with optional photo evidence).
     */
    public function reportIncident(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'category' => 'required|in:truck_breakdown,road_construction,flooded_street,driver_emergency,blocked_road,other',
            'description' => 'required|string|max:2000',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'photo_base64' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        $trip = CollectionTrip::with(['truck', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('incidents', 'public');
            $photoPath = '/storage/' . $path;
        } elseif ($request->filled('photo_base64')) {
            $photoPath = $request->photo_base64;
        }

        $lastScan = CheckpointQrScan::where('trip_id', $trip->id)->latest('scanned_at')->first();

        $incident = DB::transaction(function () use ($request, $trip, $user, $lastScan, $photoPath) {
            $incident = TripIncident::create([
                'trip_id' => $trip->id,
                'truck_id' => $trip->truck_id,
                'last_checkpoint_id' => $lastScan?->checkpoint_id,
                'reported_by' => $user->id,
                'category' => $request->category,
                'description' => $request->description,
                'photo_path' => $photoPath,
                'status' => 'open',
                'reported_at' => now(),
            ]);

            if ($request->category === 'truck_breakdown') {
                $trip->truck->increment('breakdown_count');
                if ($trip->truck->breakdown_count >= 2 && $trip->truck->maintenance_status === 'no_maintenance_needed') {
                    $trip->truck->update(['maintenance_status' => 'maintenance_needed']);
                }
                $trip->update(['status' => CollectionTrip::STATUS_EXCEPTION]);
            }

            ActivityLog::record(
                'trip.incident_reported',
                "Incident ({$request->category}) reported for trip {$trip->trip_code}: {$request->description}",
                $trip
            );

            return $incident;
        });

        DssNotificationService::notifyClenro(
            "Incident Reported: {$request->category}",
            "Trip {$trip->trip_code} ({$trip->truck->truck_number}) in {$trip->barangay->name}: {$request->description}",
            'advisory',
            ['trip_id' => $trip->id, 'incident_id' => $incident->id]
        );

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Collection Incident in {$trip->barangay->name}",
            "Driver reported {$request->category}: {$request->description}",
            'advisory',
            ['trip_id' => $trip->id, 'incident_id' => $incident->id]
        );

        DssNotificationService::notifyBarangayResidents(
            $trip->barangay_id,
            "Service Delay Notice",
            "Waste collection in {$trip->barangay->name} encountered a {$request->category}. CLENRO is reviewing.",
            'advisory',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Incident report submitted and CLENRO notified.',
            'incident' => $incident->load(['lastCheckpoint', 'reporter:id,name']),
        ], 201);
    }

    /**
     * CLENRO Super Admin: Request or Approve/Reject Reassignment.
     */
    public function approveReassignment(Request $request, $reassignmentId)
    {
        $reassignment = TripReassignment::with(['originalTrip', 'backupTruck', 'originalTruck'])->find($reassignmentId);
        if (!$reassignment) {
            return response()->json(['success' => false, 'message' => 'Reassignment record not found.'], 404);
        }

        if ($reassignment->status !== 'pending_approval') {
            return response()->json(['success' => false, 'message' => 'Reassignment already processed.'], 422);
        }

        $backupTruck = $reassignment->backupTruck;
        if (!$backupTruck || !$backupTruck->is_active || $backupTruck->maintenance_status === 'in_maintenance') {
            return response()->json(['success' => false, 'message' => 'Backup truck is no longer available or is In Maintenance.'], 422);
        }

        DB::transaction(function () use ($request, $reassignment, $backupTruck) {
            $reassignment->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'notes' => $request->input('notes', $reassignment->notes),
            ]);

            $trip = $reassignment->originalTrip;
            $trip->update([
                'truck_id' => $backupTruck->id,
                'driver_id' => $reassignment->backup_driver_id ?? $backupTruck->driver_id ?? $trip->driver_id,
                'is_full' => false,
                'status' => CollectionTrip::STATUS_IN_PROGRESS,
            ]);

            $backupTruck->update(['status' => 'on_route']);

            ActivityLog::record(
                'trip.reassignment_approved',
                "CLENRO approved backup truck {$backupTruck->truck_number} for trip {$trip->trip_code}.",
                $trip
            );
        });

        $trip = $reassignment->originalTrip->fresh(['barangay', 'truck', 'driver']);
        DssNotificationService::notifyUser(
            $trip->driver_id,
            "Reassignment Approved: {$trip->trip_code}",
            "You have been assigned to complete remaining checkpoints in {$trip->barangay->name} using truck {$trip->truck->truck_number}.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Backup Truck Dispatched",
            "CLENRO approved backup truck {$trip->truck->truck_number} for {$trip->barangay->name}.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Reassignment approved and dispatched.',
            'reassignment' => $reassignment->fresh(['backupTruck', 'backupDriver:id,name']),
            'trip' => $trip,
        ]);
    }

    public function rejectReassignment(Request $request, $reassignmentId)
    {
        $reassignment = TripReassignment::find($reassignmentId);
        if (!$reassignment) {
            return response()->json(['success' => false, 'message' => 'Reassignment record not found.'], 404);
        }

        $reassignment->update([
            'status' => 'rejected',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'notes' => $request->input('notes', 'Rejected by CLENRO Super Admin'),
        ]);

        ActivityLog::record('trip.reassignment_rejected', "Rejected reassignment #{$reassignment->id}.", $reassignment);

        return response()->json([
            'success' => true,
            'message' => 'Reassignment rejected.',
            'reassignment' => $reassignment,
        ]);
    }

    /**
     * STAGE 4 (MRF / Sanitary Landfill Staff): Verify Trip QR & Submit Weighbridge Record.
     * Trip is marked COMPLETED ONLY after successful disposal verification.
     */
    public function submitDisposal(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_qr_code' => 'required|string|max:150',
            'destination_name' => 'nullable|string|max:150',
            'gross_weight_kg' => 'nullable|numeric|min:0',
            'tare_weight_kg' => 'nullable|numeric|min:0',
            'net_weight_kg' => 'nullable|numeric|min:0',
            'status' => 'nullable|in:verified,exception',
            'exception_reason' => 'nullable|string',
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $trip = CollectionTrip::with(['truck', 'barangay'])
            ->where('trip_qr_code', trim($request->trip_qr_code))
            ->first();

        if (!$trip) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid trip QR code. No matching collection trip found.',
            ], 422);
        }

        if ($trip->status === CollectionTrip::STATUS_COMPLETED) {
            return response()->json([
                'success' => false,
                'message' => "Trip {$trip->trip_code} is already completed and verified.",
            ], 409);
        }

        $gross = $request->filled('gross_weight_kg') ? (float)$request->gross_weight_kg : null;
        $tare = $request->filled('tare_weight_kg') ? (float)$request->tare_weight_kg : null;
        $net = $request->filled('net_weight_kg') ? (float)$request->net_weight_kg : null;

        if ($net === null && $gross !== null && $tare !== null) {
            $net = max(0, $gross - $tare);
        }

        $disposalStatus = $request->input('status', 'verified');
        if ($disposalStatus === 'verified' && $net === null) {
            return response()->json([
                'success' => false,
                'message' => 'Net weight (or gross and tare weights) is required to verify disposal.',
            ], 422);
        }

        $record = DB::transaction(function () use ($request, $trip, $gross, $tare, $net, $disposalStatus) {
            $record = DisposalRecord::create([
                'trip_id' => $trip->id,
                'truck_id' => $trip->truck_id,
                'mrf_staff_id' => $request->user()->id,
                'destination_name' => $request->input('destination_name', $trip->disposal_destination),
                'trip_qr_scanned' => trim($request->trip_qr_code),
                'gross_weight_kg' => $gross,
                'tare_weight_kg' => $tare,
                'net_weight_kg' => $net,
                'status' => $disposalStatus,
                'exception_reason' => $request->exception_reason,
                'remarks' => $request->remarks,
                'weighed_at' => now(),
            ]);

            if ($disposalStatus === 'verified') {
                $trip->update([
                    'status' => CollectionTrip::STATUS_COMPLETED,
                    'completed_at' => now(),
                ]);
                if ($trip->truck && $trip->truck->maintenance_status !== 'in_maintenance') {
                    $trip->truck->update(['status' => 'available']);
                }
            } else {
                $trip->update(['status' => CollectionTrip::STATUS_EXCEPTION]);
            }

            ActivityLog::record(
                'trip.disposal_recorded',
                "Disposal {$disposalStatus} for trip {$trip->trip_code} (Net: " . ($net ?? 0) . " kg).",
                $trip
            );

            return $record;
        });

        // Evaluate Three-Way Verification automatically
        $verification = $this->dssService->evaluateThreeWayVerification($trip->fresh());

        DssNotificationService::notifyClenro(
            "Disposal {$disposalStatus}: {$trip->trip_code}",
            "Trip {$trip->trip_code} weighed at {$record->destination_name} (Net: " . ($net ?? 0) . " kg). Verification: {$verification->verification_status}.",
            'schedule',
            ['trip_id' => $trip->id, 'disposal_id' => $record->id]
        );

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Collection Trip Completed",
            "Trip {$trip->trip_code} for {$trip->barangay->name} has completed disposal verification.",
            'schedule',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => $disposalStatus === 'verified'
                ? 'Disposal verified and trip marked COMPLETED.'
                : 'Disposal exception recorded for CLENRO review.',
            'disposal_record' => $record,
            'verification' => $verification,
            'trip' => $trip->fresh(['truck', 'barangay']),
        ], 201);
    }

    /**
     * MRF Staff: View their own disposal records.
     */
    public function myDisposalRecords(Request $request)
    {
        $user = $request->user();
        $query = DisposalRecord::with(['trip.barangay:id,name', 'truck:id,truck_number,plate_number', 'staff:id,name']);

        if (!$user->isSuperAdmin()) {
            $query->where('mrf_staff_id', $user->id);
        }

        return response()->json([
            'success' => true,
            'records' => $query->latest('weighed_at')->limit(100)->get(),
        ]);
    }

    /**
     * Super Admin: Reschedule a trip or reassign an unavailable driver or truck.
     */
    public function rescheduleOrReassign(Request $request, $id)
    {
        $trip = CollectionTrip::with(['truck', 'driver', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'driver_id' => 'nullable|exists:users,id',
            'truck_id' => 'nullable|exists:trucks,id',
            'collection_date' => 'nullable|date',
            'expected_start_time' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $targetDate = $request->filled('collection_date')
            ? $request->collection_date
            : (string) $trip->collection_date?->toDateString();

        $oldSnapshot = [
            'collection_date' => (string) $trip->collection_date?->toDateString(),
            'expected_start_time' => $trip->expected_start_time,
            'driver_id' => $trip->driver_id,
            'truck_id' => $trip->truck_id,
        ];

        $result = DB::transaction(function () use ($request, $trip, $targetDate) {
            $activeStatuses = [
                CollectionTrip::STATUS_TO_DISPATCH,
                CollectionTrip::STATUS_IN_TRANSIT,
                CollectionTrip::STATUS_OUT_FOR_COLLECTION,
                CollectionTrip::STATUS_IN_PROGRESS,
            ];

            if ($request->filled('truck_id')) {
                $newTruck = Truck::lockForUpdate()->find($request->truck_id);
                if (!$newTruck || !$newTruck->is_active || $newTruck->status === 'inactive' || $newTruck->maintenance_status === 'in_maintenance') {
                    return ['error' => 'Replacement truck is unavailable, inactive, or under maintenance.', 'code' => 422];
                }
                $truckConflict = CollectionTrip::where('id', '!=', $trip->id)
                    ->where('truck_id', $newTruck->id)
                    ->whereDate('collection_date', $targetDate)
                    ->whereIn('status', $activeStatuses)
                    ->exists();
                if ($truckConflict) {
                    return ['error' => 'Replacement truck already has an active trip on that date.', 'code' => 422];
                }
                $trip->truck_id = $newTruck->id;
            }

            if ($request->filled('driver_id')) {
                $newDriver = User::lockForUpdate()->find($request->driver_id);
                if (!$newDriver || in_array($newDriver->availability_status, ['unavailable', 'on_leave'], true)) {
                    return ['error' => 'Replacement driver is marked unavailable or on leave.', 'code' => 422];
                }
                $driverConflict = CollectionTrip::where('id', '!=', $trip->id)
                    ->where('driver_id', $newDriver->id)
                    ->whereDate('collection_date', $targetDate)
                    ->whereIn('status', $activeStatuses)
                    ->exists();
                if ($driverConflict) {
                    return ['error' => 'Replacement driver already has an active trip on that date.', 'code' => 422];
                }
                $trip->driver_id = $newDriver->id;
            }

            if ($request->filled('collection_date') && $request->collection_date !== (string) $trip->collection_date?->toDateString()) {
                $trip->rescheduled_from_date = $trip->collection_date;
                $trip->collection_date = $request->collection_date;
                $trip->reschedule_reason = $request->reason;
            }

            if ($request->filled('expected_start_time')) {
                $trip->expected_start_time = $request->expected_start_time . ':00';
            }

            $trip->save();
            return ['trip' => $trip];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'message' => $result['error']], $result['code']);
        }

        $newSnapshot = [
            'collection_date' => (string) $trip->collection_date?->toDateString(),
            'expected_start_time' => $trip->expected_start_time,
            'driver_id' => $trip->driver_id,
            'truck_id' => $trip->truck_id,
        ];

        try {
            ActivityLog::record(
                'trip.rescheduled_or_reassigned',
                "Updated trip {$trip->trip_code}: {$request->reason} | Old: " . json_encode($oldSnapshot) . " | New: " . json_encode($newSnapshot),
                $trip
            );
        } catch (\Throwable) {}

        if ($trip->driver_id) {
            DssNotificationService::notifyUser(
                $trip->driver_id,
                "Trip Rescheduled: {$trip->trip_code}",
                "Your trip for {$trip->barangay?->name} is scheduled for {$trip->collection_date}. Reason: {$request->reason}",
                'schedule',
                ['trip_id' => $trip->id]
            );
        }

        DssNotificationService::notifyBarangayAdmins(
            $trip->barangay_id,
            "Trip Updated: {$trip->trip_code}",
            "Schedule/driver updated for {$trip->barangay?->name} ({$trip->collection_date}). Reason: {$request->reason}",
            'schedule',
            ['trip_id' => $trip->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Trip rescheduled / driver reassigned successfully.',
            'old_schedule' => $oldSnapshot,
            'new_schedule' => $newSnapshot,
            'trip' => $trip->fresh(['truck', 'driver:id,name,email,availability_status', 'barangay:id,name']),
        ]);
    }

    /**
     * Super Admin: Manual fallback override when automatic QR/GPS process fails.
     */
    public function manualOverride(Request $request, $id)
    {
        $trip = CollectionTrip::with(['truck', 'driver', 'barangay'])->find($id);
        if (!$trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:to_dispatch,in_transit,out_for_collection,in_progress,completed,cancelled',
            'reason' => 'required|string|max:500',
            'selected_action' => 'nullable|string|max:120',
            'latest_capacity_pct' => 'nullable|in:50,70,100',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $previousState = [
            'status' => $trip->status,
            'latest_capacity_pct' => $trip->latest_capacity_pct,
            'is_full' => (bool) $trip->is_full,
        ];

        $selectedAction = $request->input('selected_action') ?: "force_status_{$request->status}";
        $overrideTimestamp = now()->toIso8601String();

        $trip->status = $request->status;
        $trip->is_manual_override = true;
        $trip->manual_override_reason = $request->reason;
        if ($request->filled('latest_capacity_pct')) {
            $trip->latest_capacity_pct = (int) $request->latest_capacity_pct;
            $trip->is_full = $trip->latest_capacity_pct >= 100;
        }
        if ($request->status === CollectionTrip::STATUS_IN_TRANSIT && !$trip->started_at) {
            $trip->started_at = now();
        }
        if ($request->status === CollectionTrip::STATUS_COMPLETED && !$trip->completed_at) {
            $trip->completed_at = now();
        }
        $trip->save();

        $newState = [
            'status' => $trip->status,
            'latest_capacity_pct' => $trip->latest_capacity_pct,
            'is_full' => (bool) $trip->is_full,
        ];

        try {
            ActivityLog::record(
                'trip.manual_override',
                "Manual override [{$selectedAction}] on trip {$trip->trip_code} at {$overrideTimestamp}. Prev: " . json_encode($previousState) . " -> New: " . json_encode($newState) . ". Reason: {$request->reason}",
                $trip
            );
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Manual override applied: trip {$trip->trip_code} is now {$trip->status}.",
            'audit' => [
                'selected_action' => $selectedAction,
                'timestamp' => $overrideTimestamp,
                'previous_state' => $previousState,
                'new_state' => $newState,
                'reason' => $request->reason,
                'authorized_by' => $request->user()?->id,
            ],
            'trip' => $trip->fresh(['truck', 'driver:id,name,email', 'barangay:id,name']),
        ]);
    }
}
