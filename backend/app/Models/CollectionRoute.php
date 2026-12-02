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
        'destination_type',
        'expected_tonnage',
        'crew_size',
        'cycle_number',
        'parent_route_id',
        'capacity_overloaded',
        'depot_qr_verified_at',
        'disposal_qr_verified_at',
        'disposal_net_weight_tons',
        'wacs_breakdown',
        'emergency_type',
        'emergency_reported_at',
        'emergency_notes',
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
        'depot_qr_verified_at' => 'datetime',
        'disposal_qr_verified_at' => 'datetime',
        'emergency_reported_at' => 'datetime',
        'reschedule_count' => 'integer',
        'crew_size' => 'integer',
        'cycle_number' => 'integer',
        'is_manual_override' => 'boolean',
        'capacity_overloaded' => 'boolean',
        'collection_stops' => 'array',
        'wacs_breakdown' => 'array',
        'expected_tonnage' => 'float',
        'disposal_net_weight_tons' => 'float',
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
