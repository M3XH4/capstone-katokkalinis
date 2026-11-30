<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Inspector;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $barangayAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $superRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['description' => 'Barangay Admin']);
        Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);
        Role::firstOrCreate(['name' => 'employee'], ['description' => 'Employee']);
        Role::firstOrCreate(['name' => 'inspector'], ['description' => 'Inspector']);
        Role::firstOrCreate(['name' => 'contractor'], ['description' => 'Contractor']);

        $this->superAdmin = User::factory()->create(['email' => 'sa@katokkalinis.com']);
        $this->superAdmin->roles()->attach($superRole->id);

        $this->barangayAdmin = User::factory()->create(['email' => 'ba@katokkalinis.com']);
        $this->barangayAdmin->roles()->attach($adminRole->id);
    }

    public function test_super_admin_can_create_view_update_archive_and_delete_all_field_roles_and_sync_truck(): void
    {
        $truck = Truck::create([
            'truck_number' => 'TRK-01',
            'plate_number' => 'KAL-101',
            'truck_type' => 'Compactor',
            'status' => 'available',
        ]);

        // 1. Create a Heavy Driver assigned to TRK-01 with full extended fields
        $createRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'Danilo Ramos',
                'first_name' => 'Danilo',
                'last_name' => 'Ramos',
                'employee_code' => 'CLENRO-DRV-2026-0012',
                'email' => 'danilo.driver@katokkalinis.com',
                'phone' => '09178829912',
                'address' => 'Zone 3, Macasandig, CDO',
                'birth_date' => '1989-05-12',
                'nationality' => 'Filipino',
                'postcode' => '9000',
                'languages' => 'Cebuano, Tagalog',
                'personnel_tag' => 'CLENRO-PLANTILLA',
                'status' => 'active',
                'category' => 'Compactor Heavy Operator',
                'contract_type' => 'LGU Plantilla',
                'partner' => 'CLENRO In-House Fleet',
                'license_no' => 'K02-88-129402',
                'license_expiry' => '2027-11-20',
                'license_doc' => 'license.pdf (120 KB)',
                'accreditation_number' => 'CDO-SW-2026-081',
                'clearance_number' => 'NBI-CDO-2026-9921',
                'bank_account_no' => 'LBP-0842-1928-33',
                'assigned_truck_id' => $truck->id,
                'zone' => 'Cogon Market Commercial Zone',
                'shift' => 'Night Market Sweep (8:30 PM – 4:30 AM)',
                'joined_at' => '2022-04-15',
                'field_notes' => 'Primary night market driver',
                'password' => 'Driver@123',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('employee.role', 'driver')
            ->assertJsonPath('employee.employee_code', 'CLENRO-DRV-2026-0012')
            ->assertJsonPath('employee.license_no', 'K02-88-129402')
            ->assertJsonPath('employee.license_doc', 'license.pdf (120 KB)')
            ->assertJsonPath('employee.assigned_truck_id', $truck->id);

        $driverId = $createRes->json('employee.id');
        $this->assertDatabaseHas('drivers', [
            'user_id' => $driverId,
            'license_number' => 'K02-88-129402',
        ]);
        $this->assertDatabaseHas('trucks', [
            'id' => $truck->id,
            'driver_id' => $driverId,
        ]);

        // 2. Create a Street Sweeper (employee role) & Inspector (inspector role)
        $sweeperRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'Ramon Bautista',
                'email' => 'ramon.crew@katokkalinis.com',
                'phone' => '09181112233',
                'category' => 'Street Sweeper Lead',
                'zone' => 'Sector North: Barangay 1–10',
                'password' => 'Employee@123',
            ]);
        $sweeperRes->assertStatus(201)
            ->assertJsonPath('employee.role', 'employee')
            ->assertJsonPath('employee.category', 'Street Sweeper Lead');
        $sweeperId = $sweeperRes->json('employee.id');

        $inspRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'Maria Inspector',
                'email' => 'maria.insp@katokkalinis.com',
                'phone' => '09193334455',
                'category' => 'Route Field Inspector',
                'password' => 'Inspector@123',
            ]);
        $inspRes->assertStatus(201)
            ->assertJsonPath('employee.role', 'inspector');
        $inspId = $inspRes->json('employee.id');
        $this->assertDatabaseHas('inspectors', ['user_id' => $inspId]);

        // 3. Index returns all 3 employees + trucks array
        $indexRes = $this->actingAs($this->superAdmin, 'sanctum')->getJson('/api/employees');
        $indexRes->assertStatus(200)
            ->assertJsonCount(3, 'employees')
            ->assertJsonCount(1, 'trucks');

        // 4. Show & Update work for ALL field roles (sweeper previously 404'd!)
        $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/employees/{$sweeperId}")
            ->assertStatus(200)
            ->assertJsonPath('employee.email', 'ramon.crew@katokkalinis.com');

        $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/employees/{$sweeperId}", [
                'status' => 'on_leave',
                'zone' => 'Carmen Market Commercial Zone',
                'password' => 'NewPass@123',
            ])
            ->assertStatus(200)
            ->assertJsonPath('employee.status', 'on_leave')
            ->assertJsonPath('employee.zone', 'Carmen Market Commercial Zone');

        $this->assertTrue(Hash::check('NewPass@123', User::find($sweeperId)->password));

        // 5. Archive driver -> unassigns truck & marks inactive, Restore restores active
        $this->actingAs($this->superAdmin, 'sanctum')
            ->patchJson("/api/employees/{$driverId}/archive", ['archived' => true])
            ->assertStatus(200)
            ->assertJsonPath('employee.is_archived', true);

        $this->assertDatabaseHas('trucks', [
            'id' => $truck->id,
            'driver_id' => null,
        ]);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->patchJson("/api/employees/{$driverId}/archive", ['archived' => false])
            ->assertStatus(200)
            ->assertJsonPath('employee.is_archived', false)
            ->assertJsonPath('employee.status', 'active');

        // 6. Delete works for Driver, Sweeper, AND Inspector (previously 404'd on drivers/inspectors!)
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/employees/{$driverId}")
            ->assertStatus(200);
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/employees/{$inspId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $driverId]);
        $this->assertDatabaseMissing('drivers', ['user_id' => $driverId]);
        $this->assertDatabaseMissing('inspectors', ['user_id' => $inspId]);
    }

    public function test_non_super_admin_cannot_access_employee_mutations(): void
    {
        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->postJson('/api/employees', ['name' => 'X'])
            ->assertStatus(403);
    }

    public function test_multi_role_employee_resolves_field_role_and_preserves_non_field_roles_on_update(): void
    {
        $residentRole = Role::firstOrCreate(['name' => 'resident'], ['description' => 'Resident']);
        $inspectorRole = Role::firstOrCreate(['name' => 'inspector'], ['description' => 'Inspector']);

        $multiUser = User::factory()->create(['email' => 'multi.insp@katokkalinis.com']);
        $multiUser->roles()->attach([$residentRole->id, $inspectorRole->id]);

        $showRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/employees/{$multiUser->id}");

        $showRes->assertStatus(200)
            ->assertJsonPath('employee.role', 'inspector');

        $updateRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/employees/{$multiUser->id}", [
                'category' => 'Street Sweeper Lead',
                'zone' => 'Poblacion Core',
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('employee.role', 'employee');

        $freshRoles = $multiUser->fresh('roles')->roles->pluck('name')->all();
        $this->assertContains('resident', $freshRoles);
        $this->assertContains('employee', $freshRoles);
        $this->assertNotContains('inspector', $freshRoles);
    }

    public function test_driver_without_license_and_with_photo_upload_saves_cleanly(): void
    {
        Storage::fake('public');

        $driverRole = Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);
        $driver1 = User::factory()->create(['name' => 'Driver No License 1', 'email' => 'nolicense1@katokkalinis.com']);
        $driver2 = User::factory()->create(['name' => 'Driver No License 2', 'email' => 'nolicense2@katokkalinis.com']);
        $driver1->roles()->attach($driverRole->id);
        $driver2->roles()->attach($driverRole->id);

        $tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        $res1 = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/employees/{$driver1->id}", [
                'name' => 'Driver No License 1',
                'status' => 'active',
                'license_no' => '',
                'avatar' => $tinyPngBase64,
            ]);

        $res1->assertStatus(200)
            ->assertJsonPath('success', true);

        $avatarPath = $res1->json('employee.avatar');
        $this->assertNotEmpty($avatarPath);
        $this->assertStringStartsWith('/storage/avatars/', $avatarPath);
        Storage::disk('public')->assertExists(ltrim(str_replace('/storage/', '', $avatarPath), '/'));

        $this->assertDatabaseHas('drivers', [
            'user_id' => $driver1->id,
            'license_number' => null,
            'status' => 'active',
        ]);

        // Second driver with empty license_no must not collide on unique constraint
        $res2 = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/employees/{$driver2->id}", [
                'name' => 'Driver No License 2',
                'status' => 'active',
                'license_no' => '',
            ]);

        $res2->assertStatus(200);
        $this->assertDatabaseHas('drivers', [
            'user_id' => $driver2->id,
            'license_number' => null,
        ]);
    }
}
