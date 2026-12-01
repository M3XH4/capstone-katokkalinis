<?php

namespace App\Services;

use App\Models\Barangay;
use App\Models\CheckpointQrScan;
use App\Models\ClenroPileupReport;
use App\Models\CollectionCheckpoint;
use App\Models\CollectionLog;
use App\Models\CollectionTrip;
use App\Models\DisposalRecord;
use App\Models\DssRecommendation;
use App\Models\HotspotConfig;
use App\Models\Report;
use App\Models\RoadClosure;
use App\Models\TripCapacityLog;
use App\Models\TripIncident;
use App\Models\TripVerificationRecord;
use App\Models\Truck;
use Illuminate\Support\Facades\DB;

class DssRecommendationService
{
    /**
     * Smart Truck Recommendation for a scheduled barangay collection.
     * Never recommends trucks in_maintenance, inactive, or unavailable.
     */
    public function recommendTruckForBarangay(int $barangayId, ?string $collectionDate = null): array
    {
        $barangay = Barangay::find($barangayId);
        $checkpointCount = CollectionCheckpoint::where('barangay_id', $barangayId)
            ->where('is_active', true)
            ->count();

        // Historical data from actual DB records
        $historicalLogsCount = CollectionLog::where('barangay_id', $barangayId)->count();
        $avgLoggedTons = (float) CollectionLog::where('barangay_id', $barangayId)->avg('amount_collected');

        $historicalTrips = CollectionTrip::where('barangay_id', $barangayId)->get();
        $tripIds = $historicalTrips->pluck('id')->toArray();

        $avgDisposalKg = !empty($tripIds)
            ? (float) DisposalRecord::whereIn('trip_id', $tripIds)
                ->where('status', 'verified')
                ->whereNotNull('net_weight_kg')
                ->avg('net_weight_kg')
            : 0.0;

        $avgCapacityPct = !empty($tripIds)
            ? (float) TripCapacityLog::whereIn('trip_id', $tripIds)->avg('capacity_percentage')
            : 0.0;

        $delayedTripsCount = $historicalTrips->where('is_delayed', true)->count();
        $fullTripsCount = $historicalTrips->where('is_full', true)->count();

        // Active road closures in this barangay
        $activeClosures = RoadClosure::where('barangay_id', $barangayId)
            ->where('status', 'active')
            ->get();

        // Determine recommended truck size based on actual historical volume or rule-based fallback
        $estimatedTons = $avgDisposalKg > 0 ? ($avgDisposalKg / 1000.0) : $avgLoggedTons;
        $hasSufficientData = ($historicalLogsCount >= 3 || count($tripIds) >= 2);

        $recommendedSize = 'medium';
        $sizeReason = 'Rule-based default (medium truck) due to limited historical collection records for this barangay.';

        if ($activeClosures->where('closure_type', 'inaccessible_point')->isNotEmpty()) {
            $recommendedSize = 'small';
            $sizeReason = 'Small truck recommended due to active road accessibility/narrow-access constraints reported in this barangay.';
        } elseif ($hasSufficientData) {
            if ($estimatedTons >= 6.5 || $fullTripsCount >= 2 || $avgCapacityPct >= 85) {
                $recommendedSize = 'large';
                $sizeReason = sprintf(
                    'Large truck recommended based on historical average load (%.2f tons), %d prior full-truck trips, and %d checkpoints.',
                    $estimatedTons,
                    $fullTripsCount,
                    $checkpointCount
                );
            } elseif ($estimatedTons > 0 && $estimatedTons <= 3.0 && $checkpointCount <= 3) {
                $recommendedSize = 'small';
                $sizeReason = sprintf(
                    'Small truck recommended based on lower historical waste volume (%.2f tons) and %d checkpoints.',
                    $estimatedTons,
                    $checkpointCount
                );
            } else {
                $recommendedSize = 'medium';
                $sizeReason = sprintf(
                    'Medium truck recommended based on moderate historical waste volume (%.2f tons) and %d checkpoints.',
                    $estimatedTons,
                    $checkpointCount
                );
            }
        } elseif ($checkpointCount >= 6) {
            $recommendedSize = 'large';
            $sizeReason = "Rule-based recommendation: {$checkpointCount} active checkpoints require a large-capacity truck.";
        }

        // Query ONLY eligible trucks (active, available, NOT in_maintenance)
        $eligibleTrucks = Truck::with('driver:id,name,email')
            ->where('is_active', true)
            ->where('status', 'available')
            ->where('maintenance_status', '!=', 'in_maintenance')
            ->get()
            ->map(function (Truck $truck) use ($recommendedSize) {
                $score = 100;
                if ($truck->size === $recommendedSize) {
                    $score += 30;
                } elseif (
                    ($recommendedSize === 'large' && $truck->size === 'medium') ||
                    ($recommendedSize === 'medium' && $truck->size === 'large')
                ) {
                    $score += 10;
                }
                if ($truck->maintenance_status === 'no_maintenance_needed') {
                    $score += 15;
                } elseif ($truck->maintenance_status === 'maintenance_needed') {
                    $score -= 20;
                }
                $score -= ($truck->breakdown_count * 5);

                $truck->recommendation_score = $score;
                return $truck;
            })
            ->sortByDesc('recommendation_score')
            ->values();

        $primary = $eligibleTrucks->first();
        $alternatives = $eligibleTrucks->slice(1, 4)->values();

        // Determine recommended route from master DssRoute
        $recommendedRoute = null;
        if ($barangay) {
            $recommendedRoute = \App\Models\DssRoute::where('id', $barangay->dss_route_id)
                ->orWhere('route_number', $barangay->route_number)
                ->first(['id', 'route_number', 'route_code', 'name', 'sector', 'schedule_days', 'schedule_time']);
        }

        // Determine an available driver (preferring primary truck's assigned driver if available)
        $recommendedDriver = null;
        $targetDate = $collectionDate ?: now()->toDateString();
        $busyDriverIds = CollectionTrip::whereDate('collection_date', $targetDate)
            ->whereIn('status', [
                CollectionTrip::STATUS_TO_DISPATCH,
                CollectionTrip::STATUS_IN_TRANSIT,
                CollectionTrip::STATUS_OUT_FOR_COLLECTION,
                CollectionTrip::STATUS_IN_PROGRESS,
            ])
            ->whereNotNull('driver_id')
            ->pluck('driver_id')
            ->toArray();

        $availableDrivers = \App\Models\User::whereHas('roles', fn ($q) => $q->where('name', 'driver'))
            ->where('availability_status', 'available')
            ->whereNotIn('id', $busyDriverIds)
            ->get(['id', 'name', 'email', 'availability_status']);

        if ($primary && $primary->driver_id) {
            $recommendedDriver = $availableDrivers->firstWhere('id', $primary->driver_id);
        }
        if (!$recommendedDriver) {
            $recommendedDriver = $availableDrivers->first();
        }

        $capacitySufficient = $primary
            ? ((float) ($primary->capacity_tons ?? 5.0) >= $estimatedTons)
            : false;

        return [
            'barangay' => $barangay ? ['id' => $barangay->id, 'name' => $barangay->name, 'route_number' => $barangay->route_number] : null,
            'collection_date' => $collectionDate,
            'data_sufficiency' => $hasSufficientData ? 'historical_data' : 'rule_based_fallback',
            'recommended_size' => $recommendedSize,
            'reason' => $sizeReason,
            'recommended_route' => $recommendedRoute,
            'recommended_truck' => $primary,
            'recommended_driver' => $recommendedDriver,
            'available_drivers' => $availableDrivers->values(),
            'capacity_sufficient' => $capacitySufficient,
            'alternative_trucks' => $alternatives,
            'supporting_data' => [
                'historical_logs_count' => $historicalLogsCount,
                'historical_trips_count' => count($tripIds),
                'avg_estimated_tons' => round($estimatedTons, 2),
                'avg_capacity_pct' => round($avgCapacityPct, 1),
                'active_checkpoints' => $checkpointCount,
                'prior_delayed_trips' => $delayedTripsCount,
                'prior_full_trips' => $fullTripsCount,
                'active_road_closures' => $activeClosures->count(),
            ],
            'active_closures' => $activeClosures,
        ];
    }

