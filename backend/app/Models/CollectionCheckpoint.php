<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionCheckpoint extends Model
{
    use HasFactory;

    protected $fillable = [
        'barangay_id',
        'name',
        'purok',
        'address',
        'sequence_order',
        'expected_arrival_time',
        'qr_code',
        'is_accessible',
        'is_active',
    ];

    protected $casts = [
        'sequence_order' => 'integer',
        'is_accessible' => 'boolean',
        'is_active' => 'boolean',
    ];

    public static function generateQrCode(int $barangayId, int $sequence): string
    {
        return sprintf('CHK-BRGY%02d-SEQ%02d-%s', $barangayId, $sequence, strtoupper(substr(md5(uniqid('', true)), 0, 5)));
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(CheckpointQrScan::class, 'checkpoint_id');
    }

    public function roadClosures(): HasMany
    {
        return $this->hasMany(RoadClosure::class, 'checkpoint_id');
    }
}
