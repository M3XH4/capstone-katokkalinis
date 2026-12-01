<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CollectionTrip extends Model
{
    use HasFactory;

    public const STATUS_TO_DISPATCH = 'to_dispatch';
    public const STATUS_IN_TRANSIT = 'in_transit';
    public const STATUS_OUT_FOR_COLLECTION = 'out_for_collection';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXCEPTION = 'exception';

    public const ALLOWED_CAPACITIES = [50, 70, 100];

    protected $fillable = [
        'trip_code',
        'schedule_id',
        'route_id',
        'truck_id',
        'driver_id',
        'crew_names',
        'crew_count',
        'barangay_id',
        'collection_date',
        'expected_start_time',
        'expected_end_time',
        'disposal_destination',
        'final_destination_type',
        'status',
        'trip_qr_code',
        'dispatched_at',
        'started_at',
        'completed_at',
        'latest_capacity_pct',
        'is_full',
        'is_delayed',
        'is_manual_override',
        'manual_override_reason',
        'rescheduled_from_date',
        'reschedule_reason',
        'assigned_by',
        'notes',
    ];

    protected $casts = [
        'collection_date' => 'date:Y-m-d',
        'dispatched_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'latest_capacity_pct' => 'integer',
        'is_full' => 'boolean',
        'is_delayed' => 'boolean',
        'is_manual_override' => 'boolean',
    ];

    public static function generateTripCode(): string
    {
        return 'TRIP-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 5));
    }

    public static function generateTripQrCode(string $tripCode): string
    {
        return 'QR-' . $tripCode . '-' . strtoupper(substr(sha1($tripCode . uniqid('', true)), 0, 6));
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(CollectionSchedule::class, 'schedule_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(CollectionRoute::class, 'route_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function assignedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function checkpointScans(): HasMany
    {
        return $this->hasMany(CheckpointQrScan::class, 'trip_id');
    }

    public function capacityLogs(): HasMany
    {
        return $this->hasMany(TripCapacityLog::class, 'trip_id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(TripIncident::class, 'trip_id');
    }

    public function reassignments(): HasMany
    {
        return $this->hasMany(TripReassignment::class, 'original_trip_id');
    }

    public function disposalRecords(): HasMany
    {
        return $this->hasMany(DisposalRecord::class, 'trip_id');
    }

    public function verificationRecord(): HasOne
    {
        return $this->hasOne(TripVerificationRecord::class, 'trip_id');
    }
}
