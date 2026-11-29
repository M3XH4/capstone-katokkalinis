<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripCapacityLog extends Model
{
    use HasFactory;

    // Strict capacity choices: 50%, 70%, 100% ONLY (never 25%)
    public const ALLOWED_CAPACITIES = [50, 70, 100];

    protected $fillable = [
        'trip_id',
        'truck_id',
        'recorded_by',
        'capacity_percentage',
        'remaining_checkpoints_count',
        'notes',
        'recorded_at',
    ];

    protected $casts = [
        'capacity_percentage' => 'integer',
        'remaining_checkpoints_count' => 'integer',
        'recorded_at' => 'datetime',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
