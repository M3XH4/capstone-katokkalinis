<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Report;
use App\Support\SafeImageUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL REPORTS
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $query = Report::with([
            'user:id,name,email,avatar,role_avatars',
            'user.roles:id,name',
            'barangay:id,name',
        ])->latest();

        /*
        |--------------------------------------------------------------------------
        | BARANGAY-LEVEL SCOPING (Limitation 3 & Scope C)
        |--------------------------------------------------------------------------
        | Barangay officials (role 'admin') may only view reports and backlogs for
        | their assigned barangay. Super Admin (CLENRO) retains citywide oversight.
        */
        $user = $request->user();
        $isStaff = false;
        if ($user) {
            $user->loadMissing('roles:id,name');
            $roleNames = $user->roles->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();
            $isSuperAdmin = in_array('super_admin', $roleNames, true);
            $isBarangayScopedAdmin = in_array('admin', $roleNames, true) || in_array('barangay_admin', $roleNames, true);
            $isStaff = $isSuperAdmin || $isBarangayScopedAdmin || in_array('inspector', $roleNames, true) || in_array('driver', $roleNames, true);

            if ($isBarangayScopedAdmin && !$isSuperAdmin && $user->barangay_id) {
                $query->where('barangay_id', $user->barangay_id);
            } elseif (!$isStaff) {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                    if ($user->barangay_id) {
                        $q->orWhere('barangay_id', $user->barangay_id);
                    }
                });
            }
        }

        /*
        |--------------------------------------------------------------------------
        | FILTER BY USER (My Reports)
        |--------------------------------------------------------------------------
        */
        if ($request->boolean('my_reports') && $request->user()) {
            $query->where('user_id', $request->user()->id);
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        /*
        |--------------------------------------------------------------------------
        | FILTER BY STATUS
        |--------------------------------------------------------------------------
        */

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        /*
        |--------------------------------------------------------------------------
        | SEARCH
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");
            });
        }

        $reports = $query->get();

        if (!$isStaff) {
            $reports->each(function ($rep) use ($user) {
                if ($rep->relationLoaded('user') && $rep->user && (!$user || $rep->user->id !== $user->id)) {
                    $rep->user->makeHidden(['email']);
                }
            });
        }

        return response()->json([
            'success' => true,
            'reports' => $reports,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | STORE REPORT
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'category' => 'nullable|string|max:100',
            'description' => 'required|string',
            'location' => 'nullable|string|max:255',
            'barangay_id' => 'required_without:barangay_name|nullable|exists:barangays,id',
            'barangay_name' => 'required_without:barangay_id|nullable|string|max:120',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'image' => 'nullable',
            'photo' => 'nullable',
            'image_url' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check the report information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $imagePath = null;
        try {
            if ($request->hasFile('image')) {
                $imagePath = SafeImageUpload::storeUploadedFile($request->file('image'), 'reports', 'report', 'image');
            } elseif ($request->hasFile('photo')) {
                $imagePath = SafeImageUpload::storeUploadedFile($request->file('photo'), 'reports', 'report', 'photo');
            } else {
                $rawImage = $request->input('image') ?? $request->input('image_url');
                if (is_string($rawImage) && trim($rawImage) !== '') {
                    if (str_starts_with(trim($rawImage), 'data:image/')) {
                        $imagePath = SafeImageUpload::storeBase64Image($rawImage, 'reports', 'report', 'image');
                    } else {
                        $sanitizedUrl = SafeImageUpload::sanitizeImageUrl($rawImage);
                        if ($sanitizedUrl === null) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Invalid report image URL.',
                                'errors' => ['image' => ['Image must be a valid JPEG/PNG/WEBP upload, base64 data URI, or HTTP(S) URL.']],
                            ], 422);
                        }
                        $imagePath = $sanitizedUrl;
                    }
                }
            }
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid image upload.',
                'errors' => $e->errors(),
            ], 422);
        }

        if ($request->user()) {
            $recentDup = Report::where('user_id', $request->user()->id)
                ->where('title', $request->title)
                ->where('description', $request->description)
                ->where('created_at', '>=', now()->subSeconds(60))
                ->first();
            if ($recentDup) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duplicate report submission detected. Your previous report is already recorded.',
                    'report' => $recentDup,
                ], 409);
            }
        }

        $resolvedBarangayId = $request->barangay_id;
        if (!$resolvedBarangayId && $request->filled('barangay_name')) {
            $cleanBrgyName = preg_replace('/\s+/', ' ', trim((string) $request->input('barangay_name')));
            $existingBrgy = \App\Models\Barangay::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($cleanBrgyName)])->first();
            if ($existingBrgy) {
                $resolvedBarangayId = $existingBrgy->id;
            } else {
                $slug = strtoupper(\Illuminate\Support\Str::slug($cleanBrgyName, '-'));
                $baseCode = 'BRGY-' . substr($slug ?: 'CUSTOM', 0, 18);
                $code = $baseCode;
                $suffix = 2;
                while (\App\Models\Barangay::where('code', $code)->exists()) {
                    $code = "{$baseCode}-{$suffix}";
                    $suffix++;
                }
                $createdBrgy = \App\Models\Barangay::create([
                    'name' => $cleanBrgyName,
                    'code' => $code,
                    'city' => 'Cagayan de Oro City',
                    'latitude' => $request->filled('latitude') ? $request->input('latitude') : null,
                    'longitude' => $request->filled('longitude') ? $request->input('longitude') : null,
                    'description' => 'Expanded CDO Barangay',
                    'is_active' => true,
                ]);
                BarangayController::clearBarangayCaches();
                $resolvedBarangayId = $createdBrgy->id;
            }
        }

        $report = Report::create([
            'user_id' => $request->user() ? $request->user()->id : null,
            'barangay_id' => $resolvedBarangayId,
            'title' => $request->title,
            'description' => $request->description,
            'location' => $request->location,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'image' => $imagePath,
            'status' => 'pending',
        ]);

        $report->load([
            'user:id,name,email,avatar',
            'barangay:id,name',
        ]);

        ActivityLog::record(
            'report.created',
            "New report #{$report->id} ({$report->title}) submitted.",
            $report
        );

        return response()->json([
            'success' => true,
            'message' => 'Report submitted successfully.',
            'report' => $report,
        ], 201);
    }



    /*
    |--------------------------------------------------------------------------
    | GET SINGLE REPORT
    |--------------------------------------------------------------------------
    */

    public function show(Request $request, $id)
    {
        $report = Report::with([
            'user:id,name,email,avatar',
            'barangay:id,name',
        ])->find($id);

        if (!$report) {
            return response()->json([
                'success' => false,
                'message' => 'Report not found.',
            ], 404);
        }

        $caller = $request->user();
        if ($caller && $caller->barangay_id) {
            $caller->loadMissing('roles:id,name');
            $isSuperAdmin = $caller->roles->contains('name', 'super_admin');
            $isBarangayAdmin = $caller->roles->whereIn('name', ['admin', 'barangay_admin'])->isNotEmpty();
            if ($isBarangayAdmin && !$isSuperAdmin && (int) $report->barangay_id !== (int) $caller->barangay_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access Denied: You can only view reports within your assigned barangay.',
                ], 403);
            }
        }

        return response()->json([
            'success' => true,
            'report' => $report,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE REPORT STATUS
    |--------------------------------------------------------------------------
    */

    public function updateStatus(Request $request, $id)
    {
        /*
        |--------------------------------------------------------------------------
        | LIMITATION 3 ENFORCEMENT
        |--------------------------------------------------------------------------
        | Barangay-level access is READ-ONLY for reports. Barangay officials cannot
        | resolve or reply to complaints; authority belongs exclusively to CLENRO.
        */
        $user = $request->user();
        if (!$user || !$user->roles()->where('name', 'super_admin')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Barangay-level access is read-only for reports. Status resolution and replies belong exclusively to CLENRO (Super Admin).',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:pending,reviewed,resolved,rejected',
            'admin_notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid report information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $report = Report::find($id);

        if (!$report) {
            return response()->json([
                'success' => false,
                'message' => 'Report not found.',
            ], 404);
        }

        $report->status = $request->status;

        if ($request->has('admin_notes')) {
            $report->admin_notes = $request->admin_notes;
        }

        $report->save();

        $report->load([
            'user:id,name,email',
            'barangay:id,name',
        ]);

        ActivityLog::record(
            'report.status_updated',
            "Set report #{$report->id} ({$report->title}) status to {$report->status}.",
            $report
        );

        return response()->json([
            'success' => true,
            'message' => 'Report updated successfully.',
            'report' => $report,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | DELETE REPORT
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $user = request()->user();
        if (!$user || !$user->roles()->where('name', 'super_admin')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Only CLENRO (Super Admin) may delete reports.',
            ], 403);
        }

        $report = Report::find($id);

        if (!$report) {
            return response()->json([
                'success' => false,
                'message' => 'Report not found.',
            ], 404);
        }

        $title = $report->title;
        $report->delete();

        ActivityLog::record(
            'report.deleted',
            "Deleted report {$title}."
        );

        return response()->json([
            'success' => true,
            'message' => 'Report deleted successfully.',
        ]);
    }
}

