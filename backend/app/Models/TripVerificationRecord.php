<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripVerificationRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'trip_id',
        'dispatch_verified',
        'checkpoints_verified',
        'disposal_verified',
        'verification_status',
        'discrepancies',
        'clenro_remarks',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'dispatch_verified' => 'boolean',
        'checkpoints_verified' => 'boolean',
        'disposal_verified' => 'boolean',
        'discrepancies' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
