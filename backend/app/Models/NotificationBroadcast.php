<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationBroadcast extends Model
{
    use HasFactory;

    protected $table = 'notification_broadcasts';

    protected $fillable = [
        'sender_id',
        'type',
        'title',
        'message',
        'target_role',
        'barangay_id',
        'extra_data',
        'devices_targeted',
        'users_notified',
    ];

    protected $casts = [
        'extra_data' => 'array',
        'devices_targeted' => 'integer',
        'users_notified' => 'integer',
        'barangay_id' => 'integer',
    ];

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
