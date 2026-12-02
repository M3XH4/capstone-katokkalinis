<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\Role;
use App\Models\Vendor;
use App\Models\Barangay;
use App\Models\Attendance;
use App\Support\SafeImageUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | LOGIN
    |--------------------------------------------------------------------------
    */

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide a valid email and password.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $loginInput = trim($request->email);

        $user = User::with('roles')
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($loginInput)])
            ->first();

        if (!$user) {
            $nameMatches = User::with('roles')
                ->where('name', $loginInput)
                ->limit(2)
                ->get();
            if ($nameMatches->count() === 1) {
                $user = $nameMatches->first();
            }
        }

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid email or password.',
            ], 401);
        }

        if ($user->is_archived) {
            return response()->json([
                'success' => false,
                'message' => 'This account has been archived. Please contact CLENRO administration.',
            ], 403);
        }

        $token = $user
            ->createToken('katokkalinis-web')
            ->plainTextToken;

        ActivityLog::record(
            'auth.login',
            "{$user->name} ({$user->email}) logged in.",
            $user,
            $user->id
        );

        $requestedScope = $this->normalizeRoleScope(
            $request->input('module_role') ?? $request->input('role_scope') ?? $request->input('role')
        );

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'token' => $token,
            'user' => $this->buildUserPayload($user, $requestedScope),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | REGISTER
    |--------------------------------------------------------------------------
    */

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',

            'email' => [
                'required',
                'email',
                'unique:users,email',
            ],

            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],

            'role' => 'required|in:resident,vendor',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check your registration information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $phone = $request->phone ?? $request->contact_number;
        $address = $request->address ?? $request->barangay;

        $barangayId = $request->barangay_id;
        if (!$barangayId && $request->filled('barangay')) {
            $b = \App\Models\Barangay::where('name', 'like', "%{$request->barangay}%")->first();
            if ($b) $barangayId = $b->id;
        } elseif (!$barangayId && $request->filled('address')) {
            $b = \App\Models\Barangay::where('name', 'like', "%{$request->address}%")->first();
            if ($b) $barangayId = $b->id;
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $phone,
            'address' => $address,
            'barangay_id' => $barangayId,
            'joined_at' => now(),
        ]);

        $role = Role::where('name', $request->role)->first();

        if (!$role) {
            $user->delete();

            return response()->json([
                'success' => false,
                'message' => 'Selected role does not exist.',
            ], 400);
        }

        $user->roles()->attach($role->id);

        // If vendor registration, automatically initialize the Vendor model profile
        if ($request->role === 'vendor') {
            if (!$barangayId && $address) {
                $matchedBrgy = Barangay::where('name', 'like', "%{$address}%")
                    ->orWhere('code', 'like', "%{$address}%")
                    ->first();
                if ($matchedBrgy) {
                    $barangayId = $matchedBrgy->id;
                }
            }
            if (!$barangayId) {
                $barangayId = Barangay::value('id') ?: 1;
            }

            $vendorCode = '2026' . str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
            $businessName = $request->business_name ?? ($user->name . "'s Stall");

            $vendor = Vendor::create([
                'user_id' => $user->id,
                'barangay_id' => $barangayId,
                'vendor_code' => $vendorCode,
                'business_name' => $businessName,
                'owner_name' => $user->name,
                'market' => $request->market ?? 'Cogon Public Market',
                'stall_number' => $request->stall_number ?? 'Stall #' . $user->id,
                'contact_number' => $phone,
                'address' => $address ?: 'Cagayan de Oro City',
                'qr_code' => $vendorCode,
                'status' => 'active',
            ]);

            $vendor->qr_code = VendorController::generateSecureQrToken($vendor);
            $vendor->save();

            ActivityLog::record(
                'vendor.registered',
                "New vendor {$businessName} ({$vendorCode}) registered by {$user->name}.",
                $vendor,
                $user->id
            );
        } else {
            ActivityLog::record(
                'user.registered',
                "New resident registered: {$user->name} (" . ($address ?: 'Cagayan de Oro') . ").",
                $user,
                $user->id
            );
        }

        $token = $user
            ->createToken('katokkalinis-mobile')
            ->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful.',
            'token' => $token,
            'user' => $this->buildUserPayload($user, $this->normalizeRoleScope($role->name)),
        ], 201);
    }


    /*
    |--------------------------------------------------------------------------
    | LOGOUT (REVOKE CURRENT SANCTUM TOKEN)
    |--------------------------------------------------------------------------
    */

    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user) {
            $token = $user->currentAccessToken();
            if ($token) {
                $token->delete();
            }

            ActivityLog::record(
                'auth.logout',
                "{$user->name} ({$user->email}) logged out.",
                $user,
                $user->id
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | FORGOT PASSWORD
    |--------------------------------------------------------------------------
    */

    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a valid email address.',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Uniform response prevents email account enumeration
        return response()->json([
            'success' => true,
            'message' => 'If an account matches that email address, password reset instructions have been processed.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | CURRENT USER
    |--------------------------------------------------------------------------
    */

    public function me(Request $request)
    {
        $user = $request->user();

        if (!$this->canManageOwnAccount($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access your profile.',
            ], 403);
        }

        $roleScope = $this->normalizeRoleScope(
            $request->query('role') ?? $request->query('module_role') ?? $request->query('role_scope')
        );

        $userData = $this->buildUserPayload($user, $roleScope);

        if ($user->roles()->where('name', 'inspector')->exists()) {
            $stallsCertified = \App\Models\Inspection::where('inspector_id', $user->id)
                ->where('status', 'completed')
                ->distinct('vendor_id')
                ->count('vendor_id');

            $userData['inspector_stats'] = [
                'stalls_certified' => $stallsCertified,
                'total_inspections' => \App\Models\Inspection::where('inspector_id', $user->id)->count(),
                'pending_reviews' => \App\Models\Inspection::where('inspector_id', $user->id)->where('status', 'pending')->count(),
                'completed_today' => \App\Models\Inspection::where('inspector_id', $user->id)
                    ->where('status', 'completed')
                    ->whereDate('inspected_at', now()->toDateString())
                    ->count(),
            ];
        }

        return response()->json([
            'success' => true,
            'user' => $userData,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE PROFILE
    |--------------------------------------------------------------------------
    */

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        if (!$this->canManageOwnAccount($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update this profile.',
            ], 403);
        }

        $isAvatarOnlyRoute = $request->is('api/profile/avatar');
        $validator = Validator::make($request->all(), [
            'name' => ($isAvatarOnlyRoute ? 'sometimes|' : '') . 'required|string|max:255',
            'email' => [
                $isAvatarOnlyRoute ? 'sometimes' : 'required',
                'required',
                'email',
                Rule::unique('users', 'email')
                    ->ignore($user->id),
            ],
            'phone' => 'nullable|string|max:50',
            'contact_number' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'assigned_zone' => 'nullable|string|max:255',
            'shift_schedule' => 'nullable|string|max:100',
            'license_number' => 'nullable|string|max:100',
            'module_role' => 'nullable|string|max:50',
            'role_scope' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Please check your profile information.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user->load('roles');
        $userRoleNames = $user->roles->map(fn ($r) => strtolower((string) $r->name))->all();
        $primaryRole = $userRoleNames[0] ?? 'resident';
        $requestedScope = $this->normalizeRoleScope(
            $request->input('module_role') ?? $request->input('role_scope') ?? $request->query('role')
        );
        $roleScope = ($requestedScope && (in_array($requestedScope, $userRoleNames, true) || in_array('super_admin', $userRoleNames, true)))
            ? $requestedScope
            : $primaryRole;

        if ($request->filled('name')) {
            $user->name = trim((string) $request->name);
        }
        if ($request->filled('email')) {
            $user->email = trim((string) $request->email);
        }
        if ($request->has('phone') || $request->has('contact_number')) {
            $phoneVal = $request->has('phone') ? $request->input('phone') : $request->input('contact_number');
            $user->phone = $phoneVal !== null ? trim((string) $phoneVal) : null;
        }
        if ($request->has('address')) {
            $addrVal = trim((string) ($request->input('address') ?? ''));
            $user->address = $addrVal !== '' ? $addrVal : null;
            if ($addrVal !== '') {
                $b = \App\Models\Barangay::where('name', 'like', "%{$addrVal}%")->first();
                if ($b) {
                    $user->barangay_id = $b->id;
                }
            }
        }
        if ($request->filled('assigned_zone') && Schema::hasColumn('users', 'assigned_zone')) {
            $user->assigned_zone = trim((string) $request->input('assigned_zone'));
        }
        if ($request->has('shift_schedule') && Schema::hasColumn('users', 'shift_schedule')) {
            $shiftVal = trim((string) ($request->input('shift_schedule') ?? ''));
            $user->shift_schedule = $shiftVal !== '' ? $shiftVal : null;
        }
        if ($request->filled('barangay_id')) {
            $user->barangay_id = (int) $request->barangay_id;
        }

        // Handle profile photo upload safely, isolated by role scope so updating a driver picture
        // never overwrites or affects resident, vendor, or inspector pictures.
        $avatarModified = false;
        $newAvatarPath = null;
        $filePrefix = 'avatar_' . $user->id . '_' . $roleScope;

        try {
            if ($request->hasFile('avatar')) {
                $newAvatarPath = SafeImageUpload::storeUploadedFile($request->file('avatar'), 'avatars', $filePrefix, 'avatar');
                $avatarModified = true;
            } elseif ($request->hasFile('photo')) {
                $newAvatarPath = SafeImageUpload::storeUploadedFile($request->file('photo'), 'avatars', $filePrefix, 'photo');
                $avatarModified = true;
            } elseif ($request->has('avatar')) {
                $rawAvatar = $request->input('avatar');
                if ($rawAvatar === 'remove' || $rawAvatar === 'delete' || $rawAvatar === 'null' || $rawAvatar === '' || $rawAvatar === null) {
                    $newAvatarPath = null;
                    $avatarModified = true;
                } elseif (is_string($rawAvatar) && str_starts_with(trim($rawAvatar), 'data:image/')) {
                    $newAvatarPath = SafeImageUpload::storeBase64Image($rawAvatar, 'avatars', $filePrefix, 'avatar');
                    $avatarModified = true;
                } elseif (is_string($rawAvatar)) {
                    $sanitized = SafeImageUpload::sanitizeImageUrl($rawAvatar);
                    if ($sanitized === null) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Invalid avatar image format or URL.',
                            'errors' => ['avatar' => ['Avatar must be a valid JPEG/PNG/WEBP image or HTTP(S) URL.']],
                        ], 422);
                    }
                    $newAvatarPath = $sanitized;
                    $avatarModified = true;
                }
            } elseif ($request->has('remove_avatar') && $request->boolean('remove_avatar')) {
                $newAvatarPath = null;
                $avatarModified = true;
            }
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid avatar upload.',
                'errors' => $e->errors(),
            ], 422);
        }

        if ($avatarModified) {
            if (Schema::hasColumn('users', 'role_avatars')) {
                $roleAvatars = is_array($user->role_avatars) ? $user->role_avatars : [];
                // Preserve any existing legacy avatar under primary role before isolating another role
                if (empty($roleAvatars) && $user->avatar && $primaryRole !== $roleScope) {
                    $roleAvatars[$primaryRole] = $user->avatar;
                }
                $roleAvatars[$roleScope] = $newAvatarPath;
                $user->role_avatars = $roleAvatars;
            }

            // Keep legacy users.avatar in sync only when updating the user's primary role
            // (so admin web tables reflect single-role accounts without cross-role leakage).
            if ($roleScope === $primaryRole && $user->roles->count() <= 1) {
                $user->avatar = $newAvatarPath;
            }
        }

        $user->save();

        // Sync driver license number when updated from driver profile module (enforce uniqueness)
        if ($request->has('license_number') && ($roleScope === 'driver' || $user->driver)) {
            $licVal = strtoupper(trim((string) ($request->input('license_number') ?? '')));
            if ($licVal !== '') {
                $dupLic = \App\Models\Driver::whereRaw('UPPER(TRIM(license_number)) = ?', [$licVal])
                    ->where('user_id', '!=', $user->id)
                    ->first();
                if ($dupLic) {
                    return response()->json([
                        'success' => false,
                        'message' => "Driver license number \"{$licVal}\" is already registered to another driver.",
                        'errors' => ['license_number' => ["Driver license number \"{$licVal}\" is already registered to another driver."]],
                    ], 422);
                }
            }
            \App\Models\Driver::updateOrCreate(
                ['user_id' => $user->id],
                ['license_number' => $licVal !== '' ? $licVal : null]
            );
        }

        // Sync role-specific profile records in DB when updated from their respective module
        if ($roleScope === 'vendor' && $user->vendor) {
            $vendorDirty = false;
            if ($request->filled('name')) {
                $user->vendor->owner_name = $user->name;
                $vendorDirty = true;
            }
            if ($request->has('phone') || $request->has('contact_number')) {
                $user->vendor->contact_number = $user->phone;
                $vendorDirty = true;
            }
            if ($request->has('address')) {
                $user->vendor->address = $user->address;
                $vendorDirty = true;
            }
            if ($request->filled('barangay_id')) {
                $user->vendor->barangay_id = $user->barangay_id;
                $vendorDirty = true;
            }
            if ($vendorDirty) {
                $user->vendor->save();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'user' => $this->buildUserPayload($user, $roleScope),
        ]);
    }



    /*
    |--------------------------------------------------------------------------
    | CHANGE PASSWORD
    |--------------------------------------------------------------------------
    */

   public function changePassword(Request $request)
{
    $user = $request->user();

    if (!$this->canManageOwnAccount($user)) {
        return response()->json([
            'success' => false,
            'message' => 'You are not authorized to change this password.',
        ], 403);
    }

    $validator = Validator::make($request->all(), [
        'current_password' => 'required|string',

        'new_password' => [
            'required',
            'string',
            'min:8',
            'confirmed',
        ],
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'message' => 'Please check your password information.',
            'errors' => $validator->errors(),
        ], 422);
    }

    // Check the current password
    if (!Hash::check(
        $request->current_password,
        $user->password
    )) {
        return response()->json([
            'success' => false,
            'message' => 'Current password is incorrect.',
        ], 422);
    }

    // Make sure the new password is different
    if (Hash::check(
        $request->new_password,
        $user->password
    )) {
        return response()->json([
            'success' => false,
            'message' => 'Your new password must be different from your current password.',
        ], 422);
    }

    // Hash the new password before saving it and revoke other active tokens
    $user->password = Hash::make($request->new_password);
    $user->save();

    $currentTokenId = $user->currentAccessToken()?->id;
    if ($currentTokenId) {
        $user->tokens()->where('id', '!=', $currentTokenId)->delete();
    } else {
        $user->tokens()->delete();
    }

    return response()->json([
        'success' => true,
        'message' => 'Password changed successfully.',
    ]);
}
    /*
    |--------------------------------------------------------------------------
    | ADMIN CHECK
    |--------------------------------------------------------------------------
    */

    private function normalizeRoleScope(?string $raw): ?string
    {
        if (!$raw) {
            return null;
        }
        $normalized = strtolower(trim($raw));
        $allowed = ['resident', 'vendor', 'driver', 'inspector', 'admin', 'super_admin', 'barangay_admin'];
        return in_array($normalized, $allowed, true) ? $normalized : null;
    }

    private function buildUserPayload(User $user, ?string $roleScope = null): array
    {
        $user->load(['roles', 'vendor', 'barangay', 'driver', 'inspector']);
        $primaryRole = strtolower((string) ($user->roles->first()?->name ?: 'resident'));
        $effectiveScope = $roleScope ?: $primaryRole;
        $scopedAvatar = $user->getAvatarForRole($effectiveScope);

        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'contact_number' => $user->phone,
            'address' => $user->address,
            'employee_code' => $user->employee_code,
            'assigned_zone' => $user->assigned_zone,
            'shift_schedule' => $user->shift_schedule,
            'license_number' => $user->driver?->license_number,
            'avatar' => $scopedAvatar,
            'avatar_url' => $user->resolveAvatarUrl($scopedAvatar),
            'role_avatars' => $user->getResolvedRoleAvatars(),
            'barangay_id' => $user->barangay_id,
            'barangay' => $user->barangay,
            'role' => $primaryRole,
            'roles' => $user->roles->map(function ($role) {
                return [
                    'id' => $role->id,
                    'name' => $role->name,
                ];
            })->values(),
        ];

        if ($user->vendor) {
            $payload['vendor'] = $user->vendor;
        }
        if ($user->driver) {
            $payload['driver'] = $user->driver;
        }
        if ($user->inspector) {
            $payload['inspector'] = $user->inspector;
        }

        return $payload;
    }

    private function isAdminUser(User $user): bool
    {
        return $user->roles()
            ->whereIn('name', [
                'admin',
                'super_admin',
            ])
            ->exists();
    }

    private function canManageOwnAccount(User $user): bool
    {
        return $user->roles()
            ->whereIn('name', [
                'admin',
                'super_admin',
                'driver',
                'inspector',
                'resident',
                'vendor',
                'barangay_admin',
                'employee',
                'contractor',
            ])
            ->exists();
    }
}