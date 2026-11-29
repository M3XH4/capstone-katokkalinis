<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionCheckpoint;
use App\Models\RoadClosure;
use App\Services\DssNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DssRoadClosureController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = RoadClosure::with(['barangay:id,name', 'checkpoint:id,name,purok', 'reporter:id,name']);

        if ($user && $user->isBarangayAdmin() && $user->barangay_id) {
            $query->where('barangay_id', $user->barangay_id);
        } elseif ($request->filled('barangay_id')) {
            $query->where('barangay_id', $request->barangay_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $closures = $query->latest()->get();

        return response()->json([
            'success' => true,
            'count' => $closures->count(),
            'road_closures' => $closures,
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'barangay_id' => 'required|exists:barangays,id',
            'checkpoint_id' => 'nullable|exists:collection_checkpoints,id',
            'title' => 'required|string|max:200',
            'closure_type' => 'required|in:road_construction,temporary_closure,flood_prone,inaccessible_point,other',
            'description' => 'nullable|string',
            'alternative_route_notes' => 'nullable|string',
            'perimeter_dropoff_point' => 'nullable|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        // Barangay Admin can only register closures for their assigned barangay
        if ($user && $user->isBarangayAdmin() && $user->barangay_id && (int)$request->barangay_id !== (int)$user->barangay_id) {
            return response()->json(['success' => false, 'message' => 'Forbidden. You can only manage closures in your assigned barangay.'], 403);
        }

        $closure = RoadClosure::create([
            'barangay_id' => $request->barangay_id,
            'checkpoint_id' => $request->checkpoint_id,
            'title' => $request->title,
            'closure_type' => $request->closure_type,
            'description' => $request->description,
            'alternative_route_notes' => $request->alternative_route_notes,
            'perimeter_dropoff_point' => $request->perimeter_dropoff_point,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'status' => 'active',
            'reported_by' => $user?->id,
        ]);

        if ($closure->checkpoint_id) {
            CollectionCheckpoint::where('id', $closure->checkpoint_id)->update(['is_accessible' => false]);
        }

        ActivityLog::record('road_closure.created', "Registered road closure: {$closure->title}.", $closure);

        DssNotificationService::notifyClenro(
            "Road Closure Alert: {$closure->title}",
            "Active {$closure->closure_type} reported. Review route impact before dispatch.",
            'advisory',
            ['road_closure_id' => $closure->id, 'barangay_id' => $closure->barangay_id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Road closure registered.',
            'road_closure' => $closure->load(['barangay:id,name', 'checkpoint:id,name,purok']),
        ], 201);
    }

    public function resolve(Request $request, $id)
    {
        $user = $request->user();
        $closure = RoadClosure::find($id);
        if (!$closure) {
            return response()->json(['success' => false, 'message' => 'Road closure not found.'], 404);
        }

        if ($user && $user->isBarangayAdmin() && $user->barangay_id && (int)$closure->barangay_id !== (int)$user->barangay_id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $closure->update(['status' => 'resolved', 'end_date' => $closure->end_date ?? now()->toDateString()]);

        if ($closure->checkpoint_id) {
            CollectionCheckpoint::where('id', $closure->checkpoint_id)->update(['is_accessible' => true]);
        }

        ActivityLog::record('road_closure.resolved', "Resolved road closure: {$closure->title}.", $closure);

        return response()->json([
            'success' => true,
            'message' => 'Road closure marked as resolved.',
            'road_closure' => $closure,
        ]);
    }
}
