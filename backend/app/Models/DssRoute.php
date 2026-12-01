<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DssRoute extends Model
{
    use HasFactory;

    protected $table = 'dss_routes';

    protected $fillable = [
        'route_number',
        'route_code',
        'name',
        'sector',
        'assigned_truck_id',
        'default_truck_code',
        'estimated_duration_minutes',
        'schedule_days',
        'schedule_time',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'route_number' => 'integer',
        'assigned_truck_id' => 'integer',
        'estimated_duration_minutes' => 'integer',
        'is_active' => 'boolean',
    ];

    public function assignedTruck(): BelongsTo
    {
        return $this->belongsTo(Truck::class, 'assigned_truck_id');
    }

    public function barangays(): HasMany
    {
        return $this->hasMany(Barangay::class, 'dss_route_id')
            ->orderBy('stop_order')
            ->orderBy('id');
    }

    public function checkpoints(): HasMany
    {
        return $this->hasMany(CollectionCheckpoint::class, 'dss_route_id')
            ->orderBy('sequence_order');
    }
}
