<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Barangay extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'route_number',
        'dss_route_id',
        'stop_order',
        'city',
        'latitude',
        'longitude',
        'description',
        'is_active',
    ];

    protected $casts = [
        'route_number' => 'integer',
        'dss_route_id' => 'integer',
        'stop_order' => 'integer',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'is_active' => 'boolean',
    ];

    public function dssRoute()
    {
        return $this->belongsTo(DssRoute::class, 'dss_route_id');
    }

    public function vendors(): HasMany
    {
        return $this->hasMany(Vendor::class);
    }

    public function collectionSchedules(): HasMany
    {
        return $this->hasMany(CollectionSchedule::class);
    }

    public function collectionRoutes(): HasMany
    {
        return $this->hasMany(CollectionRoute::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }
}