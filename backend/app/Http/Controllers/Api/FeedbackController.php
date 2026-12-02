<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class FeedbackController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL FEEDBACK
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $user = $request->user();
        $isStaff = $user->roles()->whereIn('name', ['super_admin', 'admin', 'barangay_admin'])->exists();

        $query = Feedback::with('resident:id,name,email')->latest();

        if (!$isStaff) {
            $query->where('resident_id', $user->id);
        }

        $feedbacks = $query->get();

        return response()->json([
            'success' => true,
            'message' => 'Feedbacks retrieved successfully.',
            'feedbacks' => $feedbacks,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SUBMIT FEEDBACK
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'content' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide valid feedback content.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $recentDup = Feedback::where('resident_id', $request->user()->id)
            ->where('content', $request->content)
            ->where('created_at', '>=', now()->subSeconds(60))
            ->first();

        if ($recentDup) {
            return response()->json([
                'success' => false,
                'message' => 'Duplicate feedback submission detected.',
                'feedback' => $recentDup,
            ], 409);
        }

        $feedback = Feedback::create([
            'resident_id' => $request->user()->id,
            'content' => $request->content,
            'status' => 'new',
        ]);

        $feedback->load('resident:id,name,email');

        ActivityLog::record(
            'feedback.created',
            "Resident {$request->user()->name} submitted feedback.",
            $feedback
        );

        return response()->json([
            'success' => true,
            'message' => 'Feedback submitted successfully.',
            'feedback' => $feedback,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | ADMIN / BARANGAY RESPONSE TO RESIDENT FEEDBACK
    |--------------------------------------------------------------------------
    */
    public function respond(Request $request, $id)
    {
        $user = $request->user();
        $isStaff = $user && $user->roles()->whereIn('name', ['super_admin', 'admin', 'barangay_admin'])->exists();
        if (!$isStaff) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only administrators may respond to resident feedback.',
            ], 403);
        }

        $feedback = Feedback::find($id);
        if (!$feedback) {
            return response()->json([
                'success' => false,
                'message' => 'Feedback not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'sometimes|in:new,reviewed,resolved,archived',
            'admin_response' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Invalid feedback response payload.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $feedback->admin_response = $request->input('admin_response');
        $feedback->status = $request->input('status', 'reviewed');
        $feedback->responded_by = $user->id;
        $feedback->responded_at = now();
        $feedback->save();

        $feedback->load('resident:id,name,email');

        ActivityLog::record(
            'feedback.responded',
            "Responded to resident feedback #{$feedback->id}.",
            $feedback
        );

        return response()->json([
            'success' => true,
            'message' => 'Feedback response saved successfully.',
            'feedback' => $feedback,
        ]);
    }
}
