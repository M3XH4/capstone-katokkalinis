<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Models\Violation;
use Illuminate\Http\Request;

class ViolationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET VIOLATIONS
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Violation::with(['vendor', 'inspection'])->latest();

        $user->loadMissing('roles:id,name');
        $roleNames = $user->roles->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();
        $isStaff = !empty(array_intersect($roleNames, ['super_admin', 'admin', 'barangay_admin', 'inspector']));
        $isVendor = in_array('vendor', $roleNames, true);

        if (!$isStaff && !$isVendor) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Violations are restricted to market vendors and sanitation administrators/inspectors.',
            ], 403);
        }

        if ($isVendor && !$isStaff) {
            $vendor = Vendor::where('user_id', $user->id)->first();
            if ($vendor) {
                $query->where('vendor_id', $vendor->id);
            } else {
                return response()->json([
                    'success' => true,
                    'violations' => [],
                ]);
            }
        } elseif ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        }

        $violations = $query->get();

        return response()->json([
            'success' => true,
            'message' => 'Violations retrieved successfully.',
            'violations' => $violations,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | STORE VIOLATION (Inspector Violation Recording & Monitoring)
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
    {
        $user = $request->user();
        $isAuthorized = $user && $user->roles()->whereIn('name', ['inspector', 'super_admin'])->exists();

        if (!$isAuthorized) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only authorized City Sanitation Inspectors may record violations.',
            ], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'vendor_id' => 'required|exists:vendors,id',
            'inspection_id' => 'nullable|exists:inspections,id',
            'violation_type' => 'required|string|max:255',
            'description' => 'required|string',
            'penalty' => 'nullable|string|max:255',
            'corrective_action' => 'nullable|string',
            'status' => 'nullable|in:pending,resolved,appealed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check violation information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $recentDuplicate = Violation::where('vendor_id', $request->vendor_id)
            ->where('violation_type', $request->violation_type)
            ->where('description', $request->description)
            ->where('created_at', '>=', now()->subSeconds(60))
            ->first();

        if ($recentDuplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Duplicate violation submission detected. Please wait before submitting again.',
                'violation' => $recentDuplicate,
            ], 409);
        }

        $violation = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $user) {
            $v = Violation::create([
                'vendor_id' => $request->vendor_id,
                'inspection_id' => $request->inspection_id,
                'violation_type' => $request->violation_type,
                'description' => $request->description,
                'penalty' => $request->penalty ?? 'Official Warning',
                'corrective_action' => $request->corrective_action,
                'status' => $request->status ?? 'pending',
            ]);

            \App\Services\VendorComplianceService::recalculateForVendor(
                $request->vendor_id,
                $user->id,
                "Sanitation violation recorded: {$v->violation_type}"
            );

            return $v;
        });

        $violation->load(['vendor', 'inspection']);

        \App\Models\ActivityLog::record(
            'violation.recorded',
            "Inspector {$user->name} recorded violation [{$violation->violation_type}] for vendor #{$violation->vendor_id} ({$violation->vendor?->business_name}).",
            $violation
        );

        return response()->json([
            'success' => true,
            'message' => 'Sanitation violation recorded successfully.',
            'violation' => $violation,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | RESOLVE OR UPDATE SANITATION VIOLATION STATUS
    |--------------------------------------------------------------------------
    */
    public function resolve(Request $request, $id)
    {
        $user = $request->user();
        $isAuthorized = $user && $user->roles()->whereIn('name', ['inspector', 'super_admin'])->exists();
        if (!$isAuthorized) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only Super Admins or Inspectors may resolve violations.',
            ], 403);
        }

        $violation = Violation::with(['vendor', 'inspection'])->find($id);
        if (!$violation) {
            return response()->json([
                'success' => false,
                'message' => 'Violation not found.',
            ], 404);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'status' => 'sometimes|in:pending,resolved,appealed',
            'resolution_notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Invalid violation resolution payload.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $nextStatus = $request->input('status', 'resolved');
        $violation->status = $nextStatus;
        if ($request->filled('resolution_notes')) {
            $violation->resolution_notes = $request->input('resolution_notes');
        }
        if ($request->filled('corrective_action')) {
            $violation->corrective_action = $request->input('corrective_action');
        }
        if ($nextStatus === 'resolved') {
            $violation->resolved_by = $user->id;
            $violation->resolved_at = now();
        }
        $violation->save();

        \App\Services\VendorComplianceService::recalculateForVendor(
            $violation->vendor_id,
            $user->id,
            "Violation #{$violation->id} status updated to {$nextStatus}"
        );

        \App\Models\ActivityLog::record(
            'violation.resolved',
            "Updated violation #{$violation->id} status to {$nextStatus}.",
            $violation
        );

        return response()->json([
            'success' => true,
            'message' => 'Violation updated successfully.',
            'violation' => $violation->fresh(['vendor', 'inspection']),
        ]);
    }
}
