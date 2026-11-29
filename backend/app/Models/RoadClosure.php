<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoadClosure extends Model
{
    use HasFactory;

    protected $fillable = [
        'barangay_id',
        'checkpoint_id',
        'title',
        'closure_type',
        'description',
        'alternative_route_notes',
        'perimeter_dropoff_point',
        'start_date',
        'end_date',
        'status',
        'reported_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(CollectionCheckpoint::class, 'checkpoint_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
