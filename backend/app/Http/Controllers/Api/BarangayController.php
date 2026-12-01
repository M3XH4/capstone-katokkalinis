<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BarangayController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL BARANGAYS
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $query = Barangay::orderBy('id');

        if (!$request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }

        if ($request->filled('route_number')) {
            $query->where('route_number', (int) $request->input('route_number'));
        }

        $barangays = $query->get()->unique('name')->values();

        return response()->json([
            'success' => true,
            'message' => 'Barangays retrieved successfully.',
            'barangays' => $barangays,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ADD BARANGAY (Super Admin / CLENRO)
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:40',
            'route_number' => 'nullable|integer|min:1|max:20',
            'city' => 'nullable|string|max:120',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'description' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalizedName = preg_replace('/\s+/', ' ', trim((string) $request->input('name')));
        $duplicateName = Barangay::whereRaw('LOWER(TRIM(name)) = ?', [strtolower($normalizedName)])->first();
        if ($duplicateName) {
            return response()->json([
                'success' => false,
                'message' => "Duplicate barangay detected: '{$duplicateName->name}' already exists.",
            ], 422);
        }

        $code = trim((string) $request->input('code', ''));
        if ($code === '') {
            $nextId = (Barangay::max('id') ?? 0) + 1;
            $code = sprintf('CDO-BRGY-%02d', $nextId);
        } else {
            $dupCode = Barangay::whereRaw('LOWER(TRIM(code)) = ?', [strtolower($code)])->first();
            if ($dupCode) {
                return response()->json([
                    'success' => false,
                    'message' => "Duplicate barangay code '{$code}' already exists.",
                ], 422);
            }
        }

        $barangay = Barangay::create([
            'name' => $normalizedName,
            'code' => strtoupper($code),
            'route_number' => $request->input('route_number'),
            'city' => $request->input('city', 'Cagayan de Oro City'),
            'latitude' => $request->input('latitude', 8.4800),
            'longitude' => $request->input('longitude', 124.6500),
            'description' => $request->input('description'),
            'is_active' => true,
        ]);

        try {
            ActivityLog::record('barangay.created', "Added barangay {$barangay->name} (Route " . ($barangay->route_number ?? 'Unassigned') . ').', $barangay);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Barangay {$barangay->name} added successfully.",
            'barangay' => $barangay,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE BARANGAY
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $barangay = Barangay::find($id);
        if (!$barangay) {
            return response()->json([
                'success' => false,
                'message' => 'Barangay not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:120',
            'code' => 'sometimes|nullable|string|max:40',
            'route_number' => 'sometimes|nullable|integer|min:1|max:20',
            'city' => 'sometimes|nullable|string|max:120',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'description' => 'sometimes|nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->has('name')) {
            $normalizedName = preg_replace('/\s+/', ' ', trim((string) $request->input('name')));
            $dup = Barangay::where('id', '!=', $barangay->id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($normalizedName)])
                ->first();
            if ($dup) {
                return response()->json([
                    'success' => false,
                    'message' => "Another barangay named '{$dup->name}' already exists.",
                ], 422);
            }
            $barangay->name = $normalizedName;
        }

        foreach (['code', 'route_number', 'city', 'latitude', 'longitude', 'description', 'is_active'] as $field) {
            if ($request->has($field)) {
                $barangay->{$field} = $request->input($field);
            }
        }

        $barangay->save();

        try {
            ActivityLog::record('barangay.updated', "Updated barangay {$barangay->name}.", $barangay);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => 'Barangay updated successfully.',
            'barangay' => $barangay,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DEACTIVATE BARANGAY (Preserve historical records)
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $barangay = Barangay::find($id);
        if (!$barangay) {
            return response()->json([
                'success' => false,
                'message' => 'Barangay not found.',
            ], 404);
        }

        $barangay->is_active = false;
        $barangay->save();

        try {
            ActivityLog::record('barangay.deactivated', "Deactivated barangay {$barangay->name}.", $barangay);
        } catch (\Throwable) {}

        return response()->json([
            'success' => true,
            'message' => "Barangay {$barangay->name} deactivated.",
            'barangay' => $barangay,
        ]);
    }
}