    /**
     * Recommend a backup truck and smart route reassignment for an active trip.
     * Does NOT auto-dispatch; returns recommendation for CLENRO Super Admin approval.
     */
    public function recommendBackupForTrip(CollectionTrip $trip, string $triggerType = 'capacity_100', ?string $reasonDetail = null): array
    {
        $allCheckpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
            ->where('is_active', true)
            ->orderBy('sequence_order')
            ->get();

        $scannedIds = CheckpointQrScan::where('trip_id', $trip->id)
            ->pluck('checkpoint_id')
            ->toArray();

        $lastScan = CheckpointQrScan::with('checkpoint')
            ->where('trip_id', $trip->id)
            ->latest('scanned_at')
            ->first();

        $remainingCheckpoints = $allCheckpoints->filter(
            fn($cp) => !in_array($cp->id, $scannedIds, true)
        )->values();

        $activeClosure = RoadClosure::where('barangay_id', $trip->barangay_id)
            ->where('status', 'active')
            ->whereNotNull('perimeter_dropoff_point')
            ->first();

        // Eligible backup trucks (exclude current truck, inactive, unavailable, in_maintenance)
        $backupTrucks = Truck::with('driver:id,name,email')
            ->where('id', '!=', $trip->truck_id)
            ->where('is_active', true)
            ->where('status', 'available')
            ->where('maintenance_status', '!=', 'in_maintenance')
            ->orderByRaw("CASE WHEN maintenance_status = 'no_maintenance_needed' THEN 0 ELSE 1 END")
            ->orderBy('breakdown_count')
            ->orderByDesc('capacity_tons')
            ->get();

        $recommendedTruck = $backupTrucks->first();

        return [
            'trip_id' => $trip->id,
            'trip_code' => $trip->trip_code,
            'trigger_type' => $triggerType,
            'last_verified_checkpoint' => $lastScan?->checkpoint,
            'remaining_checkpoints' => $remainingCheckpoints,
            'remaining_count' => $remainingCheckpoints->count(),
            'recommended_backup_truck' => $recommendedTruck,
            'alternative_backup_trucks' => $backupTrucks->slice(1, 3)->values(),
            'perimeter_dropoff_point' => $activeClosure?->perimeter_dropoff_point,
            'reason' => $reasonDetail ?? "Backup truck recommended due to {$triggerType} with {$remainingCheckpoints->count()} remaining checkpoints.",
        ];
    }

