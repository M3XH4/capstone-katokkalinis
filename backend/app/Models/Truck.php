<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Truck extends Model
{
    use HasFactory;

    protected $fillable = [
        'truck_number',
        'plate_number',
        'driver_id',
        'contractor_id',
        'truck_type',
        'capacity',
        'capacity_tons',
        'crew_size',
        'operating_zone',
        'current_location',
        'current_location_source',
        'location_updated_at',
        'last_collection_total_tons',
        'last_collection_completed_at',
        'status',
    ];

    protected $casts = [
        'location_updated_at' => 'datetime',
        'last_collection_completed_at' => 'datetime',
        'last_collection_total_tons' => 'float',
        'capacity_tons' => 'float',
        'crew_size' => 'integer',
    ];

    public static function parseCapacityTons(?string $capacityText, ?string $truckType = null, mixed $explicitTons = null): float
    {
        if ($explicitTons !== null && $explicitTons !== '' && is_numeric($explicitTons) && (float) $explicitTons > 0) {
            return round((float) $explicitTons, 2);
        }
        $text = strtolower((string) ($capacityText ?? ''));
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:mt|tons?|t\b)/i', $text, $m)) {
            return round((float) $m[1], 2);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:m3|m³|cu\.?m)/i', $text, $m)) {
            return round(((float) $m[1]) * 0.5, 2);
        }
        $type = strtolower((string) ($truckType ?? ''));
        if (str_contains($type, 'mini')) {
            return 2.00;
        }
        if (str_contains($type, 'open dump')) {
            return 8.00;
        }
        if (str_contains($type, 'arm-roll')) {
            return 7.50;
        }
        if (str_contains($type, 'dump')) {
            return 5.00;
        }
        return 6.50;
    }

    /**
     * Truck driver.
     *
     * trucks.driver_id -> users.id
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'driver_id',
            'id'
        );
    }

    /**
     * Truck contractor.
     *
     * trucks.contractor_id -> contractors.id
     */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(
            Contractor::class,
            'contractor_id',
            'id'
        );
    }

    /**
     * GPS/location history for this truck.
     */
    public function locations(): HasMany
    {
        return $this->hasMany(
            TruckLocation::class,
            'truck_id',
            'id'
        );
    }

    /**
     * Collection routes assigned to this truck.
     */
    public function collectionRoutes(): HasMany
    {
        return $this->hasMany(
            CollectionRoute::class,
            'truck_id',
            'id'
        );
    }

    /**
     * Disposal / waste collection logs recorded by this truck.
     */
    public function collectionLogs(): HasMany
    {
        return $this->hasMany(
            CollectionLog::class,
            'truck_id',
            'id'
        );
    }
}