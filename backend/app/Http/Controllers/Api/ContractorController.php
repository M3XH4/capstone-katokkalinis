<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Contractor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ContractorController extends Controller
{
    /**
     * Display a listing of contractors.
     */
    public function index()
    {
        $contractors = Contractor::with([
                'contracts',
                'trucks:id,truck_number,plate_number,truck_type,status,contractor_id,driver_id',
                'trucks.driver:id,name',
            ])
            ->withCount('trucks')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Contractors retrieved successfully.',
            'data' => $contractors,
        ]);
    }

    /**
     * Store a newly created contractor.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contractor_code' => 'required|string|max:50|unique:contractors,contractor_code',
            'company_name' => 'required|string|max:255',
            'type' => 'nullable|string|max:80',
            'assigned_sector' => 'nullable|string|max:160',
            'fleet_size' => 'nullable|integer|min:0|max:1000',
            'sla_rate' => 'nullable|string|max:30',
            'contact_person' => 'required|string|max:255',
            'contact_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'status' => 'required|in:active,inactive,suspended,under_audit,standby',
            'contract_expiry' => 'nullable|string|max:40',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $contractor = Contractor::create([
            'contractor_code' => $request->contractor_code,
            'company_name' => $request->company_name,
            'type' => $request->type,
            'assigned_sector' => $request->assigned_sector ?: 'Urban Core (Barangays 1–40)',
            'fleet_size' => $request->filled('fleet_size') ? (int) $request->fleet_size : null,
            'sla_rate' => $request->sla_rate ?: '98.0%',
            'contact_person' => $request->contact_person,
            'contact_number' => $request->contact_number,
            'email' => $request->email,
            'address' => $request->address,
            'status' => $request->status,
            'contract_expiry' => $request->contract_expiry,
            'description' => $request->description,
        ]);

        ActivityLog::record(
            'contractor.created',
            "Added contractor {$contractor->company_name} ({$contractor->contractor_code}).",
            $contractor
        );

        return response()->json([
            'success' => true,
            'message' => 'Contractor created successfully.',
            'data' => $contractor->load(['contracts', 'trucks:id,truck_number,plate_number,truck_type,status,contractor_id,driver_id'])->loadCount('trucks'),
        ], 201);
    }

    /**
     * Display the specified contractor.
     */
    public function show($id)
    {
        $contractor = Contractor::with([
            'contracts',
            'trucks:id,truck_number,plate_number,truck_type,status,contractor_id,driver_id',
            'trucks.driver:id,name',
        ])->withCount('trucks')->find($id);

        if (!$contractor) {
            return response()->json([
                'success' => false,
                'message' => 'Contractor not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Contractor retrieved successfully.',
            'data' => $contractor,
        ]);
    }

    /**
     * Update the specified contractor.
     */
    public function update(Request $request, $id)
    {
        $contractor = Contractor::find($id);

        if (!$contractor) {
            return response()->json([
                'success' => false,
                'message' => 'Contractor not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'contractor_code' => 'required|string|max:50|unique:contractors,contractor_code,' . $id,
            'company_name' => 'required|string|max:255',
            'type' => 'nullable|string|max:80',
            'assigned_sector' => 'nullable|string|max:160',
            'fleet_size' => 'nullable|integer|min:0|max:1000',
            'sla_rate' => 'nullable|string|max:30',
            'contact_person' => 'required|string|max:255',
            'contact_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'status' => 'required|in:active,inactive,suspended,under_audit,standby',
            'contract_expiry' => 'nullable|string|max:40',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $contractor->update([
            'contractor_code' => $request->contractor_code,
            'company_name' => $request->company_name,
            'type' => $request->type ?? $contractor->type,
            'assigned_sector' => $request->assigned_sector ?: ($contractor->assigned_sector ?: 'Urban Core (Barangays 1–40)'),
            'fleet_size' => $request->filled('fleet_size') ? (int) $request->fleet_size : $contractor->fleet_size,
            'sla_rate' => $request->sla_rate ?? $contractor->sla_rate,
            'contact_person' => $request->contact_person,
            'contact_number' => $request->contact_number,
            'email' => $request->email,
            'address' => $request->address,
            'status' => $request->status,
            'contract_expiry' => $request->contract_expiry ?? $contractor->contract_expiry,
            'description' => $request->description,
        ]);

        ActivityLog::record(
            'contractor.updated',
            "Updated contractor {$contractor->company_name} ({$contractor->contractor_code}).",
            $contractor
        );

        return response()->json([
            'success' => true,
            'message' => 'Contractor updated successfully.',
            'data' => $contractor->fresh()->load(['contracts', 'trucks:id,truck_number,plate_number,truck_type,status,contractor_id,driver_id'])->loadCount('trucks'),
        ]);
    }

    /**
     * Remove the specified contractor.
     */
    public function destroy($id)
    {
        $contractor = Contractor::find($id);

        if (!$contractor) {
            return response()->json([
                'success' => false,
                'message' => 'Contractor not found.',
            ], 404);
        }

        $name = $contractor->company_name;
        $contractor->delete();

        ActivityLog::record(
            'contractor.deleted',
            "Deleted contractor {$name}."
        );

        return response()->json([
            'success' => true,
            'message' => 'Contractor deleted successfully.',
        ]);
    }
}