    /**
     * Evaluate Three-Way Verification for a trip (Dispatch + Checkpoints + Disposal).
     * Never declares fraud automatically; flags discrepancies for CLENRO human review.
     */
    public function evaluateThreeWayVerification(CollectionTrip $trip): TripVerificationRecord
    {
        $discrepancies = [];

        // A. Dispatch Verification
        $dispatchVerified = !empty($trip->truck_id) && !empty($trip->driver_id) && !empty($trip->started_at);
        if (!$dispatchVerified) {
            $discrepancies[] = 'Missing dispatch QR scan or trip start timestamp.';
        }

        // B. Checkpoint Verification
        $totalCheckpoints = CollectionCheckpoint::where('barangay_id', $trip->barangay_id)
            ->where('is_active', true)
            ->count();
        $scannedCount = CheckpointQrScan::where('trip_id', $trip->id)->count();
        $checkpointsVerified = ($totalCheckpoints === 0) ? ($scannedCount > 0) : ($scannedCount >= $totalCheckpoints);

        if ($scannedCount === 0) {
            $discrepancies[] = 'No checkpoint QR scans recorded for this trip.';
        } elseif ($totalCheckpoints > 0 && $scannedCount < $totalCheckpoints) {
            $discrepancies[] = "Incomplete checkpoint verification: {$scannedCount} of {$totalCheckpoints} checkpoints scanned.";
        }

        // C. Disposal Verification
        $disposalRecords = DisposalRecord::where('trip_id', $trip->id)->get();
        $verifiedDisposal = $disposalRecords->where('status', 'verified')->first();
        $disposalVerified = $verifiedDisposal !== null;

        if ($disposalRecords->isEmpty()) {
            $discrepancies[] = 'Missing MRF/landfill disposal verification and weighbridge record.';
        } elseif (!$disposalVerified) {
            $discrepancies[] = 'Disposal recorded with exception status; requires CLENRO review.';
        }

        // Check for duplicate disposal records
        if ($disposalRecords->count() > 1) {
            $discrepancies[] = 'Multiple disposal records detected for the same trip.';
        }

        // Check for unusual weight discrepancies compared to barangay historical average
        if ($verifiedDisposal && $verifiedDisposal->net_weight_kg !== null) {
            $historicalAvg = (float) DisposalRecord::whereHas('trip', fn($q) => $q->where('barangay_id', $trip->barangay_id))
                ->where('trip_id', '!=', $trip->id)
                ->where('status', 'verified')
                ->whereNotNull('net_weight_kg')
                ->avg('net_weight_kg');

            $historicalCount = DisposalRecord::whereHas('trip', fn($q) => $q->where('barangay_id', $trip->barangay_id))
                ->where('trip_id', '!=', $trip->id)
                ->where('status', 'verified')
                ->count();

            if ($historicalCount >= 3 && $historicalAvg > 0) {
                $diffRatio = abs((float)$verifiedDisposal->net_weight_kg - $historicalAvg) / $historicalAvg;
                if ($diffRatio > 0.40) {
                    $discrepancies[] = sprintf(
                        'Unusual net weight (%.2f kg) deviates by %.0f%% from barangay historical average (%.2f kg).',
                        $verifiedDisposal->net_weight_kg,
                        $diffRatio * 100,
                        $historicalAvg
                    );
                }
            }
        }

        // Check for duplicate trips on same barangay + date + truck
        $duplicateTrips = CollectionTrip::where('id', '!=', $trip->id)
            ->where('barangay_id', $trip->barangay_id)
            ->whereDate('collection_date', $trip->collection_date)
            ->where('truck_id', $trip->truck_id)
            ->where('status', '!=', 'cancelled')
            ->count();

        if ($duplicateTrips > 0) {
            $discrepancies[] = 'Potential duplicate trip record for same barangay, date, and truck.';
        }

        $status = 'incomplete';
        if ($dispatchVerified && $checkpointsVerified && $disposalVerified && empty($discrepancies)) {
            $status = 'verified';
        } elseif ($dispatchVerified || $disposalVerified) {
            $status = 'needs_review';
        }

        return TripVerificationRecord::updateOrCreate(
            ['trip_id' => $trip->id],
            [
                'dispatch_verified' => $dispatchVerified,
                'checkpoints_verified' => $checkpointsVerified,
                'disposal_verified' => $disposalVerified,
                'verification_status' => $status,
                'discrepancies' => $discrepancies,
            ]
        );
    }

