<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionTrip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class CollectionRejectionController extends Controller
{
    /**
     * GET /api/dss/trips/{id}/rejections
     * List all rejection audits for a trip.
     */
    public function index(Request $request, $id)
    {
        $trip = CollectionTrip::with('barangay')->find($id);
        if (! $trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $rejections = DB::table('collection_rejection_audits as r')
            ->leftJoin('barangays as b', 'r.barangay_id', '=', 'b.id')
            ->leftJoin('users as u', 'r.reported_by', '=', 'u.id')
            ->leftJoin('checkpoint_qr_scans as s', 'r.checkpoint_scan_id', '=', 's.id')
            ->leftJoin('collection_checkpoints as cp', 's.checkpoint_id', '=', 'cp.id')
            ->where('r.trip_id', $id)
            ->orderBy('r.created_at', 'desc')
            ->select([
                'r.id',
                'r.rejection_reason',
                'r.rejection_label',
                'r.description',
                'r.photo_path',
                'r.created_at',
                'b.name as barangay_name',
                'u.name as reported_by_name',
                'cp.qr_code as checkpoint_qr',
                'cp.name as checkpoint_name',
            ])
            ->get();

        return response()->json([
            'success' => true,
            'trip_code' => $trip->trip_code,
            'rejections' => $rejections,
            'total' => $rejections->count(),
        ]);
    }

    /**
     * POST /api/dss/trips/{id}/rejections
     * Record a waste rejection audit at a checkpoint.
     */
    public function store(Request $request, $id)
    {
        $trip = CollectionTrip::find($id);
        if (! $trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        if (! in_array($trip->status, ['in_transit', 'out_for_collection', 'in_progress', 'exception'])) {
            return response()->json([
                'success' => false,
                'message' => 'Rejections can only be recorded during an active collection trip.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'rejection_reason' => 'required|in:mixed_waste,hazardous_waste,improper_segregation,oversized_items,other',
            'description' => 'nullable|string|max:1000',
            'checkpoint_scan_id' => 'nullable|integer|exists:checkpoint_qr_scans,id',
            'checkpoint_id' => 'nullable|integer|exists:collection_checkpoints,id',
            'photo' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('rejection-audits', 'public');
        }

        $labelMap = [
            'mixed_waste' => 'Mixed Waste',
            'hazardous_waste' => 'Hazardous Waste',
            'improper_segregation' => 'Improper Segregation',
            'oversized_items' => 'Oversized / Bulky Items',
            'other' => 'Other Violation',
        ];

        $rawReason = $request->input('rejection_reason');
        $dbReason = in_array($rawReason, ['mixed_waste', 'hazardous_waste', 'improper_segregation', 'other'], true)
            ? $rawReason
            : 'other';

        $checkpointScanId = $request->input('checkpoint_scan_id');
        if (! $checkpointScanId && $request->filled('checkpoint_id')) {
            $checkpointScanId = DB::table('checkpoint_qr_scans')
                ->where('trip_id', $trip->id)
                ->where('checkpoint_id', $request->input('checkpoint_id'))
                ->value('id');
        }

        $rejection = DB::transaction(function () use ($request, $trip, $photoPath, $labelMap, $rawReason, $dbReason, $checkpointScanId) {
            $data = [
                'trip_id' => $trip->id,
                'barangay_id' => $trip->barangay_id,
                'rejection_reason' => $dbReason,
                'rejection_label' => $labelMap[$rawReason] ?? 'Unknown',
                'description' => $request->input('description'),
                'checkpoint_scan_id' => $checkpointScanId,
                'photo_path' => $photoPath,
                'reported_by' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $id = DB::table('collection_rejection_audits')->insertGetId($data);

            try {
                ActivityLog::record(
                    'rejection.recorded',
                    "Rejection recorded for trip {$trip->trip_code}: " . ($labelMap[$request->input('rejection_reason')] ?? 'Unknown'),
                    ['trip_id' => $trip->id, 'rejection_id' => $id]
                );
            } catch (\Throwable) {}

            return array_merge($data, ['id' => $id]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Rejection audit recorded successfully.',
            'rejection' => $rejection,
        ], 201);
    }
}
