<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'employee_code',
        'email',
        'phone',
        'address',
        'personnel_status',
        'category',
        'contract_type',
        'partner_agency',
        'assigned_zone',
        'shift_schedule',
        'personnel_meta',
        'avatar',
        'role_avatars',
        'barangay_id',
        'joined_at',
        'password',
        'is_archived',
        'archived_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'joined_at' => 'date:Y-m-d',
        'barangay_id' => 'integer',
        'is_archived' => 'boolean',
        'archived_at' => 'datetime',
        'personnel_meta' => 'array',
        'role_avatars' => 'array',
    ];

    protected $appends = [
        'avatar_url',
        'role_avatars_urls',
    ];

    public function resolveAvatarUrl(?string $rawAvatar): ?string
    {
        if (!$rawAvatar) {
            return null;
        }

        if (filter_var($rawAvatar, FILTER_VALIDATE_URL) || str_starts_with($rawAvatar, 'data:image')) {
            return $rawAvatar;
        }

        return url($rawAvatar);
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if ($this->avatar) {
            return $this->resolveAvatarUrl($this->avatar);
        }

        $roleAvatars = is_array($this->role_avatars) ? $this->role_avatars : [];
        if (!empty($roleAvatars)) {
            $primaryRole = $this->relationLoaded('roles')
                ? strtolower((string) ($this->roles->first()?->name ?? ''))
                : '';

            if ($primaryRole !== '' && !empty($roleAvatars[$primaryRole])) {
                return $this->resolveAvatarUrl($roleAvatars[$primaryRole]);
            }

            foreach ($roleAvatars as $rawPath) {
                if (!empty($rawPath)) {
                    return $this->resolveAvatarUrl((string) $rawPath);
                }
            }
        }

        return null;
    }

    public function getRoleAvatarsUrlsAttribute(): array
    {
        return $this->getResolvedRoleAvatars();
    }

    /**
     * Retrieve the raw avatar path strictly scoped to a specific module role.
     * Changing a picture on the driver side will never affect resident, vendor, or inspector.
     */
    public function getAvatarForRole(?string $roleScope = null): ?string
    {
        $roleAvatars = is_array($this->role_avatars) ? $this->role_avatars : [];

        if ($roleScope) {
            $scope = strtolower(trim($roleScope));
            if (array_key_exists($scope, $roleAvatars)) {
                return $roleAvatars[$scope] ?: null;
            }

            // Legacy fallback: only inherit the base avatar column if this scope is the user's
            // own primary role and no role-specific avatars have been saved yet.
            $primaryRole = $this->relationLoaded('roles')
                ? $this->roles->first()?->name
                : null;

            if ($primaryRole && strtolower($primaryRole) === $scope && empty($roleAvatars)) {
                return $this->avatar ?: null;
            }

            return null;
        }

        return $this->avatar ?: null;
    }

    /**
     * Return a map of resolved absolute avatar URLs keyed by role scope.
     */
    public function getResolvedRoleAvatars(): array
    {
        $roleAvatars = is_array($this->role_avatars) ? $this->role_avatars : [];
        $resolved = [];

        foreach ($roleAvatars as $roleKey => $rawPath) {
            $resolved[strtolower((string) $roleKey)] = $this->resolveAvatarUrl($rawPath);
        }

        // Preserve legacy single-column avatar under the user's primary role when roles relation is loaded
        if (empty($resolved) && $this->avatar && $this->relationLoaded('roles')) {
            $primaryRole = $this->roles->first()?->name;
            if ($primaryRole) {
                $resolved[strtolower($primaryRole)] = $this->resolveAvatarUrl($this->avatar);
            }
        }

        return $resolved;
    }

    public function barangay()
    {
        return $this->belongsTo(Barangay::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Reports
    |--------------------------------------------------------------------------
    */

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Vendors
    |--------------------------------------------------------------------------
    */

    public function vendors(): HasMany
    {
        return $this->hasMany(Vendor::class);
    }

    public function vendor()
    {
        return $this->hasOne(Vendor::class);
    }


    /*
    |--------------------------------------------------------------------------
    | Trucks - Driver
    |--------------------------------------------------------------------------
    */

    public function drivenTrucks(): HasMany
    {
        return $this->hasMany(Truck::class, 'driver_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Inspections
    |--------------------------------------------------------------------------
    */

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class, 'inspector_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Roles
    |--------------------------------------------------------------------------
    */

    public function collectionLogs(): HasMany
    {
        return $this->hasMany(CollectionLog::class, 'driver_id');
    }

    public function driver()
    {
        return $this->hasOne(Driver::class);
    }

    public function inspector()
    {
        return $this->hasOne(Inspector::class);
    }

    public function feedbacks(): HasMany
    {
        return $this->hasMany(Feedback::class, 'resident_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function roles()
    {
        return $this->belongsToMany(
            Role::class,
            'user_roles',
            'user_id',
            'role_id'
        );
    }
}