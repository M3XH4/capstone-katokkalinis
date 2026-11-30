<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionRoute extends Model
{
    use HasFactory;

    protected $fillable = [
        'route_name',
        'truck_id',
        'assigned_personnel_id',
        'original_driver_id',
        'substitute_reason',
        'barangay_id',
        'start_location',
        'end_location',
        'collection_stops',
        'distance_km',
        'stop_duration_minutes',
        'estimated_duration_minutes',
        'estimated_duration',
        'collection_date',
        'start_time',
        'shift',
        'end_time',
        'estimated_arrival_time',
        'status',
        'rescheduled_from_date',
        'rescheduled_from_time',
        'reschedule_reason',
        'rescheduled_at',
        'reschedule_count',
        'is_manual_override',
        'override_reason',
        'notes',
    ];

    protected $casts = [
        'collection_date' => 'date:Y-m-d',
        'rescheduled_from_date' => 'date:Y-m-d',
        'rescheduled_at' => 'datetime',
        'reschedule_count' => 'integer',
        'is_manual_override' => 'boolean',
        'collection_stops' => 'array',
        'distance_km' => 'float',
        'stop_duration_minutes' => 'integer',
        'estimated_duration_minutes' => 'integer',
    ];

    public function originalDriver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_driver_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function assignedPersonnel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_personnel_id');
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(CollectionRouteStop::class, 'collection_route_id')
            ->orderBy('stop_order');
    }
}
