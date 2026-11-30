<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\Inspection;
use App\Models\Report;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileProfilePersistenceTest extends TestCase
{
    use RefreshDatabase;

    private string $tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function createRole(string $name): Role
    {
        return Role::firstOrCreate(['name' => $name]);
    }

    public function test_driver_photo_and_profile_persist_across_relogin_without_affecting_other_modules(): void
    {
        Storage::fake('public');

        $driverRole = $this->createRole('driver');
        $residentRole = $this->createRole('resident');
        $vendorRole = $this->createRole('vendor');
        $inspectorRole = $this->createRole('inspector');

        $barangay = Barangay::create(['name' => 'Barangay 12', 'code' => 'CDO-BRGY-12']);

        $driver = User::create([
            'name' => 'Juan Driver',
            'email' => 'driver.persist@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09171111111',
            'address' => 'Barangay 12',
            'barangay_id' => $barangay->id,
        ]);
        $driver->roles()->attach($driverRole->id);

        $resident = User::create([
            'name' => 'Maria Resident',
            'email' => 'resident.persist@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09172222222',
            'address' => 'Barangay 12',
            'barangay_id' => $barangay->id,
        ]);
        $resident->roles()->attach($residentRole->id);

        $vendorUser = User::create([
            'name' => 'Pedro Vendor',
            'email' => 'vendor.persist@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09173333333',
            'address' => 'Cogon Public Market',
            'barangay_id' => $barangay->id,
        ]);
        $vendorUser->roles()->attach($vendorRole->id);
        Vendor::create([
            'user_id' => $vendorUser->id,
            'barangay_id' => $barangay->id,
            'vendor_code' => 'VND-TEST-01',
            'business_name' => 'Pedro Fresh Goods',
            'owner_name' => 'Pedro Vendor',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #8',
            'contact_number' => '09173333333',
            'address' => 'Cogon Public Market',
            'status' => 'active',
        ]);

        $inspector = User::create([
            'name' => 'Ana Inspector',
            'email' => 'inspector.persist@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09174444444',
            'address' => 'Carmen Market',
            'barangay_id' => $barangay->id,
        ]);
        $inspector->roles()->attach($inspectorRole->id);

        // 1. Driver logs in, uploads a photo, and updates profile details
        $driverLogin = $this->postJson('/api/login', [
            'email' => 'driver.persist@katokkalinis.com',
            'password' => 'password123',
            'module_role' => 'driver',
        ])->assertOk();

        $driverToken = $driverLogin->json('token');

        $avatarUpload = $this->withHeader('Authorization', 'Bearer ' . $driverToken)
            ->postJson('/api/profile/avatar', [
                'avatar' => $this->tinyPngBase64,
                'module_role' => 'driver',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $savedDriverAvatar = $avatarUpload->json('user.avatar');
        $this->assertNotEmpty($savedDriverAvatar);
        $this->assertStringContainsString('avatar_' . $driver->id . '_driver_', $savedDriverAvatar);

        $this->withHeader('Authorization', 'Bearer ' . $driverToken)
            ->putJson('/api/profile', [
                'name' => 'Juan Updated Driver',
                'email' => 'driver.persist@katokkalinis.com',
                'contact_number' => '09179998888',
                'address' => 'Barangay 12, CDO',
                'module_role' => 'driver',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Juan Updated Driver')
            ->assertJsonPath('user.contact_number', '09179998888');

        // 2. Driver logs out and logs back in — photo & updated data MUST still exist from DB
        $this->withHeader('Authorization', 'Bearer ' . $driverToken)
            ->postJson('/api/logout')
            ->assertOk();

        $relogin = $this->postJson('/api/login', [
            'email' => 'driver.persist@katokkalinis.com',
            'password' => 'password123',
            'module_role' => 'driver',
        ])->assertOk();

        $this->assertSame('Juan Updated Driver', $relogin->json('user.name'));
        $this->assertSame('09179998888', $relogin->json('user.contact_number'));
        $this->assertSame($savedDriverAvatar, $relogin->json('user.avatar'));
        $this->assertNotEmpty($relogin->json('user.role_avatars.driver'));

        // 3. Resident, Vendor, and Inspector accounts remain completely unaffected
        foreach ([
            ['email' => 'resident.persist@katokkalinis.com', 'role' => 'resident'],
            ['email' => 'vendor.persist@katokkalinis.com', 'role' => 'vendor'],
            ['email' => 'inspector.persist@katokkalinis.com', 'role' => 'inspector'],
        ] as $other) {
            $otherLogin = $this->postJson('/api/login', [
                'email' => $other['email'],
                'password' => 'password123',
                'module_role' => $other['role'],
            ])->assertOk();

            $this->assertNull($otherLogin->json('user.avatar'));
            $this->assertNull($otherLogin->json('user.avatar_url'));
        }
    }

    public function test_multi_role_user_driver_avatar_is_strictly_isolated_from_resident_and_vendor(): void
    {
        Storage::fake('public');

        $driverRole = $this->createRole('driver');
        $residentRole = $this->createRole('resident');
        $vendorRole = $this->createRole('vendor');
        $inspectorRole = $this->createRole('inspector');

        $multiUser = User::create([
            'name' => 'Multi Role User',
            'email' => 'multi.role@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09175551234',
        ]);
        $multiUser->roles()->attach([
            $driverRole->id,
            $residentRole->id,
            $vendorRole->id,
            $inspectorRole->id,
        ]);

        $token = $multiUser->createToken('test-mobile')->plainTextToken;

        // Upload avatar specifically on the driver side
        $driverUpload = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/profile/avatar', [
                'avatar' => $this->tinyPngBase64,
                'module_role' => 'driver',
            ])
            ->assertOk();

        $driverAvatarPath = $driverUpload->json('user.avatar');
        $this->assertNotEmpty($driverAvatarPath);

        // Fetching /me?role=driver returns the driver avatar
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/me?role=driver')
            ->assertOk()
            ->assertJsonPath('user.avatar', $driverAvatarPath);

        // Fetching /me?role=resident, vendor, inspector MUST NOT receive the driver avatar!
        foreach (['resident', 'vendor', 'inspector'] as $otherRole) {
            $res = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->getJson('/api/me?role=' . $otherRole)
                ->assertOk();

            $this->assertNull($res->json('user.avatar'), "Driver avatar leaked into {$otherRole}!");
            $this->assertNull($res->json('user.avatar_url'), "Driver avatar_url leaked into {$otherRole}!");
        }

        // Now upload an independent resident avatar and verify driver avatar is untouched
        $residentUpload = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/profile/avatar', [
                'avatar' => $this->tinyPngBase64,
                'module_role' => 'resident',
            ])
            ->assertOk();

        $residentAvatarPath = $residentUpload->json('user.avatar');
        $this->assertNotEmpty($residentAvatarPath);
        $this->assertNotSame($driverAvatarPath, $residentAvatarPath);

        // Removing driver avatar leaves resident avatar intact in DB
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/profile/avatar', [
                'avatar' => 'remove',
                'module_role' => 'driver',
            ])
            ->assertOk()
            ->assertJsonPath('user.avatar', null);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/me?role=resident')
            ->assertOk()
            ->assertJsonPath('user.avatar', $residentAvatarPath);
    }

    public function test_vendor_profile_updates_sync_vendor_table_and_persist(): void
    {
        $vendorRole = $this->createRole('vendor');
        $barangay = Barangay::create(['name' => 'Barangay 31', 'code' => 'CDO-BRGY-31']);

        $user = User::create([
            'name' => 'Old Vendor Name',
            'email' => 'vendor.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
            'phone' => '09170000001',
            'address' => 'Cogon Market',
            'barangay_id' => $barangay->id,
        ]);
        $user->roles()->attach($vendorRole->id);

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'barangay_id' => $barangay->id,
            'vendor_code' => 'VND-SYNC-01',
            'business_name' => 'Sync Fruit Stall',
            'owner_name' => 'Old Vendor Name',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #15',
            'contact_number' => '09170000001',
            'address' => 'Cogon Market',
            'status' => 'active',
        ]);

        $token = $user->createToken('vendor-test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/profile', [
                'name' => 'Updated Vendor Name',
                'email' => 'vendor.sync@katokkalinis.com',
                'contact_number' => '09178887777',
                'address' => 'Barangay 31, Cogon',
                'module_role' => 'vendor',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Updated Vendor Name')
            ->assertJsonPath('user.contact_number', '09178887777');

        $vendor->refresh();
        $this->assertSame('Updated Vendor Name', $vendor->owner_name);
        $this->assertSame('09178887777', $vendor->contact_number);
        $this->assertSame('Barangay 31, Cogon', $vendor->address);
    }

    public function test_mobile_avatar_changes_propagate_to_website_module_apis_with_role_isolation(): void
    {
        Storage::fake('public');

        $superAdminRole = $this->createRole('super_admin');
        $driverRole = $this->createRole('driver');
        $vendorRole = $this->createRole('vendor');
        $residentRole = $this->createRole('resident');
        $inspectorRole = $this->createRole('inspector');

        $barangay = Barangay::create(['name' => 'Barangay 10', 'code' => 'CDO-BRGY-10']);

        $admin = User::create([
            'name' => 'CLENRO Super Admin',
            'email' => 'sa.web.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
        ]);
        $admin->roles()->attach($superAdminRole->id);
        $adminToken = $admin->createToken('web-admin')->plainTextToken;

        $driver = User::create([
            'name' => 'Ramon Web Driver',
            'email' => 'driver.web.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
        ]);
        $driver->roles()->attach($driverRole->id);
        $driverToken = $driver->createToken('mobile-driver')->plainTextToken;

        Truck::create([
            'truck_number' => 'TRK-WEB-01',
            'plate_number' => 'WEB-101',
            'driver_id' => $driver->id,
            'status' => 'available',
        ]);

        Attendance::create([
            'user_id' => $driver->id,
            'date' => now()->toDateString(),
            'time_in' => '07:00:00',
            'status' => 'present',
        ]);

        $vendorUser = User::create([
            'name' => 'Elena Web Vendor',
            'email' => 'vendor.web.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
        ]);
        $vendorUser->roles()->attach($vendorRole->id);
        $vendorToken = $vendorUser->createToken('mobile-vendor')->plainTextToken;

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'barangay_id' => $barangay->id,
            'vendor_code' => 'VND-WEB-01',
            'business_name' => 'Elena Market Stall',
            'owner_name' => 'Elena Web Vendor',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #3',
            'status' => 'active',
        ]);

        $inspector = User::create([
            'name' => 'Marco Web Inspector',
            'email' => 'inspector.web.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
        ]);
        $inspector->roles()->attach($inspectorRole->id);
        $inspectorToken = $inspector->createToken('mobile-inspector')->plainTextToken;

        Inspection::create([
            'vendor_id' => $vendor->id,
            'inspector_id' => $inspector->id,
            'hygiene_system' => 90,
            'condition_of_premises' => 90,
            'total_score' => 90,
            'status' => 'completed',
            'inspected_at' => now(),
        ]);

        $resident = User::create([
            'name' => 'Liza Web Resident',
            'email' => 'resident.web.sync@katokkalinis.com',
            'password' => Hash::make('password123'),
            'barangay_id' => $barangay->id,
        ]);
        $resident->roles()->attach($residentRole->id);
        $residentToken = $resident->createToken('mobile-resident')->plainTextToken;

        Report::create([
            'user_id' => $resident->id,
            'barangay_id' => $barangay->id,
            'title' => 'Missed Curbside Pickup',
            'description' => 'Uncollected bags on main corner',
            'location' => 'Barangay 10',
            'status' => 'pending',
        ]);

        // Upload distinct mobile photos from Driver, Vendor, Inspector, and Resident
        $this->app['auth']->forgetGuards();
        $driverAvatar = $this->withHeader('Authorization', 'Bearer ' . $driverToken)
            ->postJson('/api/profile/avatar', ['avatar' => $this->tinyPngBase64, 'module_role' => 'driver'])
            ->assertOk()
            ->json('user.avatar_url');

        $this->app['auth']->forgetGuards();
        $vendorAvatar = $this->withHeader('Authorization', 'Bearer ' . $vendorToken)
            ->postJson('/api/profile/avatar', ['avatar' => $this->tinyPngBase64, 'module_role' => 'vendor'])
            ->assertOk()
            ->json('user.avatar_url');

        $this->app['auth']->forgetGuards();
        $inspectorAvatar = $this->withHeader('Authorization', 'Bearer ' . $inspectorToken)
            ->postJson('/api/profile/avatar', ['avatar' => $this->tinyPngBase64, 'module_role' => 'inspector'])
            ->assertOk()
            ->json('user.avatar_url');

        $this->app['auth']->forgetGuards();
        $residentAvatar = $this->withHeader('Authorization', 'Bearer ' . $residentToken)
            ->postJson('/api/profile/avatar', ['avatar' => $this->tinyPngBase64, 'module_role' => 'resident'])
            ->assertOk()
            ->json('user.avatar_url');

        $this->app['auth']->forgetGuards();
        $auth = ['Authorization' => 'Bearer ' . $adminToken];

        // 1. Field Employees API reflects Driver & Inspector mobile photos
        $empRes = $this->withHeaders($auth)->getJson('/api/employees')->assertOk();
        $empList = collect($empRes->json('employees'));
        $this->assertSame($driverAvatar, $empList->firstWhere('id', $driver->id)['avatar_url'] ?? null);
        $this->assertSame($inspectorAvatar, $empList->firstWhere('id', $inspector->id)['avatar_url'] ?? null);

        // 2. Monitor Truck API reflects Driver's mobile photo
        $trucksRes = $this->withHeaders($auth)->getJson('/api/trucks')->assertOk();
        $truckRow = collect($trucksRes->json('trucks'))->firstWhere('truck_number', 'TRK-WEB-01');
        $this->assertSame($driverAvatar, $truckRow['driver']['role_avatars_urls']['driver'] ?? null);

        // 3. Attendance Roster API reflects Driver's mobile photo
        $attRes = $this->withHeaders($auth)->getJson('/api/attendance')->assertOk();
        $attRow = collect($attRes->json('attendance'))->firstWhere('user_id', $driver->id);
        $this->assertSame($driverAvatar, $attRow['user']['role_avatars_urls']['driver'] ?? null);

        // 4. Market Vendors & Inspections APIs reflect Vendor & Inspector mobile photos
        $venRes = $this->withHeaders($auth)->getJson('/api/vendors')->assertOk();
        $venRow = collect($venRes->json('vendors'))->firstWhere('vendor_code', 'VND-WEB-01');
        $this->assertSame($vendorAvatar, $venRow['user']['role_avatars_urls']['vendor'] ?? null);

        $inspRes = $this->withHeaders($auth)->getJson('/api/inspections')->assertOk();
        $inspRow = collect($inspRes->json('inspections'))->firstWhere('vendor_id', $vendor->id);
        $this->assertSame($vendorAvatar, $inspRow['vendor']['user']['role_avatars_urls']['vendor'] ?? null);
        $this->assertSame($inspectorAvatar, $inspRow['inspector']['role_avatars_urls']['inspector'] ?? null);

        // 5. Residents (/users?role=resident) & Reports APIs reflect Resident's mobile photo
        $resUsers = $this->withHeaders($auth)->getJson('/api/users?role=resident')->assertOk();
        $resRow = collect($resUsers->json('users'))->firstWhere('id', $resident->id);
        $this->assertSame($residentAvatar, $resRow['avatar_url'] ?? null);

        $repRes = $this->withHeaders($auth)->getJson('/api/reports')->assertOk();
        $repRow = collect($repRes->json('reports'))->firstWhere('user_id', $resident->id);
        $this->assertSame($residentAvatar, $repRow['user']['role_avatars_urls']['resident'] ?? null);
    }
}
