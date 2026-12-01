<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CollectionTrip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CrewController extends Controller
{
    /**
     * GET /api/dss/trips/{id}/crew
     * List crew members assigned to a trip.
     */
    public function index(Request $request, $id)
    {
        $trip = CollectionTrip::find($id);
        if (! $trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $crew = DB::table('crew_assignments as ca')
            ->join('users as u', 'ca.user_id', '=', 'u.id')
            ->leftJoin('users as ab', 'ca.assigned_by', '=', 'ab.id')
            ->where('ca.trip_id', $id)
            ->where('ca.status', '!=', 'removed')
            ->select([
                'ca.id',
                'ca.user_id',
                'u.name',
                'u.email',
                'ca.role',
                'ca.status',
                'ca.created_at as assigned_at',
                'ab.name as assigned_by_name',
            ])
            ->orderBy('ca.created_at')
            ->get();

        return response()->json([
            'success' => true,
            'trip_code' => $trip->trip_code,
            'crew' => $crew,
            'count' => $crew->count(),
        ]);
    }

    /**
     * POST /api/dss/trips/{id}/crew
     * Assign a user as crew to a trip.
     */
    public function store(Request $request, $id)
    {
        $trip = CollectionTrip::find($id);
        if (! $trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'role' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $userId = (int) $request->input('user_id');

        // Cannot assign the driver as crew
        if ($trip->driver_id && $trip->driver_id === $userId) {
            return response()->json([
                'success' => false,
                'message' => 'The assigned driver cannot also be a crew member.',
            ], 422);
        }

        // Check if already assigned (active) to another trip today
        $conflictingTrip = DB::table('crew_assignments as ca')
            ->join('collection_trips as ct', 'ca.trip_id', '=', 'ct.id')
            ->where('ca.user_id', $userId)
            ->where('ca.trip_id', '!=', $id)
            ->whereIn('ca.status', ['assigned', 'active'])
            ->whereIn('ct.status', ['pending', 'in_transit', 'out_for_collection', 'ongoing'])
            ->where('ct.collection_date', $trip->collection_date)
            ->first();

        if ($conflictingTrip) {
            return response()->json([
                'success' => false,
                'message' => 'This crew member is already assigned to another active trip today.',
            ], 422);
        }

        // Check already in this trip
        $existing = DB::table('crew_assignments')
            ->where('trip_id', $id)
            ->where('user_id', $userId)
            ->first();

        if ($existing) {
            if ($existing->status === 'removed') {
                // Reactivate
                DB::table('crew_assignments')
                    ->where('id', $existing->id)
                    ->update(['status' => 'assigned', 'updated_at' => now()]);
                return response()->json(['success' => true, 'message' => 'Crew member re-assigned.']);
            }
            return response()->json(['success' => false, 'message' => 'Crew member already assigned to this trip.'], 422);
        }

        $assignmentId = DB::table('crew_assignments')->insertGetId([
            'trip_id' => $id,
            'user_id' => $userId,
            'role' => $request->input('role', 'crew'),
            'assigned_by' => auth()->id(),
            'status' => 'assigned',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Update crew_count on trip
        DB::table('collection_trips')
            ->where('id', $id)
            ->increment('crew_count');

        try {
            $user = DB::table('users')->where('id', $userId)->value('name');
            ActivityLog::record('crew.assigned', "Crew member {$user} assigned to trip {$trip->trip_code}.", ['trip_id' => $id, 'user_id' => $userId]);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => 'Crew member assigned successfully.',
            'assignment_id' => $assignmentId,
        ], 201);
    }

    /**
     * DELETE /api/dss/trips/{id}/crew/{userId}
     * Remove a crew member from a trip.
     */
    public function destroy(Request $request, $id, $userId)
    {
        $assignment = DB::table('crew_assignments')
            ->where('trip_id', $id)
            ->where('user_id', $userId)
            ->first();

        if (! $assignment) {
            return response()->json(['success' => false, 'message' => 'Crew member not found in this trip.'], 404);
        }

        DB::table('crew_assignments')
            ->where('id', $assignment->id)
            ->update(['status' => 'removed', 'updated_at' => now()]);

        // Decrement crew_count
        DB::table('collection_trips')
            ->where('id', $id)
            ->where('crew_count', '>', 0)
            ->decrement('crew_count');

        return response()->json(['success' => true, 'message' => 'Crew member removed from trip.']);
    }
}
