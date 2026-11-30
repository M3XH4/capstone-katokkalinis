<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class NotificationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL USER NOTIFICATIONS
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $limit = min(50, max(1, (int) $request->query('limit', 30)));
        $notifications = Notification::where('user_id', $user->id)
            ->latest('id')
            ->take($limit)
            ->get(['id', 'user_id', 'title', 'message', 'type', 'is_read', 'created_at']);

        return response()->json([
            'success' => true,
            'message' => 'Notifications retrieved successfully.',
            'notifications' => $notifications,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GET LATEST BROADCAST & NOTIFICATION FOR REAL-TIME MOBILE SYNC
    |--------------------------------------------------------------------------
    */
    public function latest(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $broadcast = PushNotificationService::getLatestBroadcast();
        $latestDbNotif = Notification::where('user_id', $user->id)->latest()->first();
        $unreadCount = Notification::where('user_id', $user->id)->where('is_read', false)->count();

        return response()->json([
            'success' => true,
            'latest_broadcast' => $broadcast,
            'latest_notification' => $latestDbNotif,
            'unread_count' => $unreadCount,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MARK NOTIFICATION AS READ
    |--------------------------------------------------------------------------
    */
    public function markAsRead(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $notification = Notification::where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found.',
            ], 404);
        }

        $notification->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read.',
            'notification' => $notification,
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $updated = Notification::where('user_id', $user->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read.',
            'updated_count' => $updated,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MARK NOTIFICATION AS UNREAD
    |--------------------------------------------------------------------------
    */
    public function markAsUnread(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $notification = Notification::where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found.',
            ], 404);
        }

        $notification->is_read = false;
        $notification->save();

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as unread.',
            'notification' => $notification,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | TOGGLE NOTIFICATION READ / UNREAD
    |--------------------------------------------------------------------------
    */
    public function toggleRead(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $notification = Notification::where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found.',
            ], 404);
        }

        $notification->is_read = !$notification->is_read;
        $notification->save();

        return response()->json([
            'success' => true,
            'message' => 'Notification status toggled.',
            'is_read' => (bool)$notification->is_read,
            'notification' => $notification,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | TRIGGER DAY-OF-PICKUP SCHEDULE CHECK & BROADCAST
    |--------------------------------------------------------------------------
    */
    public function checkScheduledPickups(Request $request)
    {
        $date = $request->input('date');
        $result = \App\Services\ScheduledPickupNotificationService::checkAndNotify($date);

        return response()->json($result);
    }

    /*
    |--------------------------------------------------------------------------
    | REGISTER DEVICE PUSH TOKEN
    |--------------------------------------------------------------------------
    */
    public function registerToken(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'token' => 'required|string|max:255',
            'role' => 'nullable|string|max:50',
            'barangay_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid device token registration payload.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $role = $user->roles()->first()?->name ?? 'resident';
        $barangayId = $user->barangay_id ?? $request->input('barangay_id');

        PushNotificationService::registerToken($user->id, $request->token, $role, $barangayId);

        return response()->json([
            'success' => true,
            'message' => 'Device push token registered successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | REMOVE DEVICE PUSH TOKEN (LOGOUT)
    |--------------------------------------------------------------------------
    */
    public function removeToken(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $token = $request->input('token');
        PushNotificationService::removeToken($user->id, $token);

        return response()->json([
            'success' => true,
            'message' => 'Device push token removed successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | BROADCAST PUSH NOTIFICATION (Super Admin / Admin)
    |--------------------------------------------------------------------------
    | Matches approved scope: collection schedules, sanitation advisories,
    | inspection notices, and city announcements. Targetable by role & barangay.
    */
    public function broadcast(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'type' => 'required|in:schedule,advisory,inspection,announcement,report_update,feedback_update',
            'title' => 'required|string|max:150',
            'message' => 'required|string|max:500',
            'role' => 'nullable|string',
            'barangay_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error for broadcast announcement.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = [];
        if ($request->filled('role')) {
            $filters['role'] = $request->role;
        }
        if ($request->filled('barangay_id')) {
            $filters['barangay_id'] = (int)$request->barangay_id;
        }

        $result = PushNotificationService::broadcast(
            $request->type,
            $request->title,
            $request->message,
            $filters
        );

        return response()->json($result);
    }
}
