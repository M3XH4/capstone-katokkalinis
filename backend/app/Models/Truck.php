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
        'qr_code',
        'driver_id',
        'contractor_id',
        'truck_type',
        'size',
        'capacity_tons',
        'status',
        'maintenance_status',
        'is_clenro_owned',
        'is_active',
        'breakdown_count',
        'notes',
    ];

    protected $casts = [
        'capacity_tons' => 'decimal:2',
        'is_clenro_owned' => 'boolean',
        'is_active' => 'boolean',
        'breakdown_count' => 'integer',
    ];

    public static function generateQrCode(string $truckNumber, string $plateNumber): string
    {
        $cleanPlate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $plateNumber));
        return 'TRUCK-' . $cleanPlate . '-' . strtoupper(substr(md5($truckNumber . '|' . $plateNumber . '|' . uniqid('', true)), 0, 6));
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id', 'id');
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'contractor_id', 'id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(TruckLocation::class, 'truck_id', 'id');
    }

    public function collectionRoutes(): HasMany
    {
        return $this->hasMany(CollectionRoute::class, 'truck_id', 'id');
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(VehicleMaintenanceRecord::class, 'truck_id', 'id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(CollectionTrip::class, 'truck_id', 'id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(TripIncident::class, 'truck_id', 'id');
    }

    public function capacityLogs(): HasMany
    {
        return $this->hasMany(TripCapacityLog::class, 'truck_id', 'id');
    }

    public function disposalRecords(): HasMany
    {
        return $this->hasMany(DisposalRecord::class, 'truck_id', 'id');
    }
}
