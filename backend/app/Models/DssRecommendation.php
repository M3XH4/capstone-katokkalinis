<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DssRecommendation extends Model
{
    use HasFactory;

    protected $fillable = [
        'type',
        'title',
        'affected_entity_type',
        'affected_entity_id',
        'truck_id',
        'barangay_id',
        'trip_id',
        'supporting_data',
        'explanation',
        'suggested_action',
        'priority',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'supporting_data' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
