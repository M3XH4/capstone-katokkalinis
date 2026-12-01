<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OfflineSyncController extends Controller
{
    /**
     * POST /api/offline/sync
     * Sync a batch of offline-queued actions from the mobile app.
     * Each action has: action_type, payload, idempotency_key, device_id
     */
    public function sync(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'actions' => 'required|array|min:1|max:50',
            'actions.*.action_type' => 'required|string|in:scan_checkpoint,capacity_report,incident_report,rejection_audit,scan_truck_qr',
            'actions.*.payload' => 'required|array',
            'actions.*.idempotency_key' => 'required|string|max:120',
            'actions.*.device_id' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $userId = auth()->id();
        $synced = [];
        $errors = [];

        foreach ($request->input('actions') as $action) {
            $key = $action['idempotency_key'];
            $actionType = $action['action_type'];
            $payload = $action['payload'];
            $deviceId = $action['device_id'] ?? 'unknown';

            // Check idempotency – skip if already processed
            $existing = DB::table('offline_sync_queue')
                ->where('idempotency_key', $key)
                ->first();

            if ($existing && $existing->synced) {
                $synced[] = ['idempotency_key' => $key, 'status' => 'already_synced'];
                continue;
            }

            // Record/update in queue
            $queueId = $existing ? $existing->id : DB::table('offline_sync_queue')->insertGetId([
                'device_id' => $deviceId,
                'user_id' => $userId,
                'action_type' => $actionType,
                'payload' => json_encode($payload),
                'idempotency_key' => $key,
                'synced' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            try {
                $result = $this->processAction($actionType, $payload, $userId);

                DB::table('offline_sync_queue')
                    ->where('id', $queueId)
                    ->update(['synced' => true, 'synced_at' => now(), 'updated_at' => now()]);

                $synced[] = [
                    'idempotency_key' => $key,
                    'status' => 'processed',
                    'result' => $result,
                ];
            } catch (\Throwable $e) {
                $errMsg = $e->getMessage();

                DB::table('offline_sync_queue')
                    ->where('id', $queueId)
                    ->update(['error_message' => $errMsg, 'updated_at' => now()]);

                $errors[] = [
                    'idempotency_key' => $key,
                    'action_type' => $actionType,
                    'error' => $errMsg,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'synced' => $synced,
            'errors' => $errors,
            'synced_count' => count($synced),
            'error_count' => count($errors),
        ]);
    }

    /**
     * Route each offline action to the right handler.
     */
    private function processAction(string $actionType, array $payload, ?int $userId): array
    {
        return match ($actionType) {
            'scan_checkpoint' => $this->handleScanCheckpoint($payload, $userId),
            'capacity_report' => $this->handleCapacityReport($payload, $userId),
            'incident_report' => $this->handleIncidentReport($payload, $userId),
            'rejection_audit' => $this->handleRejectionAudit($payload, $userId),
            'scan_truck_qr' => $this->handleScanTruckQr($payload, $userId),
            default => throw new \InvalidArgumentException("Unknown action_type: {$actionType}"),
        };
    }

    private function handleScanCheckpoint(array $p, ?int $userId): array
    {
        $tripId = $p['trip_id'] ?? null;
        $qrCode = $p['qr_code'] ?? null;
        if (! $tripId || ! $qrCode) {
            throw new \RuntimeException('scan_checkpoint requires trip_id and qr_code.');
        }

        $trip = DB::table('collection_trips')->where('id', $tripId)->first();
        if (! $trip) throw new \RuntimeException("Trip {$tripId} not found.");

        $checkpoint = DB::table('collection_checkpoints')
            ->where('qr_code', $qrCode)
            ->where('is_active', true)
            ->first();
        if (! $checkpoint) throw new \RuntimeException("QR checkpoint not found: {$qrCode}");

        // Check for duplicate scan
        $dup = DB::table('checkpoint_qr_scans')
            ->where('trip_id', $tripId)
            ->where('checkpoint_id', $checkpoint->id)
            ->first();
        if ($dup) return ['status' => 'duplicate_scan', 'message' => 'Checkpoint already scanned.'];

        $scanId = DB::table('checkpoint_qr_scans')->insertGetId([
            'trip_id' => $tripId,
            'checkpoint_id' => $checkpoint->id,
            'truck_id' => $trip->truck_id,
            'scanned_by' => $userId,
            'status' => 'on_time',
            'expected_time' => $checkpoint->expected_arrival_time,
            'delay_minutes' => 0,
            'notes' => $p['notes'] ?? null,
            'scanned_at' => isset($p['scanned_at']) ? $p['scanned_at'] : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Update trip status
        DB::table('collection_trips')->where('id', $tripId)->update([
            'status' => 'out_for_collection',
            'updated_at' => now(),
        ]);

        return ['scan_id' => $scanId, 'checkpoint' => $checkpoint->name];
    }

    private function handleCapacityReport(array $p, ?int $userId): array
    {
        $tripId = $p['trip_id'] ?? null;
        $pct = (int) ($p['capacity_percentage'] ?? $p['capacity_pct'] ?? 0);
        if (! $tripId || ! in_array($pct, [50, 70, 100])) {
            throw new \RuntimeException('capacity_report requires trip_id and capacity_percentage (50|70|100).');
        }

        $trip = DB::table('collection_trips')->where('id', $tripId)->first();
        if (! $trip) {
            throw new \RuntimeException("Trip {$tripId} not found.");
        }

        $totalCp = DB::table('collection_checkpoints')
            ->where('barangay_id', $trip->barangay_id)
            ->where('is_active', true)
            ->count();
        $scannedCp = DB::table('checkpoint_qr_scans')
            ->where('trip_id', $tripId)
            ->count();
        $remainingCp = max(0, $totalCp - $scannedCp);

        $logId = DB::table('trip_capacity_logs')->insertGetId([
            'trip_id' => $tripId,
            'truck_id' => $trip->truck_id,
            'recorded_by' => $userId,
            'capacity_percentage' => $pct,
            'remaining_checkpoints_count' => $remainingCp,
            'notes' => $p['notes'] ?? $p['remarks'] ?? null,
            'recorded_at' => isset($p['recorded_at']) ? $p['recorded_at'] : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('collection_trips')->where('id', $tripId)->update([
            'latest_capacity_pct' => $pct,
            'is_full' => $pct >= 100,
            'updated_at' => now(),
        ]);

        return ['log_id' => $logId, 'capacity_percentage' => $pct];
    }

    private function handleIncidentReport(array $p, ?int $userId): array
    {
        $tripId = $p['trip_id'] ?? null;
        $category = $p['category'] ?? 'other';
        if (! $tripId) throw new \RuntimeException('incident_report requires trip_id.');

        $trip = DB::table('collection_trips')->where('id', $tripId)->first();
        if (! $trip) throw new \RuntimeException("Trip {$tripId} not found.");

        $validCategories = ['truck_breakdown', 'road_construction', 'flooded_street', 'driver_emergency', 'blocked_road', 'other'];
        if (! in_array($category, $validCategories)) $category = 'other';

        $incidentId = DB::table('trip_incidents')->insertGetId([
            'trip_id' => $tripId,
            'truck_id' => $trip->truck_id,
            'reported_by' => $userId,
            'category' => $category,
            'description' => $p['description'] ?? 'Reported via offline mobile queue',
            'status' => 'open',
            'reported_at' => isset($p['reported_at']) ? $p['reported_at'] : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('collection_trips')->where('id', $tripId)->update([
            'status' => 'exception',
            'updated_at' => now(),
        ]);

        return ['incident_id' => $incidentId, 'category' => $category];
    }

    private function handleRejectionAudit(array $p, ?int $userId): array
    {
        $tripId = $p['trip_id'] ?? null;
        $rawReason = $p['rejection_reason'] ?? 'other';
        if (! $tripId) throw new \RuntimeException('rejection_audit requires trip_id.');

        $labelMap = [
            'mixed_waste' => 'Mixed Waste',
            'hazardous_waste' => 'Hazardous Waste',
            'improper_segregation' => 'Improper Segregation',
            'oversized_items' => 'Oversized / Bulky Items',
            'other' => 'Other Violation',
        ];
        $validReasons = ['mixed_waste', 'hazardous_waste', 'improper_segregation', 'other'];
        $reason = in_array($rawReason, $validReasons) ? $rawReason : 'other';

        $trip = DB::table('collection_trips')->where('id', $tripId)->first();
        if (! $trip) throw new \RuntimeException("Trip {$tripId} not found.");

        $checkpointScanId = $p['checkpoint_scan_id'] ?? null;
        if (! $checkpointScanId && ! empty($p['checkpoint_id'])) {
            $checkpointScanId = DB::table('checkpoint_qr_scans')
                ->where('trip_id', $tripId)
                ->where('checkpoint_id', $p['checkpoint_id'])
                ->value('id');
        }

        $rejId = DB::table('collection_rejection_audits')->insertGetId([
            'trip_id' => $tripId,
            'checkpoint_scan_id' => $checkpointScanId,
            'barangay_id' => $trip->barangay_id,
            'rejection_reason' => $reason,
            'rejection_label' => $labelMap[$rawReason] ?? ucwords(str_replace('_', ' ', $rawReason)),
            'description' => $p['description'] ?? null,
            'reported_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['rejection_id' => $rejId, 'reason' => $reason];
    }

    private function handleScanTruckQr(array $p, ?int $userId): array
    {
        $tripId = $p['trip_id'] ?? null;
        $qrCode = $p['qr_code'] ?? null;
        if (! $tripId || ! $qrCode) {
            throw new \RuntimeException('scan_truck_qr requires trip_id and qr_code.');
        }

        $trip = DB::table('collection_trips')->where('id', $tripId)->first();
        if (! $trip) throw new \RuntimeException("Trip {$tripId} not found.");

        $truck = DB::table('trucks')->where('qr_code', $qrCode)->first();
        if (! $truck) throw new \RuntimeException("No truck found with QR: {$qrCode}");

        if ($truck->id !== $trip->truck_id) {
            throw new \RuntimeException("QR code does not match the assigned truck for this trip.");
        }

        DB::table('collection_trips')->where('id', $tripId)->update([
            'status' => 'in_transit',
            'dispatched_at' => now(),
            'started_at' => now(),
            'updated_at' => now(),
        ]);

        return ['truck_id' => $truck->id, 'truck_number' => $truck->truck_number, 'status' => 'in_transit'];
    }
}
