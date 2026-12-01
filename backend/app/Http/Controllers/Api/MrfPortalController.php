<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MrfPortalController extends Controller
{
    /**
     * GET /api/mrf/pending-trips
     * Trips that are dispatched/active and not yet disposed.
     */
    public function pendingTrips(Request $request)
    {
        $trips = DB::table('collection_trips as ct')
            ->leftJoin('trucks as t', 'ct.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->leftJoin('disposal_records as dr', 'ct.id', '=', 'dr.trip_id')
            ->whereIn('ct.status', ['to_dispatch', 'in_transit', 'out_for_collection', 'in_progress', 'exception'])
            ->whereNull('dr.id')
            ->select([
                'ct.id',
                'ct.trip_code',
                'ct.trip_qr_code',
                'ct.status',
                'ct.collection_date',
                'ct.disposal_destination',
                'ct.final_destination_type',
                'ct.latest_capacity_pct',
                'ct.is_full',
                'ct.started_at',
                't.truck_number',
                't.plate_number',
                't.capacity_tons',
                'd.name as driver_name',
                'b.name as barangay_name',
                'b.route_number',
            ])
            ->orderBy('ct.collection_date', 'desc')
            ->orderBy('ct.started_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'pending_trips' => $trips,
            'count' => $trips->count(),
        ]);
    }

    /**
     * POST /api/mrf/scan-trip-qr
     * Scan trip QR (or trip code) at MRF/Landfill to verify arriving truck.
     */
    public function scanTripQr(Request $request)
    {
        $qrInput = trim((string) ($request->input('trip_qr_code') ?? $request->input('qr_code') ?? ''));
        if ($qrInput === '') {
            return response()->json([
                'success' => false,
                'message' => 'Trip QR code is required.',
            ], 422);
        }

        $trip = DB::table('collection_trips as ct')
            ->leftJoin('trucks as t', 'ct.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->leftJoin('dss_routes as r', 'b.route_number', '=', 'r.route_number')
            ->where(function ($q) use ($qrInput) {
                $q->where('ct.trip_qr_code', $qrInput)
                  ->orWhere('ct.trip_code', $qrInput);
            })
            ->select([
                'ct.id',
                'ct.trip_code',
                'ct.trip_qr_code',
                'ct.status',
                'ct.collection_date',
                'ct.disposal_destination',
                'ct.final_destination_type',
                'ct.latest_capacity_pct',
                'ct.crew_names',
                't.truck_number',
                't.plate_number',
                't.capacity_tons',
                'd.name as driver_name',
                'b.name as barangay_name',
                'b.route_number',
                'r.route_code',
                'r.name as route_name',
            ])
            ->first();

        if (! $trip) {
            return response()->json([
                'success' => false,
                'message' => 'No trip found with this QR code. Verify the code and try again.',
            ], 404);
        }

        $disposed = DB::table('disposal_records')->where('trip_id', $trip->id)->first();
        if ($disposed) {
            return response()->json([
                'success' => false,
                'message' => 'This trip has already been disposed/verified.',
                'trip' => $trip,
                'disposal' => $disposed,
            ], 422);
        }

        $checkpoints = DB::table('checkpoint_qr_scans')->where('trip_id', $trip->id)->count();
        $rejections = DB::table('collection_rejection_audits')->where('trip_id', $trip->id)->count();

        return response()->json([
            'success' => true,
            'message' => "Trip {$trip->trip_code} verified. Ready for weighbridge recording.",
            'trip' => $trip,
            'checkpoints_scanned' => $checkpoints,
            'rejections_recorded' => $rejections,
        ]);
    }

    /**
     * POST /api/mrf/record-weighbridge
     * Record weighbridge data and complete the trip.
     */
    public function recordWeighbridge(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_id' => 'required|integer|exists:collection_trips,id',
            'destination_name' => 'nullable|string|max:150',
            'destination_type' => 'nullable|in:sanitary_landfill,mrf,transfer_station,other',
            'gross_weight_kg' => 'required|numeric|min:0|max:80000',
            'tare_weight_kg' => 'required|numeric|min:0|max:80000',
            'status' => 'nullable|in:verified,exception',
            'exception_reason' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:500',
            'remarks' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $tripId = (int) $request->input('trip_id');
        $trip = DB::table('collection_trips')->where('id', $tripId)->first();

        if (! $trip) {
            return response()->json(['success' => false, 'message' => 'Trip not found.'], 404);
        }

        $existing = DB::table('disposal_records')->where('trip_id', $tripId)->first();
        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'A disposal record already exists for this trip.',
                'disposal_id' => $existing->id,
            ], 422);
        }

        $gross = (float) $request->input('gross_weight_kg');
        $tare = (float) $request->input('tare_weight_kg');
        if ($tare > $gross) {
            return response()->json([
                'success' => false,
                'message' => 'Tare weight cannot exceed gross weight.',
            ], 422);
        }

        $net = max(0, round($gross - $tare, 2));
        $netTons = round($net / 1000, 3);

        // Soft upper bound check against truck capacity (1.5x buffer for compactor compression variance)
        $truck = DB::table('trucks')->where('id', $trip->truck_id)->first();
        $maxAllowedKg = $truck && $truck->capacity_tons ? ((float) $truck->capacity_tons * 1500) : null;
        if ($maxAllowedKg && $net > $maxAllowedKg) {
            return response()->json([
                'success' => false,
                'message' => "Recorded net weight ({$net} kg) exceeds truck capacity ({$truck->capacity_tons} tons). Please verify weighbridge readings.",
            ], 422);
        }

        $status = $request->input('status', 'verified');
        $destType = $request->input('destination_type', $trip->final_destination_type ?? 'sanitary_landfill');
        $destName = $request->input('destination_name') ?: ($trip->disposal_destination ?: 'Sanitary Landfill');
        $remarks = $request->input('notes') ?? $request->input('remarks');

        $disposalId = DB::transaction(function () use ($request, $trip, $gross, $tare, $net, $netTons, $status, $destType, $destName, $remarks) {
            $disposalId = DB::table('disposal_records')->insertGetId([
                'trip_id' => $trip->id,
                'truck_id' => $trip->truck_id,
                'mrf_staff_id' => auth()->id(),
                'destination_name' => $destName,
                'trip_qr_scanned' => $trip->trip_qr_code,
                'gross_weight_kg' => $gross,
                'tare_weight_kg' => $tare,
                'net_weight_kg' => $net,
                'status' => $status,
                'exception_reason' => $request->input('exception_reason'),
                'remarks' => $remarks,
                'weighed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $tripUpdate = [
                'disposal_destination' => $destName,
                'final_destination_type' => $destType,
                'updated_at' => now(),
            ];

            if ($status === 'verified') {
                $tripUpdate['status'] = 'completed';
                $tripUpdate['completed_at'] = now();
            } else {
                $tripUpdate['status'] = 'exception';
            }

            DB::table('collection_trips')->where('id', $trip->id)->update($tripUpdate);

            if ($status === 'verified') {
                DB::table('trucks')->where('id', $trip->truck_id)->increment('total_trips_completed');
                DB::table('trucks')->where('id', $trip->truck_id)->update(['status' => 'available']);
            }

            try {
                ActivityLog::record(
                    'disposal.recorded',
                    "Weighbridge record for trip {$trip->trip_code}: Net {$netTons} tons ({$status}).",
                    ['trip_id' => $trip->id, 'disposal_id' => $disposalId, 'net_tons' => $netTons]
                );
            } catch (\Throwable) {}

            return $disposalId;
        });

        return response()->json([
            'success' => true,
            'message' => "Trip {$trip->trip_code} weighbridge recorded ({$netTons} tons).",
            'disposal_id' => $disposalId,
            'net_weight_kg' => $net,
            'net_weight_tons' => $netTons,
            'trip_status' => $status === 'verified' ? 'completed' : 'exception',
        ], 201);
    }

    /**
     * GET /api/mrf/transactions
     * List recent disposal/weighbridge transactions.
     */
    public function transactions(Request $request)
    {
        $records = DB::table('disposal_records as dr')
            ->join('collection_trips as ct', 'dr.trip_id', '=', 'ct.id')
            ->leftJoin('trucks as t', 'dr.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('users as mrf', 'dr.mrf_staff_id', '=', 'mrf.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->select([
                'dr.id',
                'dr.trip_id',
                'ct.trip_code',
                'ct.collection_date',
                'b.name as barangay_name',
                't.truck_number',
                't.plate_number',
                'd.name as driver_name',
                'dr.destination_name',
                'ct.final_destination_type as destination_type',
                'dr.gross_weight_kg',
                'dr.tare_weight_kg',
                'dr.net_weight_kg',
                DB::raw('ROUND(COALESCE(dr.net_weight_kg, 0) / 1000, 3) as net_weight_tons'),
                'dr.status',
                'dr.remarks',
                'dr.weighed_at',
                'mrf.name as verified_by',
            ])
            ->orderBy('dr.weighed_at', 'desc')
            ->limit(100)
            ->get();

        $totalNetTons = $records->sum('net_weight_tons');

        return response()->json([
            'success' => true,
            'transactions' => $records,
            'total_net_tons' => round($totalNetTons, 3),
            'count' => $records->count(),
        ]);
    }

    /**
     * GET /api/mrf/transactions/{id}
     */
    public function showTransaction(Request $request, $id)
    {
        $record = DB::table('disposal_records as dr')
            ->join('collection_trips as ct', 'dr.trip_id', '=', 'ct.id')
            ->leftJoin('trucks as t', 'dr.truck_id', '=', 't.id')
            ->leftJoin('users as d', 'ct.driver_id', '=', 'd.id')
            ->leftJoin('users as mrf', 'dr.mrf_staff_id', '=', 'mrf.id')
            ->leftJoin('barangays as b', 'ct.barangay_id', '=', 'b.id')
            ->where('dr.id', $id)
            ->select([
                'dr.*',
                DB::raw('ROUND(COALESCE(dr.net_weight_kg, 0) / 1000, 3) as net_weight_tons'),
                'ct.trip_code', 'ct.trip_qr_code', 'ct.collection_date', 'ct.crew_names', 'ct.final_destination_type as destination_type',
                'b.name as barangay_name',
                't.truck_number', 't.plate_number', 't.capacity_tons',
                'd.name as driver_name',
                'mrf.name as verified_by',
            ])
            ->first();

        if (! $record) {
            return response()->json(['success' => false, 'message' => 'Transaction not found.'], 404);
        }

        return response()->json(['success' => true, 'transaction' => $record]);
    }
}
