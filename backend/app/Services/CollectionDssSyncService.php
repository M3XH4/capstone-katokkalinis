<?php

namespace App\Services;

use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;

class CollectionDssSyncService
{
    public const PER_CAPITA_KG_DAY = 0.58;
    public const CDO_2020_POPULATION = 728402;
    public const CDO_BARANGAY_COUNT = 80;
    public const CDO_DAILY_GENERATION_KG = 422473.16;
    public const CDO_DAILY_GENERATION_TONS = 422.47;

    /**
     * Canonical non-numbered Cagayan de Oro barangays (40 named barangays + Barangay 1..40 = 80 total).
     *
     * @var array<string, string>
     */
    private const CANONICAL_NAMED_BARANGAYS = [
        'agusan' => 'Agusan',
        'baikingon' => 'Baikingon',
        'balubal' => 'Balubal',
        'balulang' => 'Balulang',
        'bayabas' => 'Bayabas',
        'bayanga' => 'Bayanga',
        'besigan' => 'Besigan',
        'bonbon' => 'Bonbon',
        'bugo' => 'Bugo',
        'bulua' => 'Bulua',
        'camaman-an' => 'Camaman-an',
        'canitoan' => 'Canitoan',
        'carmen' => 'Carmen',
        'consolacion' => 'Consolacion',
        'cugman' => 'Cugman',
        'dansolihon' => 'Dansolihon',
        'f.s catanico' => 'F.S Catanico',
        'f.s. catanico' => 'F.S Catanico',
        'fs catanico' => 'F.S Catanico',
        'gusa' => 'Gusa',
        'indahag' => 'Indahag',
        'iponan' => 'Iponan',
        'kauswagan' => 'Kauswagan',
        'lapasan' => 'Lapasan',
        'lumbia' => 'Lumbia',
        'macabalan' => 'Macabalan',
        'macasandig' => 'Macasandig',
        'mambuaya' => 'Mambuaya',
        'nazareth' => 'Nazareth',
        'pagalungan' => 'Pagalungan',
        'pagatpat' => 'Pagatpat',
        'patag' => 'Patag',
        'pigsag-an' => 'Pigsag-an',
        'puerto' => 'Puerto',
        'puntod' => 'Puntod',
        'san simon' => 'San Simon',
        'tablon' => 'Tablon',
        'taglimao' => 'Taglimao',
        'tagpangi' => 'Tagpangi',
        'tignapoloan' => 'Tignapoloan',
        'tuburan' => 'Tuburan',
        'tumpagon' => 'Tumpagon',
    ];

    /**
     * Citywide 0.58 kg/capita/day calibration summary with audited 100.0% waste stream split.
     *
     * @return array<string, mixed>
     */
    public static function calibrationMetadata(): array
    {
        return [
            'per_capita_kg_day' => self::PER_CAPITA_KG_DAY,
            'census_year' => 2020,
            'total_barangays' => self::CDO_BARANGAY_COUNT,
            'total_population' => self::CDO_2020_POPULATION,
            'daily_generation_kg' => self::CDO_DAILY_GENERATION_KG,
            'daily_generation_tons' => self::CDO_DAILY_GENERATION_TONS,
            'waste_composition_pct' => [
                'residual' => 14,
                'biodegradable' => 38,
                'recyclable' => 43,
                'special' => 5,
            ],
        ];
    }
    /**
     * Normalize an incoming collection amount and unit into metric tons.
     */
    public static function toMetricTons(float $amount, ?string $unit): float
    {
        $normalizedUnit = strtolower(trim((string) $unit));

        if ($normalizedUnit === 'kg' || $normalizedUnit === 'kgs' || $normalizedUnit === 'kilograms') {
            return round($amount / 1000, 3);
        }

        if ($normalizedUnit === 'lb' || $normalizedUnit === 'lbs' || $normalizedUnit === 'pounds') {
            return round($amount * 0.000453592, 3);
        }

        if ($normalizedUnit === 'volume_cu_m' || $normalizedUnit === 'cu.m' || $normalizedUnit === 'cum' || $normalizedUnit === 'm3' || $normalizedUnit === 'm³') {
            return round($amount * 0.5, 3);
        }

        return round($amount, 2);
    }

