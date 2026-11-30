<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase0SecurityTest extends TestCase
{
    use RefreshDatabase;

    private Role $superAdminRole;
    private Role $adminRole;
    private Role $residentRole;
    private Role $vendorRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdminRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $this->adminRole = Role::firstOrCreate(['name' => 'admin'], ['description' => 'Barangay Admin']);
        $this->residentRole = Role::firstOrCreate(['name' => 'resident'], ['description' => 'Resident']);
        $this->vendorRole = Role::firstOrCreate(['name' => 'vendor'], ['description' => 'Vendor']);
    }

    public function test_unauthenticated_requests_are_blocked_from_protected_and_removed_public_endpoints(): void
    {
        $this->getJson('/api/activity-logs')->assertStatus(401);
        $this->getJson('/api/attendance')->assertStatus(401);
        $this->getJson('/api/inspections')->assertStatus(401);
        $this->getJson('/api/vendor/evaluation')->assertStatus(401);
        $this->getJson('/api/notifications')->assertStatus(401);
        $this->postJson('/api/notifications/broadcast', ['title' => 'x', 'message' => 'y', 'type' => 'advisory'])->assertStatus(401);
        $this->postJson('/api/collection-routes', [])->assertStatus(401);
        $this->getJson('/api/collection-routes/options')->assertStatus(401);

        // Removed /public/* write backdoors must return 404
        $this->postJson('/api/public/driver/collection-logs', [])->assertStatus(404);
        $this->postJson('/api/public/driver/location', [])->assertStatus(404);
        $this->postJson('/api/public/notifications/broadcast', [])->assertStatus(404);
    }

    public function test_resident_cannot_access_admin_or_create_super_admin(): void
    {
        $resident = User::factory()->create();
        $resident->roles()->attach($this->residentRole->id);

        $this->actingAs($resident, 'sanctum')
            ->postJson('/api/users', [
                'name' => 'Escalated Admin',
                'email' => 'pwn@katokkalinis.com',
                'password' => 'Secret@123',
                'role' => 'super_admin',
            ])
            ->assertStatus(403);

        $this->actingAs($resident, 'sanctum')->getJson('/api/activity-logs')->assertStatus(403);
        $this->actingAs($resident, 'sanctum')->getJson('/api/employees')->assertStatus(403);
        $this->actingAs($resident, 'sanctum')->deleteJson("/api/users/{$resident->id}")->assertStatus(403);
    }

    public function test_barangay_admin_cannot_access_super_admin_routes_or_grant_super_admin_via_string_role_id(): void
    {
        $barangayAdmin = User::factory()->create();
        $barangayAdmin->roles()->attach($this->adminRole->id);

        $targetUser = User::factory()->create();
        $targetUser->roles()->attach($this->residentRole->id);

        // Strict SuperAdminMiddleware blocks 'admin' role
        $this->actingAs($barangayAdmin, 'sanctum')->getJson('/api/activity-logs')->assertStatus(403);
        $this->actingAs($barangayAdmin, 'sanctum')->getJson('/api/employees')->assertStatus(403);
        $this->actingAs($barangayAdmin, 'sanctum')->deleteJson("/api/users/{$targetUser->id}")->assertStatus(403);

        // AdminMiddleware allows listing users
        $this->actingAs($barangayAdmin, 'sanctum')->getJson('/api/users')->assertStatus(200);

        // String role_id bypass attempt must be rejected with 403
        $this->actingAs($barangayAdmin, 'sanctum')
            ->putJson("/api/users/{$targetUser->id}/roles", [
                'role_ids' => [(string) $this->superAdminRole->id],
            ])
            ->assertStatus(403);
    }

    public function test_vendor_evaluation_does_not_leak_another_vendors_record(): void
    {
        $barangay = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $vendorUser1 = User::factory()->create();
        $vendorUser1->roles()->attach($this->vendorRole->id);
        Vendor::create([
            'user_id' => $vendorUser1->id,
            'barangay_id' => $barangay->id,
            'vendor_code' => 'V-001',
            'business_name' => 'Vendor One Stall',
            'owner_name' => 'Owner One',
            'market' => 'Cogon',
            'stall_number' => 'A-1',
            'qr_code' => 'QR-V-001',
            'status' => 'active',
        ]);

        $vendorUser2 = User::factory()->create();
        $vendorUser2->roles()->attach($this->vendorRole->id);

        // Vendor 2 has no linked vendor stall -> must get 404, NEVER Vendor 1's data
        $this->actingAs($vendorUser2, 'sanctum')
            ->getJson('/api/vendor/evaluation')
            ->assertStatus(404);
    }

    public function test_logout_revokes_active_sanctum_token(): void
    {
        $user = User::factory()->create([
            'email' => 'officer@katokkalinis.com',
            'password' => Hash::make('Officer@1234'),
        ]);
        $user->roles()->attach($this->adminRole->id);

        $loginRes = $this->postJson('/api/login', [
            'email' => 'officer@katokkalinis.com',
            'password' => 'Officer@1234',
        ])->assertStatus(200);

        $token = $loginRes->json('token');
        $this->assertNotEmpty($token);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_non_image_script_upload_is_rejected(): void
    {
        $barangay = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $resident = User::factory()->create();
        $resident->roles()->attach($this->residentRole->id);

        $fakePhp = UploadedFile::fake()->createWithContent('shell.php', '<?php echo "pwn"; ?>');

        $this->actingAs($resident, 'sanctum')
            ->post('/api/reports', [
                'title' => 'Test upload',
                'description' => 'Attempting php upload',
                'barangay_id' => $barangay->id,
                'photo' => $fakePhp,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->actingAs($resident, 'sanctum')
            ->post('/api/profile/avatar', [
                'avatar' => $fakePhp,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
