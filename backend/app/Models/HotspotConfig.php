<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HotspotConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'weight_complaints',
        'weight_missed_collections',
        'weight_delayed_collections',
        'weight_pileup_reports',
        'weight_incidents',
        'threshold_moderate',
        'threshold_high',
        'threshold_critical',
        'updated_by',
    ];

    protected $casts = [
        'weight_complaints' => 'decimal:2',
        'weight_missed_collections' => 'decimal:2',
        'weight_delayed_collections' => 'decimal:2',
        'weight_pileup_reports' => 'decimal:2',
        'weight_incidents' => 'decimal:2',
        'threshold_moderate' => 'decimal:2',
        'threshold_high' => 'decimal:2',
        'threshold_critical' => 'decimal:2',
    ];

    public static function current(): self
    {
        return self::first() ?? self::create([
            'weight_complaints' => 3.00,
            'weight_missed_collections' => 4.00,
            'weight_delayed_collections' => 2.00,
            'weight_pileup_reports' => 2.50,
            'weight_incidents' => 1.50,
            'threshold_moderate' => 10.00,
            'threshold_high' => 25.00,
            'threshold_critical' => 50.00,
        ]);
    }
}