    /**
     * Upsert a calibrated CLENRO Historical Pile-Up / Disposal record from a CollectionLog.
     * Prevents duplicate counting on typo corrections or finalization while keeping
     * CLENRO DSS averages, totals, and forecasts calibrated in real time.
     */
    public static function syncCollectionLog(CollectionLog $log, string $source = 'Field Disposal Log'): ClenroPileupReport
    {
        $log->loadMissing([
            'truck:id,truck_number,plate_number,truck_type,contractor_id,operating_zone',
            'truck.contractor:id,contractor_code,company_name',
            'driver:id,name,employee_code,phone',
        ]);

        [$locationZone, $barangayNumber] = self::normalizeLocationZone($log->barangay_name);

        $barangay = null;
        if ($log->barangay_id) {
            $barangay = Barangay::find($log->barangay_id);
        }
        if (!$barangay && $barangayNumber !== null) {
            $barangay = Barangay::where('name', "Barangay {$barangayNumber}")->first();
        }

        [$lat, $lon] = self::resolveCoordinates($locationZone, $barangay);

        $tons = self::toMetricTons((float) $log->amount_collected, $log->unit);
        $volumeM3 = round($tons * 2.5, 2);
        $isMarket = str_contains(strtolower($locationZone), 'market');

        $severity = self::evaluateSeverity($tons, $isMarket);
        $wasteCategory = self::mapWasteCategory($log->waste_type, $isMarket);
        $rootCause = $isMarket ? 'market_closing_overflow' : 'delayed_contractor_dispatch';
        $recommendation = self::buildRecommendation($tons, $isMarket);

        $truck = $log->truck;
        $driver = $log->driver;

        $contractorName = $truck?->contractor?->company_name ?: 'CLENRO In-House City Fleet';
        $truckPlate = $truck?->plate_number ?: 'KAL-101';
        $truckLabel = $truck ? "{$truck->truck_number} ({$truck->plate_number})" : $truckPlate;
        $driverName = $driver?->name ?: 'CLENRO Field Collector';

        $incidentDate = $log->server_timestamp ?? $log->created_at ?? now();
        $clearedDate = $log->is_finalized
            ? ($log->finalized_at ?? $log->updated_at ?? $incidentDate)
            : $incidentDate;

        $landmark = $log->notes
            ? mb_substr(trim($log->notes), 0, 220)
            : "Weighbridge Disposal Sync ({$locationZone})";

        $actionNote = sprintf(
            'Logged %.2f tons (%.2f m³) of %s waste via %s [%s • %s].',
            $tons,
            $volumeM3,
            $log->waste_type ?: 'Residual',
            $source,
            $driverName,
            $truckLabel
        );

        return ClenroPileupReport::updateOrCreate(
            ['collection_log_id' => $log->id],
            [
                'incident_code' => sprintf('CDO-LOG-%05d', $log->id),
                'location_zone' => $locationZone,
                'barangay_number' => $barangayNumber,
                'specific_landmark' => $landmark,
                'latitude' => $lat,
                'longitude' => $lon,
                'incident_date' => $incidentDate,
                'cleared_date' => $clearedDate,
                'turnaround_hours' => 4.50,
                'sla_status' => 'within_sla',
                'waste_volume_m3' => $volumeM3,
                'estimated_tonnage' => $tons,
                'severity' => $severity,
                'waste_category' => $wasteCategory,
                'root_cause' => $rootCause,
                'contractor_assigned' => $contractorName,
                'truck_plate' => $truckPlate,
                'status' => $log->is_finalized ? 'resolved' : 'in_progress',
                'clenro_action_taken' => $actionNote,
                'decision_recommendation' => $recommendation,
                'reported_by' => $driverName,
            ]
        );
    }

