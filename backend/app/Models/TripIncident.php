<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripIncident extends Model
{
    use HasFactory;

    protected $fillable = [
        'trip_id',
        'truck_id',
        'last_checkpoint_id',
        'reported_by',
        'category',
        'description',
        'photo_path',
        'status',
        'clenro_action_notes',
        'reviewed_by',
        'reported_at',
    ];

    protected $casts = [
        'reported_at' => 'datetime',
    ];

    protected $appends = ['photo_url'];

    public function getPhotoUrlAttribute(): ?string
    {
        if (!$this->photo_path) {
            return null;
        }
        if (filter_var($this->photo_path, FILTER_VALIDATE_URL) || str_starts_with($this->photo_path, 'data:image')) {
            return $this->photo_path;
        }
        return url($this->photo_path);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(CollectionTrip::class, 'trip_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function lastCheckpoint(): BelongsTo
    {
        return $this->belongsTo(CollectionCheckpoint::class, 'last_checkpoint_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
