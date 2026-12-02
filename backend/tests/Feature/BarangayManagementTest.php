<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BarangayManagementTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_admin_can_create_edit_toggle_and_delete_expanded_barangay(): void
    {
        Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $admin = $this->createUserWithRole('barangay_admin');
        Sanctum::actingAs($admin);

        // Create expanded barangay outside 1-40
        $createRes = $this->postJson('/api/barangays', [
            'name' => 'Lapasan',
            'city' => 'Cagayan de Oro City',
            'description' => 'Eastern Coastal Corridor',
            'latitude' => 8.4855,
            'longitude' => 124.6632,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('barangay.name', 'Lapasan');

        $brgyId = $createRes->json('barangay.id');

        // Duplicate rejected
        $this->postJson('/api/barangays', ['name' => 'lapasan'])
            ->assertStatus(422);

        // Edit barangay
        $this->putJson("/api/barangays/{$brgyId}", [
            'name' => 'Barangay Lapasan',
            'description' => 'Updated Coastal Corridor',
        ])->assertStatus(200)
          ->assertJsonPath('barangay.name', 'Barangay Lapasan');

        // Public listing & driver 1-to-40 feed both include expanded barangay
        $this->getJson('/api/barangays')
            ->assertStatus(200)
            ->assertJsonFragment(['name' => 'Barangay Lapasan']);

        $this->getJson('/api/barangays/1-to-40')
            ->assertStatus(200)
            ->assertJsonFragment(['name' => 'Barangay Lapasan']);

        // Deactivate hides from default public list, visible with include_inactive=1
        $this->patchJson("/api/barangays/{$brgyId}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('barangay.is_active', false);

        $this->getJson('/api/barangays')
            ->assertStatus(200)
            ->assertJsonMissing(['name' => 'Barangay Lapasan']);

        $this->getJson('/api/barangays?include_inactive=1')
            ->assertStatus(200)
            ->assertJsonFragment(['name' => 'Barangay Lapasan']);

        // Barangay admin cannot permanently delete; Super Admin can
        $this->deleteJson("/api/barangays/{$brgyId}")->assertStatus(403);

        $super = $this->createUserWithRole('super_admin');
        Sanctum::actingAs($super);
        $this->deleteJson("/api/barangays/{$brgyId}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_resident_cannot_mutate_barangays_and_can_report_with_custom_barangay_name(): void
    {
        $resident = $this->createUserWithRole('resident');
        Sanctum::actingAs($resident);

        $this->postJson('/api/barangays', ['name' => 'Gusa'])
            ->assertStatus(403);

        $reportRes = $this->postJson('/api/reports', [
            'title' => '[Uncollected Waste] Roadside pileup',
            'description' => 'Needs pickup near highway junction.',
            'barangay_name' => 'Gusa',
        ]);

        $reportRes->assertStatus(201);
        $this->assertDatabaseHas('barangays', ['name' => 'Gusa', 'is_active' => true]);
    }

    public function test_creating_barangay_generates_admin_account_and_allows_password_change(): void
    {
        $super = $this->createUserWithRole('super_admin');
        Sanctum::actingAs($super);

        $createRes = $this->postJson('/api/barangays', [
            'name' => 'Macasandig',
            'city' => 'Cagayan de Oro City',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('generated_account.role', 'barangay_admin')
            ->assertJsonPath('generated_account.email', 'brgy.macasandig@katokkalinis.com');

        $email = $createRes->json('generated_account.email');
        $defaultPassword = $createRes->json('generated_account.default_password');
        $this->assertNotEmpty($defaultPassword);

        // Log in with generated credentials
        $loginRes = $this->postJson('/api/login', [
            'email' => $email,
            'password' => $defaultPassword,
        ]);
        $loginRes->assertOk()->assertJsonPath('success', true);
        $token = $loginRes->json('token');

        // Barangay Admin changes their password (clear Sanctum::actingAs guard so Bearer token is used)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/change-password', [
                'current_password' => $defaultPassword,
                'new_password' => 'NewSecurePass#2026',
                'new_password_confirmation' => 'NewSecurePass#2026',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Log in with the updated password
        $this->postJson('/api/login', [
            'email' => $email,
            'password' => 'NewSecurePass#2026',
        ])->assertOk()->assertJsonPath('success', true);
    }
}