    /**
     * Backfill any collection_logs rows not yet synchronized into clenro_pileup_reports.
     */
    public static function syncUnsyncedCollectionLogs(): int
    {
        $unsynced = CollectionLog::doesntHave('pileupReport')
            ->with([
                'truck:id,truck_number,plate_number,truck_type,contractor_id,operating_zone',
                'truck.contractor:id,contractor_code,company_name',
                'driver:id,name,employee_code,phone',
            ])
            ->orderBy('id')
            ->get();

        $count = 0;
        foreach ($unsynced as $log) {
            self::syncCollectionLog($log, 'Mobile / Field Collection Log');
            $count++;
        }

        return $count;
    }

    /**
     * Map arbitrary barangay/zone names to canonical CLENRO DSS zone labels.
     *
     * @return array{0: string, 1: int|null}
     */
    public static function normalizeLocationZone(?string $rawName): array
    {
        $clean = trim((string) $rawName);
        $lower = strtolower($clean);

        if (str_contains($lower, 'cogon')) {
            return ['Cogon Market Zone', null];
        }
        if (str_contains($lower, 'carmen') && str_contains($lower, 'market')) {
            return ['Carmen Market Zone', null];
        }
        if (preg_match('/barangay\s*(\d+)/i', $clean, $matches)) {
            $num = (int) $matches[1];
            if ($num >= 1 && $num <= 40) {
                return ["Barangay {$num}", $num];
            }
        }

        $stripped = strtolower(trim((string) preg_replace('/^barangay\s+|\s*\(monitored area\)\s*|\s+corridor$/i', '', $clean)));
        if (isset(self::CANONICAL_NAMED_BARANGAYS[$stripped])) {
            return [self::CANONICAL_NAMED_BARANGAYS[$stripped], null];
        }

        return [$clean !== '' ? $clean : 'Barangay 1', null];
    }

    /**
     * Resolve CDO zone coordinates when a barangay model has none or is a market corridor.
     *
     * @return array{0: float, 1: float}
     */
    private static function resolveCoordinates(string $locationZone, ?Barangay $barangay): array
    {
        if (str_contains($locationZone, 'Cogon')) {
            return [8.4776100, 124.6482100];
        }
        if (str_contains($locationZone, 'Carmen')) {
            return [8.4831200, 124.6364000];
        }
        if ($barangay && $barangay->latitude && $barangay->longitude) {
            return [(float) $barangay->latitude, (float) $barangay->longitude];
        }

        return [8.4772170, 124.6459200];
    }

    private static function evaluateSeverity(float $tons, bool $isMarket): string
    {
        if ($tons >= 5.5 || ($isMarket && $tons >= 4.5)) {
            return 'critical';
        }
        if ($tons >= 3.8) {
            return 'high';
        }
        if ($tons >= 2.0) {
            return 'moderate';
        }

        return 'low';
    }

    private static function mapWasteCategory(?string $wasteType, bool $isMarket): string
    {
        $lower = strtolower(trim((string) $wasteType));

        if ($isMarket || str_contains($lower, 'bio') || str_contains($lower, 'organic') || str_contains($lower, 'market')) {
            return 'market_organic_vegetable';
        }
        if (str_contains($lower, 'recyc') || str_contains($lower, 'plastic')) {
            return 'single_use_plastics';
        }
        if (str_contains($lower, 'commerc') || str_contains($lower, 'packag')) {
            return 'commercial_retail_packaging';
        }
        if (str_contains($lower, 'hazard') || str_contains($lower, 'special') || str_contains($lower, 'drain')) {
            return 'drainage_canal_debris';
        }

        return 'household_unsegregated';
    }

    private static function buildRecommendation(float $tons, bool $isMarket): string
    {
        if ($isMarket || $tons >= 4.5) {
            return $isMarket
                ? 'Deploy 6T Compactor & Add Night Sweep (8:30 PM)'
                : 'Upgrade to 6T Compactor & Add Extra Daily Trip';
        }
        if ($tons >= 3.8) {
            return 'Increase Pick-Up Schedule from 3x to 4x/Week';
        }
        if ($tons >= 2.8) {
            return 'Enforce 7:00-10:00 AM Window & Feeder Access';
        }

        return 'Optimal - Maintain Current Route & Schedule';
    }
}
