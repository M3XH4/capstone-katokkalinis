<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckpointQrScan extends Model
{
    use HasFactory;

    protected $fillable = [
        'trip_id',
        'checkpoint_id',
        'truck_id',
        'scanned_by',
        'scanned_at',
        'expected_time',
        'delay_minutes',
        'status',
        'notes',
    ];

    protected $casts = [
        'scanned_at' => 'datetime',
        'delay_minutes' => 'integer',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(CollectionCheckpoint::class, 'checkpoint_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}
