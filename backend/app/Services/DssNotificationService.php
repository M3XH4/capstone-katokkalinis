<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class DssNotificationService
{
    /**
     * Send a notification to all CLENRO Super Admins.
     */
    public static function notifyClenro(string $title, string $message, string $type = 'advisory', array $data = []): void
    {
        $superAdminIds = User::whereHas('roles', fn($q) => $q->where('name', 'super_admin'))
            ->pluck('id')
            ->toArray();

        self::dispatchToUserIds($superAdminIds, $title, $message, $type, $data);
    }

    /**
     * Send a notification strictly to Barangay Admins of a specific barangay.
     */
    public static function notifyBarangayAdmins(int $barangayId, string $title, string $message, string $type = 'advisory', array $data = []): void
    {
        $adminIds = User::where('barangay_id', $barangayId)
            ->whereHas('roles', fn($q) => $q->whereIn('name', ['admin', 'barangay_admin']))
            ->pluck('id')
            ->toArray();

        self::dispatchToUserIds($adminIds, $title, $message, $type, $data);
    }

    /**
     * Send a notification strictly to Residents of a specific barangay.
     */
    public static function notifyBarangayResidents(int $barangayId, string $title, string $message, string $type = 'schedule', array $data = []): void
    {
        $residentIds = User::where('barangay_id', $barangayId)
            ->whereHas('roles', fn($q) => $q->where('name', 'resident'))
            ->pluck('id')
            ->toArray();

        self::dispatchToUserIds($residentIds, $title, $message, $type, $data);
    }

    /**
     * Send a notification to a specific user (e.g., Driver or MRF Staff).
     */
    public static function notifyUser(?int $userId, string $title, string $message, string $type = 'schedule', array $data = []): void
    {
        if (!$userId) {
            return;
        }
        self::dispatchToUserIds([$userId], $title, $message, $type, $data);
    }

    /**
     * Persist notifications in DB and trigger PushNotificationService for mobile/web sync.
     */
    private static function dispatchToUserIds(array $userIds, string $title, string $message, string $type, array $data = []): void
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (empty($userIds)) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($userIds as $uid) {
            $rows[] = [
                'user_id' => $uid,
                'title' => $title,
                'message' => $message,
                'type' => $type,
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            Notification::insert($rows);
        } catch (\Throwable $e) {
            Log::warning('DSS Notification DB insert failed: ' . $e->getMessage());
        }

        try {
            if (method_exists(PushNotificationService::class, 'sendToUsers')) {
                PushNotificationService::sendToUsers($userIds, $title, $message, $type, $data);
            }
        } catch (\Throwable $e) {
            Log::warning('DSS PushNotificationService failed: ' . $e->getMessage());
        }
    }
}