    /**
     * Compute transparent, configurable Hotspot Rankings per Barangay.
     * Uses ONLY actual database records (reports, pileups, delayed/missed trips, incidents).
     */
    public function computeHotspotRankings(?int $onlyBarangayId = null): array
    {
        $config = HotspotConfig::current();

        $barangayQuery = Barangay::where('is_active', true)->orderBy('id');
        if ($onlyBarangayId) {
            $barangayQuery->where('id', $onlyBarangayId);
        }
        $barangays = $barangayQuery->get();

        $rankings = [];
        foreach ($barangays as $brgy) {
            $complaintsCount = Report::where('barangay_id', $brgy->id)->count();
            $pileupCount = ClenroPileupReport::where('barangay_name', 'like', "%{$brgy->name}%")->count();

            $delayedTrips = CollectionTrip::where('barangay_id', $brgy->id)
                ->where('is_delayed', true)
                ->count();

            $missedTrips = CollectionTrip::where('barangay_id', $brgy->id)
                ->whereIn('status', ['to_dispatch', 'in_transit', 'out_for_collection'])
                ->whereDate('collection_date', '<', now()->toDateString())
                ->count();

            $incidentsCount = TripIncident::whereHas('trip', fn($q) => $q->where('barangay_id', $brgy->id))->count();

            $score =
                ($complaintsCount * (float)$config->weight_complaints) +
                ($missedTrips * (float)$config->weight_missed_collections) +
                ($delayedTrips * (float)$config->weight_delayed_collections) +
                ($pileupCount * (float)$config->weight_pileup_reports) +
                ($incidentsCount * (float)$config->weight_incidents);

            $risk = 'Low';
            $action = 'Maintain regular collection schedule and routine monitoring.';
            if ($score >= (float)$config->threshold_critical) {
                $risk = 'Critical';
                $action = 'Immediate CLENRO sanitation inspection, enforcement, and increased collection frequency required.';
            } elseif ($score >= (float)$config->threshold_high) {
                $risk = 'High';
                $action = 'Prioritize field inspection, review schedule adherence, and assign high-capacity truck.';
            } elseif ($score >= (float)$config->threshold_moderate) {
                $risk = 'Moderate';
                $action = 'Monitor complaints and checkpoint delays closely; optimize pickup timing.';
            }

            $rankings[] = [
                'barangay_id' => $brgy->id,
                'barangay_name' => $brgy->name,
                'total_complaints' => $complaintsCount,
                'pileup_reports' => $pileupCount,
                'missed_collections' => $missedTrips,
                'delayed_collections' => $delayedTrips,
                'recent_incidents' => $incidentsCount,
                'hotspot_score' => round($score, 2),
                'risk_category' => $risk,
                'recommended_action' => $action,
            ];
        }

        usort($rankings, fn($a, $b) => $b['hotspot_score'] <=> $a['hotspot_score']);

        return [
            'config' => $config,
            'rankings' => $rankings,
        ];
    }

