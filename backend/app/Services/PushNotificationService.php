<?php

namespace App\Services;

use App\Jobs\DispatchExpoPushNotification;
use App\Models\ActivityLog;
use App\Models\DeviceToken;
use App\Models\Notification;
use App\Models\NotificationBroadcast;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PushNotificationService
{
    const STORAGE_FILE = 'device_tokens.json';

    // Approved notification types strictly matching approved scope
    const ALLOWED_TYPES = [
        'schedule' => 'Collection Schedule',
        'advisory' => 'Sanitation Advisory',
        'inspection' => 'Inspection Notice',
        'announcement' => 'City Announcement',
        'report_update' => 'Report Status Update',
        'feedback_update' => 'Feedback Response',
    ];

    /**
     * Get all active tokens from the database.
     */
    public static function getAllTokens(): array
    {
        try {
            if (Schema::hasTable('device_tokens')) {
                return DeviceToken::all()->map(function ($dt) {
                    return [
                        'user_id' => $dt->user_id,
                        'token' => $dt->token,
                        'role' => $dt->role,
                        'barangay_id' => $dt->barangay_id,
                        'platform' => $dt->platform,
                        'updated_at' => $dt->updated_at?->toIso8601String(),
                    ];
                })->toArray();
            }
        } catch (\Throwable $e) {
            Log::warning('DeviceToken DB query failed: ' . $e->getMessage());
        }

        return [];
    }

    /**
     * Register or update a device token for a user.
     */
    public static function registerToken(int $userId, string $token, ?string $role = null, ?int $barangayId = null, ?string $platform = null): void
    {
        try {
            if (Schema::hasTable('device_tokens')) {
                DeviceToken::updateOrCreate(
                    ['token' => $token],
                    [
                        'user_id' => $userId,
                        'role' => $role ?: 'resident',
                        'barangay_id' => $barangayId,
                        'platform' => $platform,
                        'last_seen_at' => now(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning('DeviceToken DB register failed: ' . $e->getMessage());
        }
    }

    /**
     * Remove a device token (e.g., on user logout).
     */
    public static function removeToken(int $userId, ?string $token = null): void
    {
        try {
            if (Schema::hasTable('device_tokens')) {
                $q = DeviceToken::where('user_id', $userId);
                if ($token) {
                    $q->where('token', $token);
                }
                $q->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('DeviceToken DB removal failed: ' . $e->getMessage());
        }
    }

    /**
     * Send direct push notifications through the official Expo Push Notification service.
     */
    public static function sendExpoPush(array $pushTokens, string $title, string $message, string $type, array $data = []): array
    {
        if (empty($pushTokens)) {
            return ['sent' => 0, 'tickets' => []];
        }

        // Deep linking route target based on notification type
        $screenRoute = match ($type) {
            'schedule' => '/schedule',
            'advisory' => '/notifications',
            'inspection' => '/inspector/scan',
            'announcement' => '/notifications',
            'report_update' => '/report',
            default => '/notifications',
        };

        $messages = [];
        foreach ($pushTokens as $token) {
            if (!is_string($token) || str_contains($token, '[local-')) {
                continue;
            }
            if (!str_starts_with($token, 'ExponentPushToken[') && !str_starts_with($token, 'ExpoPushToken[')) {
                continue;
            }

            $messages[] = [
                'to' => $token,
                'sound' => 'default',
                'title' => $title,
                'body' => $message,
                'data' => array_merge($data, [
                    'type' => $type,
                    'target_screen' => $screenRoute,
                ]),
                'channelId' => 'katokkalinis-alerts',
                'priority' => 'high',
            ];
        }

        if (empty($messages) || app()->runningUnitTests()) {
            return ['sent' => 0, 'message' => 'No deliverable Expo push tokens found.'];
        }

        try {
            $http = Http::timeout(8)->withHeaders([
                'Accept' => 'application/json',
                'Accept-Encoding' => 'gzip, deflate',
                'Content-Type' => 'application/json',
            ]);
            if (app()->environment('local') && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
                $http = $http->withOptions(['verify' => false]);
            }
            $response = $http->post('https://exp.host/--/api/v2/push/send', $messages);

            $result = $response->json();
            return [
                'sent' => count($messages),
                'response' => $result,
            ];
        } catch (\Throwable $e) {
            Log::error('Expo Push Send Failed: ' . $e->getMessage());
            return [
                'sent' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Broadcast a targeted notification by role and/or barangay.
     */
    public static function broadcast(
        string $type,
        string $title,
        string $message,
        array $filters = [],
        array $extraData = []
    ): array {
        // Enforce approved scope
        if (!array_key_exists($type, self::ALLOWED_TYPES)) {
            throw new \InvalidArgumentException("Invalid notification type. Must be one of: " . implode(', ', array_keys(self::ALLOWED_TYPES)));
        }

        $allRegistered = self::getAllTokens();
        $targetTokens = [];
        $targetedUserIds = [];

        foreach ($allRegistered as $entry) {
            if (!empty($filters['role']) && ($entry['role'] ?? '') !== $filters['role']) {
                continue;
            }
            if (!empty($filters['barangay_id']) && (int)($entry['barangay_id'] ?? 0) !== (int)$filters['barangay_id']) {
                continue;
            }

            if (!empty($entry['token'])) {
                $targetTokens[] = $entry['token'];
            }
            if (!empty($entry['user_id'])) {
                $targetedUserIds[] = (int)$entry['user_id'];
            }
        }

        // Find matching users from database as well as registered device tokens
        $userQuery = User::query();
        if (!empty($filters['role'])) {
            $userQuery->whereHas('roles', function ($q) use ($filters) {
                $q->where('name', $filters['role']);
            });
        }
        if (!empty($filters['barangay_id'])) {
            $bId = (int)$filters['barangay_id'];
            $barangay = \App\Models\Barangay::find($bId);
            $bName = $barangay ? $barangay->name : "Barangay {$bId}";
            $userQuery->where(function ($q) use ($bId, $bName) {
                $q->where('barangay_id', $bId)
                  ->orWhere('address', 'like', "%{$bName}%");
            });
        }
        $dbUserIds = $userQuery->pluck('id')->toArray();
        $targetedUserIds = array_unique(array_merge($targetedUserIds, $dbUserIds));

        // Fallback ONLY for citywide (non-barangay-filtered) broadcasts when 0 users matched
        if (empty($targetedUserIds) && empty($filters['barangay_id'])) {
            $defaultRole = $filters['role'] ?? 'resident';
            $targetedUserIds = User::whereHas('roles', function ($q) use ($defaultRole) {
                $q->where('name', $defaultRole);
            })->pluck('id')->toArray();
        }

        $targetedUserIds = array_values(array_unique(array_map('intval', $targetedUserIds)));

        // Validate against existing users to prevent FK violations from stale device_tokens.json entries
        if (!empty($targetedUserIds)) {
            $targetedUserIds = User::whereIn('id', $targetedUserIds)->pluck('id')->all();
        }

        // Also create in-app notification records for targeted users
        foreach ($targetedUserIds as $uid) {
            try {
                Notification::create([
                    'user_id' => $uid,
                    'title' => $title,
                    'message' => $message,
                    'type' => $type,
                    'is_read' => false,
                ]);
            } catch (\Throwable $e) {
                // In case DB is temporarily offline, log and continue
                Log::warning("Could not persist notification in DB for user #{$uid}: " . $e->getMessage());
            }
        }

        // Persist broadcast record in database if table exists
        try {
            if (Schema::hasTable('notification_broadcasts')) {
                NotificationBroadcast::create([
                    'sender_id' => auth()->id(),
                    'type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'target_role' => $filters['role'] ?? null,
                    'barangay_id' => $filters['barangay_id'] ?? null,
                    'extra_data' => $extraData,
                    'devices_targeted' => count($targetTokens),
                    'users_notified' => count($targetedUserIds),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not record NotificationBroadcast: ' . $e->getMessage());
        }

        $broadcastPayload = [
            'id' => (int)(microtime(true) * 1000),
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'role' => $filters['role'] ?? 'all',
            'barangay_id' => $filters['barangay_id'] ?? null,
            'created_at' => now()->toIso8601String(),
            'extra_data' => $extraData,
        ];

        // Send real push notifications via queued job and direct delivery
        $pushResult = ['sent' => 0];
        if (!empty($targetTokens)) {
            try {
                DispatchExpoPushNotification::dispatch($targetTokens, $title, $message, $type, $extraData);
                $pushResult = ['queued' => true, 'count' => count($targetTokens)];
            } catch (\Throwable) {
                $pushResult = self::sendExpoPush($targetTokens, $title, $message, $type, $extraData);
            }
        }

        ActivityLog::record(
            'notification.broadcast',
            "Broadcasted {$type} push notification: '{$title}' to " . count($targetTokens) . " devices."
        );

        return [
            'success' => true,
            'type' => $type,
            'title' => $title,
            'devices_targeted' => count($targetTokens),
            'users_notified' => count($targetedUserIds),
            'broadcast' => $broadcastPayload,
            'push_delivery' => $pushResult,
        ];
    }

    /**
     * Retrieve the latest active broadcast payload.
     */
    public static function getLatestBroadcast(): ?array
    {
        try {
            if (Storage::disk('local')->exists('latest_broadcast.json')) {
                $raw = Storage::disk('local')->get('latest_broadcast.json');
                $decoded = json_decode($raw, true);
                return is_array($decoded) ? $decoded : null;
            }
        } catch (\Throwable $e) {
            Log::warning('Error reading latest broadcast file: ' . $e->getMessage());
        }
        return null;
    }
}
