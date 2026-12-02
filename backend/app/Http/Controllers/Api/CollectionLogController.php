<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use App\Models\CollectionLog;
use App\Models\CollectionLogAudit;
use App\Models\CollectionLogVerification;
use App\Models\CollectionRoute;
use App\Models\Notification;
use App\Models\Truck;
use App\Models\User;
use App\Services\CollectionDssSyncService;
use App\Support\SafeImageUpload;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CollectionLogController extends Controller
{
    /**
     * Submit a new collection log from driver mobile app.
     * Enforces:
     * - Stateless driver auth via Sanctum token
     * - Server-side timestamp
     * - Idempotency key per submission to prevent duplicates under weak mobile connections
     * - Insert-only records (creates a brand new row)
     * - Initial audit log creation
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount_collected' => 'required|numeric|min:0.01',
            'unit' => 'nullable|string|in:tons,volume_cu_m,kg',
            'barangay_name' => 'required|string|max:160',
            'current_location' => 'nullable|string|max:160',
            'barangay_id' => 'nullable|integer',
            'waste_type' => 'nullable|string|max:50',
            'truck_id' => 'nullable|integer',
            'plate_number' => 'nullable|string|max:60',
            'truck_number' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:1000',
            'photo' => 'nullable',
            'image' => 'nullable',
            'photo_url' => 'nullable|string',
            'image_url' => 'nullable|string',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }
        $idempotencyKey = $validated['idempotency_key'] ?? (string) Str::uuid();

        // 1. Idempotency Check: if key already exists, return existing record
        // Prevents duplicates on retries over unstable mobile internet
        $existing = CollectionLog::with(['driver:id,name,email', 'truck:id,truck_number,plate_number', 'audits'])
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return response()->json([
                'success' => true,
                'message' => 'Collection log already recorded (idempotent replay).',
                'is_idempotent_replay' => true,
                'data' => $existing,
            ], 200);
        }

        // 2. Resolve Barangay ID if not provided
        $barangayId = $validated['barangay_id'] ?? null;
        if (!$barangayId) {
            $matchedBarangay = Barangay::where('name', $validated['barangay_name'])
                ->orWhere('name', 'like', "%{$validated['barangay_name']}%")
                ->first();
            if ($matchedBarangay) {
                $barangayId = $matchedBarangay->id;
            }
        }

        // 3. Resolve Truck ID: use specified truck, plate/truck number, or active truck assigned to this driver
        $truckId = $validated['truck_id'] ?? null;
        if (!$truckId && !empty($validated['plate_number'])) {
            $truckId = Truck::where('plate_number', trim($validated['plate_number']))->value('id');
        }
        if (!$truckId && !empty($validated['truck_number'])) {
            $truckId = Truck::where('truck_number', trim($validated['truck_number']))->value('id');
        }
        if (!$truckId) {
            $activeRouteTruckId = CollectionRoute::where('assigned_personnel_id', $user->id)
                ->whereIn('status', ['ongoing', 'in_progress', 'scheduled', 'delayed'])
                ->orderByRaw("CASE WHEN status IN ('ongoing','in_progress') THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->value('truck_id');

            $truckId = $activeRouteTruckId ?: Truck::where('driver_id', $user->id)->value('id');
        }

        // 4. Process Photo Upload (Proof of pickup / waste photos)
        $photoUrl = $this->processPhotoUpload($request);

        // 5. Safe concurrent write inside transaction
        try {
            $collectionLog = DB::transaction(function () use ($validated, $user, $barangayId, $truckId, $idempotencyKey, $photoUrl) {
                $serverTimestamp = now();

                $log = CollectionLog::create([
                    'driver_id' => $user->id,
                    'truck_id' => $truckId,
                    'barangay_id' => $barangayId,
                    'barangay_name' => $validated['barangay_name'],
                    'amount_collected' => (float) $validated['amount_collected'],
                    'unit' => $validated['unit'] ?? 'tons',
                    'waste_type' => $validated['waste_type'] ?? 'Residual',
                    'notes' => $validated['notes'] ?? null,
                    'photo_url' => $photoUrl,
                    'idempotency_key' => $idempotencyKey,
                    'is_finalized' => false,
                    'finalized_at' => null,
                    'server_timestamp' => $serverTimestamp,
                ]);

                // Create initial audit trail entry
                CollectionLogAudit::create([
                    'collection_log_id' => $log->id,
                    'user_id' => $user->id,
                    'action' => 'CREATED',
                    'old_values' => null,
                    'new_values' => [
                        'amount_collected' => (float) $validated['amount_collected'],
                        'unit' => $validated['unit'] ?? 'tons',
                        'barangay_name' => $validated['barangay_name'],
                        'waste_type' => $validated['waste_type'] ?? 'Residual',
                        'notes' => $validated['notes'] ?? null,
                        'photo_url' => $photoUrl,
                    ],
                    'reason' => 'Initial collection log submitted by driver via mobile app',
                    'created_at' => $serverTimestamp,
                ]);

                // Connect real-time disposal log directly to the truck's Current Route Location
                $effectiveLocation = trim((string) ($validated['current_location'] ?? ''));
                if ($effectiveLocation === '') {
                    $effectiveLocation = trim((string) $validated['barangay_name']);
                }
                if ($truckId) {
                    $linkedTruck = Truck::find($truckId);
                    if ($linkedTruck) {
                        if ($effectiveLocation !== '') {
                            $linkedTruck->current_location = $effectiveLocation;
                            $linkedTruck->current_location_source = 'disposal_log';
                            $linkedTruck->location_updated_at = $serverTimestamp;
                        }
                        $loggedTons = CollectionDssSyncService::toMetricTons((float) $validated['amount_collected'], $validated['unit'] ?? 'tons');
                        $linkedTruck->current_load_tons = round((float) ($linkedTruck->current_load_tons ?? 0) + $loggedTons, 2);
                        $linkedTruck->save();

                        // Automatically push Cycle 2 / Relief Truck alert to DSS queue at 100% capacity with remaining stops
                        $capTons = (float) ($linkedTruck->capacity_tons ?: Truck::parseCapacityTons($linkedTruck->capacity, $linkedTruck->truck_type));
                        if ($capTons > 0 && $linkedTruck->current_load_tons >= $capTons) {
                            $activeRoute = CollectionRoute::where('truck_id', $linkedTruck->id)
                                ->whereIn('status', ['ongoing', 'in_progress', 'scheduled'])
                                ->orderByDesc('id')
                                ->first();

                            if ($activeRoute) {
                                $stopsArr = is_array($activeRoute->collection_stops) ? $activeRoute->collection_stops : [];
                                $remainingCount = collect($stopsArr)
                                    ->filter(fn ($s) => strtolower((string) ($s['status'] ?? 'pending')) !== 'completed')
                                    ->count();
                                if ($remainingCount > 0 && !$activeRoute->capacity_overloaded) {
                                    $activeRoute->capacity_overloaded = true;
                                    $activeRoute->emergency_type = $activeRoute->emergency_type ?: 'full_capacity';
                                    $activeRoute->emergency_reported_at = $serverTimestamp;
                                    $activeRoute->emergency_notes = "100% truck capacity reached ({$linkedTruck->current_load_tons}t / {$capTons}t) with {$remainingCount} stop(s) remaining.";
                                    $activeRoute->save();
                                }
                            }
                        }
                    }
                }

                // Log system activity if model exists
                try {
                    ActivityLog::create([
                        'user_id' => $user->id,
                        'action' => 'collection_log.created',
                        'description' => "Driver {$user->name} recorded {$log->amount_collected} {$log->unit} at {$log->barangay_name}.",
                    ]);
                } catch (\Throwable) {
                    // Silently ignore activity log if table schema differs
                }

                return $log;
            });

            try {
                CollectionDssSyncService::syncCollectionLog($collectionLog, 'Mobile Driver Collection Log');
            } catch (\Throwable) {
                // Keep log save resilient even in minimal DB test tables
            }

            $collectionLog->load([
                'driver:id,name,email,employee_code,phone',
                'truck:id,truck_number,plate_number,truck_type,operating_zone',
                'audits',
                'pileupReport',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Collection log saved successfully with photo proof.',
                'data' => $collectionLog,
            ], 201);

        } catch (QueryException $e) {
            // Handle race condition where duplicate idempotency_key was inserted concurrently
            if ($e->getCode() == 23000 || str_contains($e->getMessage(), 'Duplicate entry')) {
                $duplicate = CollectionLog::with(['driver:id,name,email', 'truck:id,truck_number,plate_number', 'audits'])
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                return response()->json([
                    'success' => true,
                    'message' => 'Collection log already recorded (concurrent idempotency matched).',
                    'is_idempotent_replay' => true,
                    'data' => $duplicate,
                ], 200);
            }

            throw $e;
        }
    }

    /**
     * List collection logs.
     * Drivers see their own logs by default.
     * Admin/super_admin see all logs.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $user->loadMissing('roles:id,name');
            $isStaffOrAdmin = $user->roles->whereIn('name', ['admin', 'super_admin', 'barangay_admin', 'inspector'])->isNotEmpty();
        } else {
            $isStaffOrAdmin = true;
        }

        $query = CollectionLog::with([
                'driver:id,name,email,employee_code,phone,avatar,role_avatars',
                'driver.roles:id,name',
                'truck:id,truck_number,plate_number,truck_type,operating_zone',
                'audits',
                'pileupReport:id,collection_log_id,incident_code,location_zone,estimated_tonnage,waste_volume_m3',
                'verification.verifier:id,name',
            ])
            ->orderBy('id', 'desc');

        // Driver restriction: drivers can only view their own logs unless admin requested
        if ($user && (!$isStaffOrAdmin || $request->query('my_logs_only'))) {
            $query->where('driver_id', $user->id);
        }

        if ($request->filled('truck_id')) {
            $query->where('truck_id', (int) $request->query('truck_id'));
        }

        if ($request->filled('plate_number')) {
            $plateFilter = trim((string) $request->query('plate_number'));
            $query->whereHas('truck', fn ($tq) => $tq->where('plate_number', $plateFilter));
        }

        if ($request->has('is_finalized') && $request->query('is_finalized') !== '') {
            $isFinalized = filter_var($request->query('is_finalized'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_finalized', $isFinalized);
        }

        if ($request->query('barangay')) {
            $query->where('barangay_name', 'like', "%{$request->query('barangay')}%");
        }

        $logs = $query->paginate($request->query('per_page', 30));

        return response()->json([
            'success' => true,
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
                'per_page' => $logs->perPage(),
            ],
        ]);
    }

    /**
     * Verify or flag a driver-submitted collection log (Super Admin / Admin).
     */
    public function verify(Request $request, int $id): JsonResponse
    {
        $log = CollectionLog::findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:pending,verified,flagged',
            'flagged_reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $verification = CollectionLogVerification::updateOrCreate(
            ['collection_log_id' => $log->id],
            [
                'status' => $validated['status'],
                'verified_by' => $request->user()?->id,
                'verified_at' => now(),
                'flagged_reason' => $validated['status'] === 'flagged' ? ($validated['flagged_reason'] ?? 'Weight discrepancy requires review') : null,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        $verification->load('verifier:id,name');

        ActivityLog::record(
            'collection_log_' . $validated['status'],
            "Marked collection log #{$log->id} ({$log->barangay_name}) as {$validated['status']}",
            $verification
        );

        return response()->json([
            'success' => true,
            'message' => 'Collection log verification updated.',
            'data' => $verification,
        ]);
    }

    /**
     * Get a single collection log with complete audit history.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $log = CollectionLog::with(['driver:id,name,email', 'truck:id,truck_number,plate_number', 'audits.user:id,name,email'])
            ->findOrFail($id);

        $isStaffOrAdmin = $user->roles()->whereIn('name', ['admin', 'super_admin', 'barangay_admin', 'inspector'])->exists();

        if ($log->driver_id !== $user->id && !$isStaffOrAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You may only view your own collection logs.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $log,
        ]);
    }

    /**
     * Driver UPDATE for typographical error before finalization.
     * Enforces:
     * - Exception: only for typographical error correction
     * - ONLY while entry is NOT yet finalized
     * - Driver can ONLY edit their own entries
     * - Audit trail logs old value, new value, who changed it, and when.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $log = CollectionLog::findOrFail($id);

        // 1. Ownership check: Driver may only edit their own entries
        if ($log->driver_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Drivers may only edit their own non-finalized entries.',
            ], 403);
        }

        // 2. Finalization check: Once finalized, locked against any update
        if ($log->is_finalized) {
            return response()->json([
                'success' => false,
                'message' => 'Operation rejected: This collection entry is finalized and permanently locked from editing.',
            ], 422);
        }

        $validated = $request->validate([
            'amount_collected' => 'sometimes|required|numeric|min:0.01',
            'unit' => 'nullable|string|in:tons,volume_cu_m,kg',
            'waste_type' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:1000',
            'barangay_name' => 'nullable|string|max:100',
            'reason' => 'nullable|string|max:255',
        ]);

        $oldValues = [
            'amount_collected' => (float) $log->amount_collected,
            'unit' => $log->unit,
            'waste_type' => $log->waste_type,
            'notes' => $log->notes,
            'barangay_name' => $log->barangay_name,
        ];

        $newValues = [];
        if (isset($validated['amount_collected'])) {
            $newValues['amount_collected'] = (float) $validated['amount_collected'];
            $log->amount_collected = $validated['amount_collected'];
        }
        if (isset($validated['unit'])) {
            $newValues['unit'] = $validated['unit'];
            $log->unit = $validated['unit'];
        }
        if (isset($validated['waste_type'])) {
            $newValues['waste_type'] = $validated['waste_type'];
            $log->waste_type = $validated['waste_type'];
        }
        if (array_key_exists('notes', $validated)) {
            $newValues['notes'] = $validated['notes'];
            $log->notes = $validated['notes'];
        }
        if (isset($validated['barangay_name'])) {
            $newValues['barangay_name'] = $validated['barangay_name'];
            $log->barangay_name = $validated['barangay_name'];
        }

        $newPhoto = $this->processPhotoUpload($request);
        if ($newPhoto) {
            $newValues['photo_url'] = $newPhoto;
            $log->photo_url = $newPhoto;
        }

        try {
            DB::transaction(function () use ($log, $user, $oldValues, $newValues, $validated) {
                $log->save();

                // Record correction in audit trail
                CollectionLogAudit::create([
                    'collection_log_id' => $log->id,
                    'user_id' => $user->id,
                    'action' => 'TYPO_CORRECTED',
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                    'reason' => $validated['reason'] ?? 'Typographical error correction by driver prior to finalization',
                    'created_at' => now(),
                ]);
            });

            try {
                CollectionDssSyncService::syncCollectionLog($log, 'Mobile Driver Collection Log');
            } catch (\Throwable) {
            }

            $log->load([
                'driver:id,name,email,employee_code,phone',
                'truck:id,truck_number,plate_number,truck_type,operating_zone',
                'audits',
                'pileupReport',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Typographical correction saved. Audit trail recorded.',
                'data' => $log,
            ]);

        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Database rule prevented update: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Finalize and permanently lock a collection log.
     * Enforces:
     * - Once an entry is finalized, it is locked and cannot be edited or deleted.
     * - Records FINALIZED in audit trail.
     */
    public function finalize(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $log = CollectionLog::findOrFail($id);

        // Ownership check
        if ($log->driver_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You can only finalize your own collection logs.',
            ], 403);
        }

        if ($log->is_finalized) {
            return response()->json([
                'success' => false,
                'message' => 'Record is already finalized and locked.',
                'data' => $log,
            ], 400);
        }

        try {
            DB::transaction(function () use ($log, $user) {
                $log->is_finalized = true;
                $log->finalized_at = now();
                $log->save();

                // Record finalization in audit trail
                CollectionLogAudit::create([
                    'collection_log_id' => $log->id,
                    'user_id' => $user->id,
                    'action' => 'FINALIZED',
                    'old_values' => ['is_finalized' => false],
                    'new_values' => ['is_finalized' => true, 'finalized_at' => $log->finalized_at],
                    'reason' => 'Driver confirmed and finalized entry. Record locked permanently.',
                    'created_at' => now(),
                ]);

                // Update linked truck's recorded full-collection total & latest route location
                if ($log->truck_id) {
                    $linkedTruck = Truck::find($log->truck_id);
                    if ($linkedTruck) {
                        $finalizedLogs = CollectionLog::where('truck_id', $linkedTruck->id)
                            ->where('is_finalized', true)
                            ->get(['amount_collected', 'unit']);
                        $finalizedSum = $finalizedLogs->reduce(
                            fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
                            0.0
                        );
                        $linkedTruck->last_collection_total_tons = round($finalizedSum, 2);
                        $linkedTruck->last_collection_completed_at = $log->finalized_at;
                        if (!empty($log->barangay_name) && empty($linkedTruck->current_location)) {
                            $linkedTruck->current_location = $log->barangay_name;
                            $linkedTruck->current_location_source = 'disposal_log';
                            $linkedTruck->location_updated_at = $log->finalized_at;
                        }
                        $linkedTruck->save();
                    }
                }

                // Notify residents belonging to this matching barangay
                $barangayId = $log->barangay_id;
                $barangayName = $log->barangay_name;

                $residentQuery = User::whereHas('roles', function ($q) {
                    $q->where('name', 'resident');
                });

                if ($barangayId) {
                    $residentQuery->where(function ($q) use ($barangayId, $barangayName) {
                        $q->where('barangay_id', $barangayId);
                        if ($barangayName) {
                            $q->orWhere('address', 'like', "%{$barangayName}%");
                        }
                    });
                } elseif ($barangayName) {
                    $residentQuery->where('address', 'like', "%{$barangayName}%");
                }

                $residents = $residentQuery->get();
                $driverName = $user->name ?: 'Assigned Driver';

                foreach ($residents as $resident) {
                    Notification::create([
                        'user_id' => $resident->id,
                        'title' => 'Waste Collection Completed',
                        'message' => "Waste collection in {$barangayName} has been completed by driver {$driverName}. Thank you for keeping our community clean!",
                        'type' => 'schedule',
                        'is_read' => false,
                    ]);
                }
            });

            try {
                CollectionDssSyncService::syncCollectionLog($log, 'Mobile Driver Collection Log');
            } catch (\Throwable) {
            }

            $log->load([
                'driver:id,name,email,employee_code,phone',
                'truck:id,truck_number,plate_number,truck_type,operating_zone',
                'audits',
                'pileupReport',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Collection log finalized successfully. It is now permanently locked.',
                'data' => $log,
            ]);

        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to finalize: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Returns all active barangays in Cagayan de Oro City (Barangays 1-40 plus any added barangays)
     * with GPS coordinates, assigned truck routes, and current collection status.
     */
    public function barangays1to40(): JsonResponse
    {
        $barangays = Barangay::where('is_active', true)
            ->orderBy('id', 'asc')
            ->get()
            ->unique(fn (Barangay $b) => mb_strtolower(trim($b->name)))
            ->sort(function (Barangay $a, Barangay $b) {
                $aPilot = preg_match('/^Barangay\s+(\d+)$/i', trim($a->name), $am) ? (int) $am[1] : null;
                $bPilot = preg_match('/^Barangay\s+(\d+)$/i', trim($b->name), $bm) ? (int) $bm[1] : null;
                if ($aPilot !== null && $bPilot !== null) {
                    return $aPilot <=> $bPilot;
                }
                if ($aPilot !== null) {
                    return -1;
                }
                if ($bPilot !== null) {
                    return 1;
                }
                return strnatcasecmp($a->name, $b->name);
            })
            ->values();

        // Calculate today's collection stats per barangay with proper unit normalization to metric tons
        $todayRawLogs = CollectionLog::whereDate('created_at', now()->toDateString())
            ->get(['barangay_name', 'amount_collected', 'unit'])
            ->groupBy('barangay_name');

        $mapped = $barangays->map(function ($b, $index) use ($todayRawLogs) {
            $isPilot = preg_match('/^Barangay\s+(\d+)$/i', trim($b->name), $m);
            $num = $isPilot ? (int) $m[1] : ($index + 1);
            $routeNum = $isPilot ? min(4, max(1, (int) ceil($num / 10))) : 1;
            $truckPlate = sprintf("KAL-%03d", 100 + $routeNum);
            $logsForBrgy = $todayRawLogs->get($b->name, collect());
            $tonsSum = $logsForBrgy->reduce(
                fn (float $c, CollectionLog $l) => $c + CollectionDssSyncService::toMetricTons((float) $l->amount_collected, $l->unit),
                0.0
            );

            return [
                'id' => $b->id,
                'number' => $num,
                'name' => $b->name,
                'code' => $b->code,
                'city' => $b->city,
                'latitude' => (float) ($b->latitude ?? 8.4822),
                'longitude' => (float) ($b->longitude ?? 124.6472),
                'route_number' => $routeNum,
                'route_name' => $isPilot
                    ? "Route #0{$routeNum} (Barangay " . (($routeNum - 1) * 10 + 1) . " - " . ($routeNum * 10) . ")"
                    : ($b->description ?: 'Expanded CDO Barangay'),
                'assigned_truck' => $truckPlate,
                'description' => $b->description,
                'today_collected_tons' => round($tonsSum, 2),
                'today_logs_count' => $logsForBrgy->count(),
            ];
        });

        return response()->json([
            'success' => true,
            'city' => 'Cagayan de Oro City',
            'region' => 'Northern Mindanao (Region X), Philippines',
            'total_barangays' => $mapped->count(),
            'routes' => [
                ['route_number' => 1, 'name' => 'Route 1: North Poblacion', 'barangays' => '1 - 10', 'truck' => 'KAL-101'],
                ['route_number' => 2, 'name' => 'Route 2: Central Poblacion', 'barangays' => '11 - 20', 'truck' => 'KAL-102'],
                ['route_number' => 3, 'name' => 'Route 3: East Poblacion', 'barangays' => '21 - 30', 'truck' => 'KAL-103'],
                ['route_number' => 4, 'name' => 'Route 4: South Poblacion', 'barangays' => '31 - 40', 'truck' => 'KAL-104'],
            ],
            'data' => $mapped,
        ]);
    }

    /**
     * Process uploaded multipart photo or base64 image safely and return web-accessible URL.
     *
     * @throws ValidationException
     */
    private function processPhotoUpload(Request $request): ?string
    {
        if ($request->hasFile('photo')) {
            return SafeImageUpload::storeUploadedFile($request->file('photo'), 'pickups', 'pickup', 'photo');
        }

        if ($request->hasFile('image')) {
            return SafeImageUpload::storeUploadedFile($request->file('image'), 'pickups', 'pickup', 'image');
        }

        $rawPhoto = $request->input('photo_url') ?? $request->input('image_url') ?? $request->input('photo') ?? $request->input('image');
        if (is_string($rawPhoto) && trim($rawPhoto) !== '') {
            if (str_starts_with(trim($rawPhoto), 'data:image/')) {
                return SafeImageUpload::storeBase64Image($rawPhoto, 'pickups', 'pickup', 'photo');
            }

            $sanitized = SafeImageUpload::sanitizeImageUrl($rawPhoto);
            if ($sanitized === null) {
                throw ValidationException::withMessages([
                    'photo' => ['Photo must be a valid JPEG/PNG/WEBP image upload, base64 data URI, or HTTP(S) URL.'],
                ]);
            }

            return $sanitized;
        }

        return null;
    }
}
