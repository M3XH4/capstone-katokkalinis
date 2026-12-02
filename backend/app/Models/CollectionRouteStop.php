<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectionRouteStop extends Model
{
    use HasFactory;

    protected $fillable = [
        'collection_route_id',
        'stop_order',
        'location_name',
        'purok',
        'zone_name',
        'duration_minutes',
        'travel_minutes',
        'estimated_time',
        'qr_verified_at',
        'collected_tons',
        'wacs_category',
    ];

    protected $casts = [
        'stop_order' => 'integer',
        'duration_minutes' => 'integer',
        'travel_minutes' => 'integer',
        'qr_verified_at' => 'datetime',
        'collected_tons' => 'float',
    ];

    public function route(): BelongsTo
    {
        return $this->belongsTo(CollectionRoute::class, 'collection_route_id');
    }
}

