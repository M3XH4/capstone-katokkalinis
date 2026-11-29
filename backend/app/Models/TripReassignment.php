<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripReassignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'original_trip_id',
        'original_truck_id',
        'backup_truck_id',
        'backup_driver_id',
        'trigger_type',
        'reason',
        'remaining_checkpoint_ids',
        'perimeter_dropoff_point',
        'new_expected_time',
        'status',
        'requested_by',
        'approved_by',
        'approved_at',
        'notes',
    ];

    protected $casts = [
        'remaining_checkpoint_ids' => 'array',
        'approved_at' => 'datetime',
    ];

    public function originalTrip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'original_trip_id');
    }

    public function originalTruck(): BelongsTo
    {
        return $this->belongsTo(Truck::class, 'original_truck_id');
    }

    public function backupTruck(): BelongsTo
    {
        return $this->belongsTo(Truck::class, 'backup_truck_id');
    }

    public function backupDriver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'backup_driver_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
