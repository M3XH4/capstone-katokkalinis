<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisposalRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'trip_id',
        'truck_id',
        'mrf_staff_id',
        'destination_name',
        'trip_qr_scanned',
        'gross_weight_kg',
        'tare_weight_kg',
        'net_weight_kg',
        'status',
        'exception_reason',
        'remarks',
        'weighed_at',
    ];

    protected $casts = [
        'gross_weight_kg' => 'decimal:2',
        'tare_weight_kg' => 'decimal:2',
        'net_weight_kg' => 'decimal:2',
        'weighed_at' => 'datetime',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mrf_staff_id');
    }
}
