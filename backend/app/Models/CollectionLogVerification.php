<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectionLogVerification extends Model
{
    use HasFactory;

    protected $fillable = [
        'collection_log_id',
        'status',
        'verified_by',
        'verified_at',
        'flagged_reason',
        'notes',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    public function collectionLog(): BelongsTo
    {
        return $this->belongsTo(CollectionLog::class, 'collection_log_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
