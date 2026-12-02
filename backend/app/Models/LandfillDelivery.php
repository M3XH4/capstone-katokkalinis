<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandfillDelivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'truck_id',
        'driver_id',
        'collection_route_id',
        'barangay_id',
        'delivery_date',
        'arrival_time',
        'landfill_site',
        'weighbridge_ticket_no',
        'gross_weight_tons',
        'tare_weight_tons',
        'net_weight_tons',
        'waste_category',
        'status',
        'recorded_by',
        'notes',
    ];

    protected $casts = [
        'delivery_date' => 'date',
        'gross_weight_tons' => 'float',
        'tare_weight_tons' => 'float',
        'net_weight_tons' => 'float',
    ];

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class, 'truck_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(CollectionRoute::class, 'collection_route_id');
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class, 'barangay_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
