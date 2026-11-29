<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionCheckpoint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DssCheckpointController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = CollectionCheckpoint::with('barangay:id,name');

        if ($user && $user->isBarangayAdmin() && $user->barangay_id) {
            $query->where('barangay_id', $user->barangay_id);
        } elseif ($request->filled('barangay_id')) {
            $query->where('barangay_id', $request->barangay_id);
        }

        if ($request->boolean('active_only', true)) {
            $query->where('is_active', true);
        }

        $checkpoints = $query->orderBy('barangay_id')->orderBy('sequence_order')->get();

        return response()->json([
            'success' => true,
            'count' => $checkpoints->count(),
            'checkpoints' => $checkpoints,
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'barangay_id' => 'required|exists:barangays,id',
            'name' => 'required|string|max:150',
            'purok' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255',
            'sequence_order' => 'nullable|integer|min:1',
            'expected_arrival_time' => 'nullable|date_format:H:i',
            'is_accessible' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $seq = $request->input('sequence_order')
            ?? (CollectionCheckpoint::where('barangay_id', $request->barangay_id)->max('sequence_order') + 1);

        $checkpoint = CollectionCheckpoint::create([
            'barangay_id' => $request->barangay_id,
            'name' => $request->name,
            'purok' => $request->purok,
            'address' => $request->address,
            'sequence_order' => $seq,
            'expected_arrival_time' => $request->expected_arrival_time ? $request->expected_arrival_time . ':00' : null,
            'qr_code' => CollectionCheckpoint::generateQrCode((int)$request->barangay_id, (int)$seq),
            'is_accessible' => $request->boolean('is_accessible', true),
            'is_active' => true,
        ]);

        ActivityLog::record('checkpoint.created', "Created checkpoint {$checkpoint->name} ({$checkpoint->qr_code}).", $checkpoint);

        return response()->json([
            'success' => true,
            'message' => 'Collection checkpoint created.',
            'checkpoint' => $checkpoint->load('barangay:id,name'),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $checkpoint = CollectionCheckpoint::find($id);
        if (!$checkpoint) {
            return response()->json(['success' => false, 'message' => 'Checkpoint not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:150',
            'purok' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255',
            'sequence_order' => 'nullable|integer|min:1',
            'expected_arrival_time' => 'nullable|date_format:H:i',
            'is_accessible' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        $data = $request->only(['name', 'purok', 'address', 'sequence_order', 'is_accessible', 'is_active']);
        if ($request->filled('expected_arrival_time')) {
            $data['expected_arrival_time'] = $request->expected_arrival_time . ':00';
        }

        $checkpoint->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Checkpoint updated.',
            'checkpoint' => $checkpoint->load('barangay:id,name'),
        ]);
    }

    public function regenerateQr($id)
    {
        $checkpoint = CollectionCheckpoint::find($id);
        if (!$checkpoint) {
            return response()->json(['success' => false, 'message' => 'Checkpoint not found.'], 404);
        }

        $checkpoint->qr_code = CollectionCheckpoint::generateQrCode((int)$checkpoint->barangay_id, (int)$checkpoint->sequence_order);
        $checkpoint->save();

        return response()->json([
            'success' => true,
            'message' => 'Checkpoint QR regenerated.',
            'checkpoint' => $checkpoint,
        ]);
    }

    public function destroy($id)
    {
        $checkpoint = CollectionCheckpoint::find($id);
        if (!$checkpoint) {
            return response()->json(['success' => false, 'message' => 'Checkpoint not found.'], 404);
        }

        $checkpoint->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Checkpoint deactivated.',
        ]);
    }
}
