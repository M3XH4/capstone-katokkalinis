<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Driver;
use App\Models\Inspector;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use App\Support\SafeImageUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const FIELD_ROLES = ['driver', 'employee', 'inspector', 'contractor'];

    /**
     * Get all field employees along with live assignable trucks.
     */
    public function index(Request $request)
    {
        $query = User::whereHas('roles', function ($q) {
            $q->whereIn('name', self::FIELD_ROLES);
        })->with(['roles', 'driver', 'inspector', 'drivenTrucks']);

        $archivedFilter = strtolower((string) $request->query('archived', 'all'));
        if ($archivedFilter === '0' || $archivedFilter === 'active') {
            $query->where('is_archived', false);
        } elseif ($archivedFilter === '1' || $archivedFilter === 'archived') {
            $query->where('is_archived', true);
        }

        $employees = $query->orderBy('name', 'asc')->get()
            ->map(fn (User $u) => $this->formatEmployee($u))
            ->values();

        $trucks = Truck::with('driver:id,name,employee_code')
            ->orderBy('truck_number', 'asc')
            ->get(['id', 'truck_number', 'plate_number', 'truck_type', 'capacity', 'capacity_tons', 'crew_size', 'driver_id', 'status'])
            ->map(function (Truck $t) {
                return [
                    'id' => $t->id,
                    'truck_number' => $t->truck_number,
                    'plate_number' => $t->plate_number,
                    'truck_type' => $t->truck_type,
                    'capacity' => $t->capacity,
                    'capacity_tons' => $t->capacity_tons,
                    'crew_size' => $t->crew_size ?? 3,
                    'driver_id' => $t->driver_id,
                    'driver_name' => $t->driver?->name,
                    'status' => $t->status,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'employees' => $employees,
            'trucks' => $trucks,
        ]);
    }

    /**
     * Create a new field employee with complete profile, clearances, role, and truck assignment.
     */
    public function store(Request $request)
    {
        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }
        if (isset($input['employee_code']) && is_string($input['employee_code'])) {
            $trimmedCode = strtoupper(trim($input['employee_code']));
            $input['employee_code'] = $trimmedCode !== '' ? $trimmedCode : null;
        }
        if (isset($input['license_no']) && is_string($input['license_no'])) {
            $trimmedLic = strtoupper(trim($input['license_no']));
            $input['license_no'] = $trimmedLic !== '' ? $trimmedLic : null;
        }

        $validator = Validator::make($input, [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'joined_at' => 'nullable|date',
            'password' => 'required|string|min:6',
            'status' => 'nullable|in:active,on_route,on_leave,maintenance,inactive',
            'category' => 'nullable|string|max:120',
            'contract_type' => 'nullable|string|max:80',
            'partner' => 'nullable|string|max:120',
            'zone' => 'nullable|string|max:160',
            'shift' => 'nullable|string|max:160',
            'employee_code' => 'nullable|string|max:60|unique:users,employee_code',
            'license_no' => 'nullable|string|max:80',
            'license_expiry' => 'nullable|string|max:40',
            'assigned_truck_id' => 'nullable|integer|exists:trucks,id',
            'role' => 'nullable|in:driver,employee,inspector,contractor',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($dupErr = $this->validateEmployeeDuplicatesAndTruck($input, null)) {
            return $dupErr;
        }

        $avatarPath = null;
        if ($request->filled('avatar') && is_string($request->avatar)) {
            if (str_starts_with($request->avatar, 'data:image/')) {
                try {
                    $avatarPath = SafeImageUpload::storeBase64Image($request->avatar, 'avatars', 'emp', 'avatar');
                } catch (ValidationException $e) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid profile photo upload.',
                        'errors' => $e->errors(),
                    ], 422);
                }
            } else {
                $avatarPath = SafeImageUpload::sanitizeImageUrl($request->avatar);
            }
        }

        $roleName = $this->resolveRoleName($request->input('category'), $request->input('role'));
        $meta = $this->extractPersonnelMeta($request, []);

        $employee = DB::transaction(function () use ($request, $roleName, $meta, $avatarPath) {
            $code = trim((string) $request->input('employee_code', ''));
            $status = $request->input('status', 'active');

            $user = User::create([
                'name' => trim((string) $request->name),
                'employee_code' => $code !== '' ? $code : null,
                'email' => trim((string) $request->email),
                'phone' => $request->phone,
                'address' => $request->address,
                'personnel_status' => $status,
                'category' => $request->input('category') ?: $this->defaultCategoryForRole($roleName),
                'contract_type' => $request->input('contract_type', 'LGU Plantilla'),
                'partner_agency' => $request->input('partner', 'CLENRO In-House Fleet'),
                'assigned_zone' => $request->input('zone', 'Cogon Market Commercial Zone'),
                'shift_schedule' => $request->input('shift', 'Regular Poblacion Day (8:00 AM – 5:00 PM)'),
                'personnel_meta' => $meta,
                'avatar' => $avatarPath,
                'joined_at' => $request->joined_at ?: now()->toDateString(),
                'password' => Hash::make($request->password),
                'is_archived' => false,
            ]);

            if (!$user->employee_code) {
                $user->employee_code = $this->generateDefaultCode($roleName, $user->id);
                $user->save();
            }

            $roleModel = Role::firstOrCreate(
                ['name' => $roleName],
                ['description' => ucfirst($roleName)]
            );
            $user->roles()->sync([$roleModel->id]);

            $this->syncRoleProfiles($user, $roleName, $request);
            $this->syncTruckAssignment($user, $request->input('assigned_truck_id'), $request->has('assigned_truck_id'));

            return $user->fresh(['roles', 'driver', 'inspector', 'drivenTrucks']);
        });

        ActivityLog::record(
            'employee.created',
            "Added field personnel {$employee->name} ({$employee->email}).",
            $employee
        );

        return response()->json([
            'success' => true,
            'message' => 'Personnel record created successfully.',
            'employee' => $this->formatEmployee($employee),
        ], 201);
    }

    /**
     * Get a single field employee record.
     */
    public function show($id)
    {
        $employee = User::whereHas('roles', function ($q) {
            $q->whereIn('name', self::FIELD_ROLES);
        })->with(['roles', 'driver', 'inspector', 'drivenTrucks'])->find($id);

        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Employee not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'employee' => $this->formatEmployee($employee),
        ]);
    }

    /**
     * Update an existing field employee record and sync role, clearances, and truck assignment.
     */
    public function update(Request $request, $id)
    {
        $employee = User::whereHas('roles', function ($q) {
            $q->whereIn('name', self::FIELD_ROLES);
        })->with(['roles', 'driver', 'inspector', 'drivenTrucks'])->find($id);

        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Employee not found.',
            ], 404);
        }

        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }
        if (isset($input['employee_code']) && is_string($input['employee_code'])) {
            $trimmedCode = strtoupper(trim($input['employee_code']));
            $input['employee_code'] = $trimmedCode !== '' ? $trimmedCode : null;
        }
        if (isset($input['license_no']) && is_string($input['license_no'])) {
            $trimmedLic = strtoupper(trim($input['license_no']));
            $input['license_no'] = $trimmedLic !== '' ? $trimmedLic : null;
        }

        $validator = Validator::make($input, [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $id,
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'joined_at' => 'nullable|date',
            'password' => 'sometimes|nullable|string|min:6',
            'status' => 'nullable|in:active,on_route,on_leave,maintenance,inactive',
            'category' => 'nullable|string|max:120',
            'contract_type' => 'nullable|string|max:80',
            'partner' => 'nullable|string|max:120',
            'zone' => 'nullable|string|max:160',
            'shift' => 'nullable|string|max:160',
            'employee_code' => 'nullable|string|max:60|unique:users,employee_code,' . $id,
            'license_no' => 'nullable|string|max:80',
            'license_expiry' => 'nullable|string|max:40',
            'assigned_truck_id' => 'nullable|integer|exists:trucks,id',
            'role' => 'nullable|in:driver,employee,inspector,contractor',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($dupErr = $this->validateEmployeeDuplicatesAndTruck($input, (int) $employee->id)) {
            return $dupErr;
        }

        $avatarUpdated = false;
        $newAvatarPath = $employee->avatar;
        if ($request->boolean('remove_avatar')) {
            $avatarUpdated = true;
            $newAvatarPath = null;
        } elseif ($request->filled('avatar') && is_string($request->avatar)) {
            if (str_starts_with($request->avatar, 'data:image/')) {
                try {
                    $newAvatarPath = SafeImageUpload::storeBase64Image($request->avatar, 'avatars', 'emp', 'avatar');
                    $avatarUpdated = true;
                } catch (ValidationException $e) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid profile photo upload.',
                        'errors' => $e->errors(),
                    ], 422);
                }
            } else {
                $sanitized = SafeImageUpload::sanitizeImageUrl($request->avatar);
                if ($sanitized !== null) {
                    $newAvatarPath = $sanitized;
                    $avatarUpdated = true;
                }
            }
        }

        $existingRole = $employee->roles->first()?->name ?? 'driver';
        $roleName = ($request->has('role') || $request->has('category'))
            ? $this->resolveRoleName($request->input('category', $employee->category), $request->input('role'))
            : $existingRole;

        $meta = $this->extractPersonnelMeta($request, is_array($employee->personnel_meta) ? $employee->personnel_meta : []);

        $updated = DB::transaction(function () use ($request, $employee, $roleName, $meta, $avatarUpdated, $newAvatarPath) {
            if ($request->has('name')) {
                $employee->name = trim((string) $request->name);
            }
            if ($request->has('email')) {
                $employee->email = trim((string) $request->email);
            }
            foreach (['phone', 'address', 'joined_at', 'employee_code', 'category', 'contract_type'] as $field) {
                if ($request->has($field)) {
                    $employee->{$field} = $request->input($field);
                }
            }
            if ($request->has('status')) {
                $employee->personnel_status = $request->input('status') ?: 'active';
            }
            if ($request->has('partner')) {
                $employee->partner_agency = $request->input('partner');
            }
            if ($request->has('zone')) {
                $employee->assigned_zone = $request->input('zone');
            }
            if ($request->has('shift')) {
                $employee->shift_schedule = $request->input('shift');
            }
            if ($avatarUpdated) {
                $employee->avatar = $newAvatarPath;
                if (Schema::hasColumn('users', 'role_avatars')) {
                    $roleAvatars = is_array($employee->role_avatars) ? $employee->role_avatars : [];
                    $roleAvatars[strtolower($roleName)] = $newAvatarPath;
                    $employee->role_avatars = $roleAvatars;
                }
            }
            if ($request->filled('password')) {
                $employee->password = Hash::make($request->password);
            }

            $employee->personnel_meta = $meta;
            $employee->save();

            $roleModel = Role::firstOrCreate(
                ['name' => $roleName],
                ['description' => ucfirst($roleName)]
            );
            $fieldRoleIds = Role::whereIn('name', self::FIELD_ROLES)->pluck('id')->all();
            if (!empty($fieldRoleIds)) {
                $employee->roles()->detach($fieldRoleIds);
            }
            $employee->roles()->syncWithoutDetaching([$roleModel->id]);

            $this->syncRoleProfiles($employee, $roleName, $request);
            $this->syncTruckAssignment($employee, $request->input('assigned_truck_id'), $request->has('assigned_truck_id'));

            return $employee->fresh(['roles', 'driver', 'inspector', 'drivenTrucks']);
        });

        ActivityLog::record(
            'employee.updated',
            "Updated field personnel {$updated->name} ({$updated->email}).",
            $updated
        );

        return response()->json([
            'success' => true,
            'message' => 'Personnel record updated successfully.',
            'employee' => $this->formatEmployee($updated),
        ]);
    }

    /**
     * Archive or restore a field employee without breaking historical route/inspection logs.
     */
    public function toggleArchive(Request $request, $id)
    {
        $employee = User::whereHas('roles', function ($q) {
            $q->whereIn('name', self::FIELD_ROLES);
        })->with(['roles', 'driver', 'inspector', 'drivenTrucks'])->find($id);

        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Employee not found.',
            ], 404);
        }

        if ((int) $employee->id === (int) $request->user()?->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot archive your own active account.',
            ], 422);
        }

        $shouldArchive = $request->has('archived')
            ? $request->boolean('archived')
            : !$employee->is_archived;

        DB::transaction(function () use ($employee, $shouldArchive) {
            $employee->is_archived = $shouldArchive;
            $employee->archived_at = $shouldArchive ? now() : null;
            if ($shouldArchive) {
                $employee->personnel_status = 'inactive';
                Truck::where('driver_id', $employee->id)->update(['driver_id' => null]);
            } elseif ($employee->personnel_status === 'inactive') {
                $employee->personnel_status = 'active';
            }
            $employee->save();
        });

        $fresh = $employee->fresh(['roles', 'driver', 'inspector', 'drivenTrucks']);
        $verb = $shouldArchive ? 'Archived' : 'Restored';

        ActivityLog::record(
            $shouldArchive ? 'employee.archived' : 'employee.restored',
            "{$verb} field personnel {$fresh->name} ({$fresh->email}).",
            $fresh
        );

        return response()->json([
            'success' => true,
            'message' => "Personnel record {$verb} successfully.",
            'employee' => $this->formatEmployee($fresh),
        ]);
    }

    /**
     * Permanently delete a field employee across any field role.
     */
    public function destroy(Request $request, $id)
    {
        $employee = User::whereHas('roles', function ($q) {
            $q->whereIn('name', self::FIELD_ROLES);
        })->find($id);

        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Employee not found.',
            ], 404);
        }

        if ((int) $employee->id === (int) $request->user()?->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot delete your own active account.',
            ], 422);
        }

        $name = $employee->name;
        $email = $employee->email;

        DB::transaction(function () use ($employee) {
            Truck::where('driver_id', $employee->id)->update(['driver_id' => null]);
            Driver::where('user_id', $employee->id)->delete();
            Inspector::where('user_id', $employee->id)->delete();
            $employee->roles()->detach();
            $employee->delete();
        });

        ActivityLog::record(
            'employee.deleted',
            "Deleted field personnel {$name} ({$email})."
        );

        return response()->json([
            'success' => true,
            'message' => 'Employee deleted successfully.',
        ]);
    }

    private function resolveRoleName(?string $category, ?string $explicitRole = null): string
    {
        if ($explicitRole && in_array($explicitRole, self::FIELD_ROLES, true)) {
            return $explicitRole;
        }

        $cat = strtolower(trim((string) $category));
        if ($cat === '') {
            return 'driver';
        }
        if (str_contains($cat, 'inspector') || str_contains($cat, 'warden') || str_contains($cat, 'audit')) {
            return 'inspector';
        }
        if (str_contains($cat, 'contractor') || str_contains($cat, 'hauler liaison')) {
            return 'contractor';
        }
        if (str_contains($cat, 'sweeper') || str_contains($cat, 'crew') || str_contains($cat, 'helper')) {
            return 'employee';
        }

        return 'driver';
    }

    private function defaultCategoryForRole(string $role): string
    {
        return match ($role) {
            'employee' => 'Street Sweeper Lead',
            'inspector' => 'Route Field Inspector',
            'contractor' => 'Contractor Fleet Supervisor',
            default => 'Compactor Heavy Operator',
        };
    }

    private function generateDefaultCode(string $role, int $id): string
    {
        $prefix = match ($role) {
            'employee' => 'SWP',
            'inspector' => 'INS',
            'contractor' => 'CON',
            default => 'DRV',
        };

        return sprintf('CLENRO-%s-%s-%04d', $prefix, now()->format('Y'), $id);
    }

    private function extractPersonnelMeta(Request $request, array $existing): array
    {
        $keys = [
            'first_name',
            'last_name',
            'birth_date',
            'nationality',
            'postcode',
            'languages',
            'personnel_tag',
            'license_no',
            'license_expiry',
            'license_doc',
            'accreditation_number',
            'accreditation_expiry',
            'accreditation_doc',
            'clearance_number',
            'clearance_expiry',
            'clearance_doc',
            'bank_account_name',
            'bank_account_no',
            'ss_number',
            'philhealth_tin',
            'field_notes',
        ];

        $meta = $existing;
        foreach ($keys as $key) {
            if ($request->has($key)) {
                $val = $request->input($key);
                $meta[$key] = is_string($val) ? trim($val) : $val;
            }
        }

        return $meta;
    }

    private function syncRoleProfiles(User $user, string $roleName, Request $request): void
    {
        $meta = is_array($user->personnel_meta) ? $user->personnel_meta : [];
        $rawLicense = $request->input('license_no', $meta['license_no'] ?? null);
        $licenseNo = (is_string($rawLicense) && trim($rawLicense) !== '') ? trim($rawLicense) : null;

        if ($roleName === 'driver') {
            $status = in_array($user->personnel_status, ['active', 'available', 'on_route', 'on_leave', 'maintenance', 'inactive'], true)
                ? $user->personnel_status
                : 'active';

            Driver::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'license_number' => $licenseNo,
                    'status' => $status,
                    'status_updated_at' => now(),
                ]
            );
        } elseif ($roleName === 'inspector') {
            Inspector::updateOrCreate(
                ['user_id' => $user->id],
                ['badge_number' => $user->employee_code]
            );
        }
    }

    private function validateEmployeeDuplicatesAndTruck(array $input, ?int $ignoreUserId)
    {
        // 1. Unique Driver License Number (normalized uppercase, ignore blank/null)
        if (!empty($input['license_no'])) {
            $normLic = strtoupper(trim((string) $input['license_no']));
            $dupDriver = Driver::whereRaw('UPPER(TRIM(license_number)) = ?', [$normLic])
                ->when($ignoreUserId, fn ($q) => $q->where('user_id', '!=', $ignoreUserId))
                ->with('user:id,name')
                ->first();
            if ($dupDriver) {
                $owner = $dupDriver->user?->name ? " ({$dupDriver->user->name})" : '';
                $msg = "Driver license number \"{$normLic}\" is already registered to another driver{$owner}.";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['license_no' => [$msg]],
                ], 422);
            }
        }

        // 2. Duplicate active driver full-name check (case-insensitive trimmed)
        if (!empty($input['name'])) {
            $normName = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $input['name'])));
            $dupName = User::where('is_archived', false)
                ->whereHas('roles', fn ($q) => $q->whereIn('name', self::FIELD_ROLES))
                ->when($ignoreUserId, fn ($q) => $q->where('id', '!=', $ignoreUserId))
                ->whereRaw('LOWER(TRIM(name)) = ?', [$normName])
                ->first();
            if ($dupName) {
                $msg = "An active field employee named \"{$dupName->name}\" already exists ({$dupName->email}).";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['name' => [$msg]],
                ], 422);
            }
        }

        // 3. Strict 1-Truck = 1-Driver: block stealing a truck already assigned to another driver
        if (!empty($input['assigned_truck_id'])) {
            $truckId = (int) $input['assigned_truck_id'];
            $existingTruck = Truck::with('driver:id,name')
                ->where('id', $truckId)
                ->whereNotNull('driver_id')
                ->when($ignoreUserId, fn ($q) => $q->where('driver_id', '!=', $ignoreUserId))
                ->first();
            if ($existingTruck) {
                $holder = $existingTruck->driver?->name ?: "Driver #{$existingTruck->driver_id}";
                $msg = "Truck {$existingTruck->truck_number} ({$existingTruck->plate_number}) is already assigned to {$holder}. Unassign it first before reassigning.";
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['assigned_truck_id' => [$msg]],
                ], 422);
            }
        }

        return null;
    }

    private function syncTruckAssignment(User $user, mixed $truckId, bool $fieldPresent): void
    {
        if (!$fieldPresent) {
            return;
        }

        $parsedId = $truckId ? (int) $truckId : null;

        Truck::where('driver_id', $user->id)
            ->when($parsedId, fn ($q) => $q->where('id', '!=', $parsedId))
            ->update(['driver_id' => null]);

        if ($parsedId) {
            Truck::where('id', $parsedId)
                ->where(function ($q) use ($user) {
                    $q->whereNull('driver_id')->orWhere('driver_id', $user->id);
                })
                ->update(['driver_id' => $user->id]);
        }
    }

    private function formatEmployee(User $u): array
    {
        $roleNames = $u->roles->pluck('name')->map(fn ($r) => strtolower((string) $r));
        $role = $roleNames->first(fn ($r) => in_array($r, self::FIELD_ROLES, true)) ?? 'driver';
        $meta = is_array($u->personnel_meta) ? $u->personnel_meta : [];
        $drivenTrucks = $u->drivenTrucks;
        $assignedTruck = $drivenTrucks->first();
        $nameParts = preg_split('/\s+/', trim((string) $u->name), 2);

        if ($drivenTrucks->isNotEmpty()) {
            $truckDisplay = $drivenTrucks->map(function ($t) {
                return trim("{$t->truck_number} ({$t->plate_number})" . ($t->truck_type ? " · {$t->truck_type}" : ''));
            })->implode(' | ');
        } else {
            $truckDisplay = $role === 'inspector'
                ? 'Field Inspection Unit'
                : ($role === 'employee' ? 'Sector Sweep Team' : 'Depot Standby / Unassigned');
        }

        $baseStatus = $u->personnel_status ?: ($u->driver?->status ?? 'active');
        if ($baseStatus === 'active' && $drivenTrucks->contains(fn ($t) => $t->status === 'on_route')) {
            $baseStatus = 'on_route';
        }
        $status = $u->is_archived ? 'inactive' : $baseStatus;

        $scopedAvatar = $u->getAvatarForRole($role) ?: $u->avatar;

        return [
            'id' => $u->id,
            'employee_code' => $u->employee_code ?: $this->generateDefaultCode($role, $u->id),
            'name' => $u->name,
            'first_name' => $meta['first_name'] ?? ($nameParts[0] ?? ''),
            'last_name' => $meta['last_name'] ?? ($nameParts[1] ?? ''),
            'email' => $u->email,
            'phone' => $u->phone,
            'address' => $u->address,
            'avatar' => $scopedAvatar,
            'avatar_url' => $u->resolveAvatarUrl($scopedAvatar),
            'role_avatars' => $u->getResolvedRoleAvatars(),
            'role_avatars_urls' => $u->getResolvedRoleAvatars(),
            'joined_at' => $u->joined_at ? $u->joined_at->format('Y-m-d') : ($u->created_at?->format('Y-m-d') ?? null),
            'is_archived' => (bool) $u->is_archived,
            'archived_at' => $u->archived_at?->toISOString(),
            'role' => $role,
            'roles' => $u->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values(),
            'status' => $status,
            'category' => $u->category ?: $this->defaultCategoryForRole($role),
            'contract_type' => $u->contract_type ?: ($role === 'contractor' ? 'Partner Contractor' : 'LGU Plantilla'),
            'partner' => $u->partner_agency ?: ($role === 'contractor' ? 'IPM CDO Urban Haulers' : 'CLENRO In-House Fleet'),
            'assigned_truck_id' => $assignedTruck?->id,
            'truck' => $truckDisplay,
            'zone' => $u->assigned_zone ?: 'Cogon Market Commercial Zone',
            'shift' => $u->shift_schedule ?: 'Regular Poblacion Day (8:00 AM – 5:00 PM)',
            'license_no' => $u->driver?->license_number ?? ($meta['license_no'] ?? ''),
            'license_expiry' => $meta['license_expiry'] ?? '',
            'license_doc' => $meta['license_doc'] ?? '',
            'birth_date' => $meta['birth_date'] ?? '',
            'nationality' => $meta['nationality'] ?? 'Filipino',
            'postcode' => $meta['postcode'] ?? '9000',
            'languages' => $meta['languages'] ?? 'Cebuano, Tagalog, English',
            'personnel_tag' => $meta['personnel_tag'] ?? 'CLENRO-PLANTILLA',
            'accreditation_number' => $meta['accreditation_number'] ?? '',
            'accreditation_expiry' => $meta['accreditation_expiry'] ?? '',
            'accreditation_doc' => $meta['accreditation_doc'] ?? '',
            'clearance_number' => $meta['clearance_number'] ?? '',
            'clearance_expiry' => $meta['clearance_expiry'] ?? '',
            'clearance_doc' => $meta['clearance_doc'] ?? '',
            'bank_account_name' => $meta['bank_account_name'] ?? '',
            'bank_account_no' => $meta['bank_account_no'] ?? '',
            'ss_number' => $meta['ss_number'] ?? '',
            'philhealth_tin' => $meta['philhealth_tin'] ?? '',
            'field_notes' => $meta['field_notes'] ?? '',
        ];
    }
}
