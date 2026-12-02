<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Barangay;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class BarangayController extends Controller
{
    public const CACHE_KEY_ACTIVE = 'katok_barangays_active_v2';
    public const CACHE_KEY_LEGACY = 'katok_barangays_unique_v1';

    /**
     * Clear cached barangay payloads after mutations.
     */
    public static function clearBarangayCaches(): void
    {
        Cache::forget(self::CACHE_KEY_ACTIVE);
        Cache::forget(self::CACHE_KEY_LEGACY);
        Cache::forget('analytics_overview_payload_v2');
        Cache::forget('analytics_overview_payload_v1');
    }

    /**
     * List barangays.
     * - Public dropdowns call GET /api/barangays (returns active barangays, cached).
     * - Management UI calls GET /api/barangays?include_inactive=1&with_counts=1.
     */
    public function index(Request $request): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive') || $request->boolean('all');
        $withCounts = $request->boolean('with_counts');
        $fresh = $request->boolean('fresh') || app()->environment('testing');

        $fetch = function () use ($includeInactive, $withCounts) {
            $query = Barangay::query();

            if (!$includeInactive) {
                $query->where('is_active', true);
            }

            if ($withCounts) {
                $query->withCount(['vendors', 'collectionSchedules', 'collectionRoutes', 'reports']);
            }

            return $query
                ->orderBy('id')
                ->get()
                ->unique(fn (Barangay $b) => mb_strtolower(trim($b->name)))
                ->sort(function (Barangay $a, Barangay $b) {
                    $aPilot = preg_match('/^Barangay\s+(\d+)$/i', trim($a->name), $am) ? (int) $am[1] : null;
                    $bPilot = preg_match('/^Barangay\s+(\d+)$/i', trim($b->name), $bm) ? (int) $bm[1] : null;

                    if ($aPilot !== null && $bPilot !== null) {
                        return $aPilot <=> $bPilot;
                    }
                    if ($aPilot !== null) {
                        return -1;
                    }
                    if ($bPilot !== null) {
                        return 1;
                    }

                    return strnatcasecmp($a->name, $b->name);
                })
                ->values();
        };

        $canUseCache = !$fresh && !$includeInactive && !$withCounts;
        $barangays = $canUseCache
            ? Cache::remember(self::CACHE_KEY_ACTIVE, 300, $fetch)
            : $fetch();

        $response = response()->json([
            'success' => true,
            'message' => 'Barangays retrieved successfully.',
            'barangays' => $barangays,
        ]);

        if ($canUseCache) {
            $response->header('Cache-Control', 'public, max-age=300');
        }

        return $response;
    }

    /**
     * Create a new barangay (supports barangays outside the initial 1-40 pilot set).
     */
    public function store(Request $request): JsonResponse
    {
        $input = $request->all();
        if (isset($input['code']) && is_string($input['code'])) {
            $trimmedCode = strtoupper(trim($input['code']));
            $input['code'] = $trimmedCode !== '' ? $trimmedCode : null;
        }

        $validator = Validator::make($input, [
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:40|unique:barangays,code',
            'city' => 'nullable|string|max:120',
            'zone_name' => 'nullable|string|max:120',
            'puroks' => 'nullable',
            'historical_daily_tons' => 'nullable|numeric|min:0|max:500',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $name = preg_replace('/\s+/', ' ', trim((string) $request->input('name')));
        $duplicate = Barangay::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->first();
        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => "Barangay \"{$duplicate->name}\" already exists.",
                'errors' => ['name' => ["Barangay \"{$duplicate->name}\" already exists."]],
            ], 422);
        }

        $zoneName = $request->filled('zone_name')
            ? preg_replace('/\s+/', ' ', trim((string) $request->input('zone_name')))
            : null;
        if ($zoneName !== null && $zoneName !== '') {
            $dupZone = Barangay::whereRaw('LOWER(TRIM(zone_name)) = ?', [mb_strtolower($zoneName)])->first();
            if ($dupZone) {
                $msg = "Zone \"{$zoneName}\" is already assigned to {$dupZone->name}. Duplicate zones are not allowed.";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['zone_name' => [$msg]],
                ], 422);
            }
        }

        [$parsedPuroks, $dupPurokErr] = $this->parseAndValidatePuroks($request->input('puroks'), null);
        if ($dupPurokErr !== null) {
            return $dupPurokErr;
        }

        $rawCode = trim((string) $request->input('code', ''));
        $code = $rawCode !== '' ? strtoupper($rawCode) : $this->generateUniqueCode($name);

        [$barangay, $adminUser, $defaultPassword] = DB::transaction(function () use ($request, $name, $code, $zoneName, $parsedPuroks) {
            $brgy = Barangay::create([
                'name' => $name,
                'code' => $code,
                'city' => trim((string) $request->input('city', '')) ?: 'Cagayan de Oro City',
                'zone_name' => $zoneName,
                'puroks' => $parsedPuroks,
                'historical_daily_tons' => $request->filled('historical_daily_tons') ? round((float) $request->input('historical_daily_tons'), 2) : null,
                'latitude' => $request->filled('latitude') ? $request->input('latitude') : null,
                'longitude' => $request->filled('longitude') ? $request->input('longitude') : null,
                'description' => $request->filled('description') ? trim((string) $request->input('description')) : 'Expanded CDO Barangay',
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            $slug = Str::slug($brgy->name, '') ?: 'barangay';
            $baseEmail = "brgy.{$slug}@katokkalinis.com";
            $email = $baseEmail;
            $suffix = 2;
            while (User::where('email', $email)->exists()) {
                $email = "brgy.{$slug}{$suffix}@katokkalinis.com";
                $suffix++;
            }

            $defaultPassword = 'Brgy@' . strtoupper(Str::random(6));

            $adminUser = User::create([
                'name' => "{$brgy->name} Administrator",
                'email' => $email,
                'password' => Hash::make($defaultPassword),
                'barangay_id' => $brgy->id,
                'joined_at' => now(),
            ]);

            $brgyAdminRole = Role::firstOrCreate(
                ['name' => 'barangay_admin'],
                ['description' => 'Barangay Administrator']
            );
            $adminUser->roles()->sync([$brgyAdminRole->id]);

            return [$brgy, $adminUser, $defaultPassword];
        });

        self::clearBarangayCaches();

        ActivityLog::record(
            'barangay.created',
            "Added barangay {$barangay->name} ({$barangay->code}) in {$barangay->city} and generated Barangay Admin account ({$adminUser->email}).",
            $barangay
        );

        return response()->json([
            'success' => true,
            'message' => "Barangay \"{$barangay->name}\" added and Barangay Admin account generated.",
            'barangay' => $barangay,
            'generated_account' => [
                'id' => $adminUser->id,
                'name' => $adminUser->name,
                'email' => $adminUser->email,
                'default_password' => $defaultPassword,
                'role' => 'barangay_admin',
                'barangay_id' => $barangay->id,
            ],
        ], 201);
    }

    /**
     * Update an existing barangay's details, coordinates, or active status.
     */
    public function update(Request $request, int $id): JsonResponse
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
            'code' => "nullable|string|max:40|unique:barangays,code,{$id}",
            'city' => 'nullable|string|max:120',
            'zone_name' => 'nullable|string|max:120',
            'puroks' => 'nullable',
            'historical_daily_tons' => 'nullable|numeric|min:0|max:500',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->has('name')) {
            $name = preg_replace('/\s+/', ' ', trim((string) $request->input('name')));
            $duplicate = Barangay::where('id', '!=', $id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->first();
            if ($duplicate) {
                return response()->json([
                    'success' => false,
                    'message' => "Another barangay named \"{$duplicate->name}\" already exists.",
                    'errors' => ['name' => ["Another barangay named \"{$duplicate->name}\" already exists."]],
                ], 422);
            }
            $barangay->name = $name;
        }

        if ($request->has('zone_name')) {
            $zoneName = $request->filled('zone_name')
                ? preg_replace('/\s+/', ' ', trim((string) $request->input('zone_name')))
                : null;
            if ($zoneName !== null && $zoneName !== '') {
                $dupZone = Barangay::where('id', '!=', $id)
                    ->whereRaw('LOWER(TRIM(zone_name)) = ?', [mb_strtolower($zoneName)])
                    ->first();
                if ($dupZone) {
                    $msg = "Zone \"{$zoneName}\" is already assigned to {$dupZone->name}. Duplicate zones are not allowed.";
                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                        'errors' => ['zone_name' => [$msg]],
                    ], 422);
                }
            }
            $barangay->zone_name = $zoneName;
        }

        if ($request->has('puroks')) {
            [$parsedPuroks, $dupPurokErr] = $this->parseAndValidatePuroks($request->input('puroks'), $id);
            if ($dupPurokErr !== null) {
                return $dupPurokErr;
            }
            $barangay->puroks = $parsedPuroks;
        }

        if ($request->has('historical_daily_tons')) {
            $barangay->historical_daily_tons = $request->filled('historical_daily_tons')
                ? round((float) $request->input('historical_daily_tons'), 2)
                : null;
        }

        if ($request->has('code')) {
            $rawCode = trim((string) $request->input('code', ''));
            $barangay->code = $rawCode !== '' ? strtoupper($rawCode) : ($barangay->code ?: $this->generateUniqueCode($barangay->name));
        }

        if ($request->has('city')) {
            $barangay->city = trim((string) $request->input('city', '')) ?: 'Cagayan de Oro City';
        }

        if ($request->has('latitude')) {
            $barangay->latitude = $request->filled('latitude') ? $request->input('latitude') : null;
        }

        if ($request->has('longitude')) {
            $barangay->longitude = $request->filled('longitude') ? $request->input('longitude') : null;
        }

        if ($request->has('description')) {
            $barangay->description = $request->filled('description') ? trim((string) $request->input('description')) : null;
        }

        if ($request->has('is_active')) {
            $barangay->is_active = $request->boolean('is_active');
        }

        $barangay->save();
        self::clearBarangayCaches();

        ActivityLog::record(
            'barangay.updated',
            "Updated barangay {$barangay->name} ({$barangay->code}).",
            $barangay
        );

        return response()->json([
            'success' => true,
            'message' => "Barangay \"{$barangay->name}\" updated successfully.",
            'barangay' => $barangay,
        ]);
    }

    /**
     * Toggle active/inactive visibility for a barangay.
     */
    public function toggleActive(int $id): JsonResponse
    {
        $barangay = Barangay::find($id);
        if (!$barangay) {
            return response()->json([
                'success' => false,
                'message' => 'Barangay not found.',
            ], 404);
        }

        $barangay->is_active = !$barangay->is_active;
        $barangay->save();
        self::clearBarangayCaches();

        $state = $barangay->is_active ? 'activated' : 'deactivated';
        ActivityLog::record(
            'barangay.status_changed',
            ucfirst($state) . " barangay {$barangay->name} ({$barangay->code}).",
            $barangay
        );

        return response()->json([
            'success' => true,
            'message' => "Barangay \"{$barangay->name}\" {$state}.",
            'barangay' => $barangay,
        ]);
    }

    /**
     * Permanently delete an unused barangay (Super Admin only).
     */
    public function destroy(int $id): JsonResponse
    {
        $barangay = Barangay::withCount(['vendors', 'collectionSchedules', 'collectionRoutes', 'reports'])->find($id);
        if (!$barangay) {
            return response()->json([
                'success' => false,
                'message' => 'Barangay not found.',
            ], 404);
        }

        $linkedTotal = (int) $barangay->vendors_count
            + (int) $barangay->collection_schedules_count
            + (int) $barangay->collection_routes_count
            + (int) $barangay->reports_count;

        if ($linkedTotal > 0) {
            return response()->json([
                'success' => false,
                'message' => "Cannot delete \"{$barangay->name}\" because it has {$linkedTotal} linked record(s). Deactivate it instead.",
            ], 422);
        }

        $name = $barangay->name;
        $code = $barangay->code;
        $barangay->delete();
        self::clearBarangayCaches();

        ActivityLog::record(
            'barangay.deleted',
            "Deleted unused barangay {$name} ({$code})."
        );

        return response()->json([
            'success' => true,
            'message' => "Barangay \"{$name}\" deleted.",
        ]);
    }

    private function generateUniqueCode(string $name): string
    {
        $slug = strtoupper(Str::slug($name, '-'));
        $slug = preg_replace('/^BARANGAY-/', '', $slug);
        $slug = substr($slug ?: 'CUSTOM', 0, 18);
        $base = 'BRGY-' . $slug;
        $candidate = $base;
        $suffix = 2;

        while (Barangay::where('code', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Parse comma-separated or array puroks, blocking duplicate purok names inside the barangay.
     *
     * @return array{0: array|null, 1: \Illuminate\Http\JsonResponse|null}
     */
    private function parseAndValidatePuroks(mixed $rawPuroks, ?int $ignoreBarangayId): array
    {
        if ($rawPuroks === null || $rawPuroks === '') {
            return [null, null];
        }

        $items = is_array($rawPuroks)
            ? $rawPuroks
            : preg_split('/[,;\n]+/', (string) $rawPuroks);

        $seen = [];
        $clean = [];
        foreach ((array) $items as $item) {
            $p = preg_replace('/\s+/', ' ', trim((string) $item));
            if ($p === '') {
                continue;
            }
            $key = mb_strtolower($p);
            if (isset($seen[$key])) {
                $msg = "Duplicate purok \"{$p}\" cannot be entered more than once.";
                return [null, response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['puroks' => [$msg]],
                ], 422)];
            }
            $seen[$key] = true;
            $clean[] = $p;
        }

        return [!empty($clean) ? $clean : null, null];
    }
}