    /**
     * Generate the 8 operational DSS recommendations from actual system records.
     */
    public function generateOperationalRecommendations(): array
    {
        $generated = [];

        // 1. Maintenance Prediction (trucks with >= 2 breakdowns)
        $problemTrucks = Truck::where('is_active', true)
            ->where('breakdown_count', '>=', 2)
            ->where('maintenance_status', '!=', 'in_maintenance')
            ->get();

        foreach ($problemTrucks as $truck) {
            $generated[] = DssRecommendation::updateOrCreate(
                [
                    'type' => 'maintenance_prediction',
                    'truck_id' => $truck->id,
                    'status' => 'pending',
                ],
                [
                    'title' => "Maintenance Inspection Recommended: {$truck->truck_number}",
                    'affected_entity_type' => 'truck',
                    'affected_entity_id' => $truck->id,
                    'supporting_data' => ['breakdown_count' => $truck->breakdown_count, 'plate_number' => $truck->plate_number],
                    'explanation' => "Vehicle {$truck->truck_number} ({$truck->plate_number}) has recorded {$truck->breakdown_count} breakdown incidents.",
                    'suggested_action' => 'Schedule preventive maintenance inspection and update status to In Maintenance if needed.',
                    'priority' => $truck->breakdown_count >= 3 ? 'critical' : 'high',
                ]
            );
        }

        // 2. Hotspot Priority Recommendation (top critical/high barangays)
        $hotspotData = $this->computeHotspotRankings();
        foreach (array_slice($hotspotData['rankings'], 0, 3) as $item) {
            if (in_array($item['risk_category'], ['High', 'Critical'], true)) {
                $generated[] = DssRecommendation::updateOrCreate(
                    [
                        'type' => 'hotspot_priority',
                        'barangay_id' => $item['barangay_id'],
                        'status' => 'pending',
                    ],
                    [
                        'title' => "Hotspot Priority: {$item['barangay_name']} ({$item['risk_category']})",
                        'affected_entity_type' => 'barangay',
                        'affected_entity_id' => $item['barangay_id'],
                        'supporting_data' => $item,
                        'explanation' => "{$item['barangay_name']} scored {$item['hotspot_score']} ({$item['total_complaints']} complaints, {$item['missed_collections']} missed, {$item['delayed_collections']} delayed).",
                        'suggested_action' => $item['recommended_action'],
                        'priority' => $item['risk_category'] === 'Critical' ? 'critical' : 'high',
                    ]
                );
            }
        }

        // 3. Collection Frequency Recommendation
        $highComplaintBarangays = Report::select('barangay_id', DB::raw('COUNT(*) as total'))
            ->whereNotNull('barangay_id')
            ->groupBy('barangay_id')
            ->havingRaw('COUNT(*) >= 3')
            ->get();

        foreach ($highComplaintBarangays as $row) {
            $brgy = Barangay::find($row->barangay_id);
            if ($brgy) {
                $generated[] = DssRecommendation::updateOrCreate(
                    [
                        'type' => 'collection_frequency',
                        'barangay_id' => $brgy->id,
                        'status' => 'pending',
                    ],
                    [
                        'title' => "Increase Collection Frequency: {$brgy->name}",
                        'affected_entity_type' => 'barangay',
                        'affected_entity_id' => $brgy->id,
                        'supporting_data' => ['complaints_count' => $row->total],
                        'explanation' => "{$brgy->name} has {$row->total} resident/sanitation complaints recorded.",
                        'suggested_action' => 'Consider adding an extra weekly collection schedule or deploying a larger truck.',
                        'priority' => 'medium',
                    ]
                );
            }
        }

        // 4. Backup Fleet Recommendation
        $availableBackups = Truck::where('is_active', true)
            ->where('status', 'available')
            ->where('maintenance_status', 'no_maintenance_needed')
            ->count();

        if ($availableBackups <= 1) {
            $generated[] = DssRecommendation::updateOrCreate(
                [
                    'type' => 'backup_fleet',
                    'status' => 'pending',
                ],
                [
                    'title' => 'Low Backup Fleet Availability Alert',
                    'affected_entity_type' => 'fleet',
                    'supporting_data' => ['available_healthy_trucks' => $availableBackups],
                    'explanation' => "Only {$availableBackups} healthy backup vehicle(s) currently available for emergency dispatch.",
                    'suggested_action' => 'Expedite maintenance on pending vehicles or keep standby unit unassigned during peak hours.',
                    'priority' => 'high',
                ]
            );
        }

        // 5. Route Risk Recommendation (active road closures)
        $closures = RoadClosure::with('barangay')->where('status', 'active')->get();
        foreach ($closures as $closure) {
            $generated[] = DssRecommendation::updateOrCreate(
                [
                    'type' => 'route_risk',
                    'barangay_id' => $closure->barangay_id,
                    'status' => 'pending',
                ],
                [
                    'title' => "Route Risk in {$closure->barangay?->name}: {$closure->title}",
                    'affected_entity_type' => 'road_closure',
                    'affected_entity_id' => $closure->id,
                    'supporting_data' => ['closure_type' => $closure->closure_type, 'start_date' => $closure->start_date],
                    'explanation' => "Active {$closure->closure_type} reported: {$closure->description}",
                    'suggested_action' => $closure->alternative_route_notes ?: 'Use small truck or assign accessible perimeter drop-off point.',
                    'priority' => 'high',
                ]
            );
        }

        return $generated;
    }
}
