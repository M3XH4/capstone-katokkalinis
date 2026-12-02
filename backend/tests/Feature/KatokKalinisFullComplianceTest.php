<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionLog;
use App\Models\Inspection;
use App\Models\Report;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KatokKalinisFullComplianceTest extends TestCase
{
    use RefreshDatabase;

    public function test_landfill_delivery_crud_and_reconciliation(): void
    {
        $superRole = Role::firstOrCreate(['name' => 'super_admin']);
        $admin = User::factory()->create();
        $admin->roles()->sync([$superRole->id]);
        Sanctum::actingAs($admin);

        $create = $this->postJson('/api/landfill-deliveries', [
            'delivery_date' => now()->toDateString(),
            'weighbridge_ticket_no' => 'WB-TEST-001',
            'net_weight_tons' => 5.5,
            'waste_category' => 'Residual',
        ]);
        $create->assertCreated()->assertJsonPath('success', true);
        $id = $create->json('data.id');

        $this->getJson('/api/landfill-deliveries')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/landfill-deliveries/reconciliation')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.delivered_tons', 5.5);

        $this->deleteJson("/api/landfill-deliveries/{$id}")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_collection_log_verification_and_weight_comparison(): void
    {
        $superRole = Role::firstOrCreate(['name' => 'super_admin']);
        $driverRole = Role::firstOrCreate(['name' => 'driver']);

        $admin = User::factory()->create();
        $admin->roles()->sync([$superRole->id]);

        $driver = User::factory()->create();
        $driver->roles()->sync([$driverRole->id]);

        $brgy = Barangay::create(['name' => 'Barangay 1', 'code' => 'BRGY-1', 'is_active' => true]);

        $log = CollectionLog::create([
            'driver_id' => $driver->id,
            'barangay_id' => $brgy->id,
            'barangay_name' => $brgy->name,
            'amount_collected' => 3.25,
            'unit' => 'tons',
            'waste_type' => 'Residual',
            'idempotency_key' => 'verify-test-key-1',
            'is_finalized' => true,
            'finalized_at' => now(),
            'server_timestamp' => now(),
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/admin/collection-logs/{$log->id}/verify", [
            'status' => 'verified',
            'notes' => 'Matches weighbridge slip',
        ])->assertOk()->assertJsonPath('data.status', 'verified');

        $this->getJson('/api/analytics/weight-comparison?days=7')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_barangay_admin_scoping_and_mobile_endpoints(): void
    {
        $brgy1 = Barangay::create(['name' => 'Barangay 1', 'code' => 'BRGY-1', 'is_active' => true]);
        $brgy2 = Barangay::create(['name' => 'Barangay 2', 'code' => 'BRGY-2', 'is_active' => true]);

        $adminRole = Role::firstOrCreate(['name' => 'barangay_admin']);
        $residentRole = Role::firstOrCreate(['name' => 'resident']);
        $driverRole = Role::firstOrCreate(['name' => 'driver']);
        $vendorRole = Role::firstOrCreate(['name' => 'vendor']);

        $brgyAdmin = User::factory()->create(['barangay_id' => $brgy1->id]);
        $brgyAdmin->roles()->sync([$adminRole->id]);

        $res1 = User::factory()->create(['barangay_id' => $brgy1->id]);
        $res1->roles()->sync([$residentRole->id]);
        $res2 = User::factory()->create(['barangay_id' => $brgy2->id]);
        $res2->roles()->sync([$residentRole->id]);

        $rep2 = Report::create([
            'user_id' => $res2->id,
            'barangay_id' => $brgy2->id,
            'title' => 'Other Brgy Issue',
            'description' => 'Missed pickup in Brgy 2',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($brgyAdmin);

        $usersResp = $this->getJson('/api/users')->assertOk();
        $ids = collect($usersResp->json('users'))->pluck('id')->all();
        $this->assertContains($res1->id, $ids);
        $this->assertNotContains($res2->id, $ids);

        $this->getJson("/api/reports/{$rep2->id}")->assertStatus(403);

        // Driver attendance endpoint
        $driver = User::factory()->create();
        $driver->roles()->sync([$driverRole->id]);
        Sanctum::actingAs($driver);
        $this->postJson('/api/attendance/check-in')->assertOk();
        $this->getJson('/api/driver/attendance')
            ->assertOk()
            ->assertJsonPath('success', true);

        // Vendor inspections history endpoint
        $vendorUser = User::factory()->create();
        $vendorUser->roles()->sync([$vendorRole->id]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'vendor_code' => 'VND-TEST-01',
            'business_name' => 'Test Stall',
            'owner_name' => $vendorUser->name,
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #9',
            'status' => 'active',
        ]);
        Inspection::create([
            'vendor_id' => $vendor->id,
            'inspector_id' => $brgyAdmin->id,
            'score' => 92,
            'grade' => 'A',
            'status' => 'completed',
            'decision' => 'accepted',
            'inspected_at' => now(),
        ]);

        Sanctum::actingAs($vendorUser);
        $this->getJson('/api/vendor/inspections')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');
    }

    public function test_prevents_duplicate_vendors_schedules_violations_feedback_and_reports(): void
    {
        $superRole = Role::firstOrCreate(['name' => 'super_admin']);
        $vendorRole = Role::firstOrCreate(['name' => 'vendor']);
        $residentRole = Role::firstOrCreate(['name' => 'resident']);

        $admin = User::factory()->create();
        $admin->roles()->sync([$superRole->id]);

        $vendorUser = User::factory()->create();
        $vendorUser->roles()->sync([$vendorRole->id]);

        $resident = User::factory()->create();
        $resident->roles()->sync([$residentRole->id]);

        $brgy = Barangay::create(['name' => 'Barangay 5', 'code' => 'BRGY-5', 'is_active' => true]);

        Sanctum::actingAs($admin);

        // 1. Vendor 1:1 user_id & (market, stall_number) uniqueness
        $v1 = $this->postJson('/api/vendors', [
            'user_id' => $vendorUser->id,
            'vendor_code' => 'VND-DUP-1',
            'business_name' => 'Stall One',
            'owner_name' => 'Owner One',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #10',
        ]);
        $v1->assertCreated();
        $vendorId = $v1->json('vendor.id');

        $this->postJson('/api/vendors', [
            'user_id' => $vendorUser->id,
            'vendor_code' => 'VND-DUP-2',
            'business_name' => 'Stall Two',
            'owner_name' => 'Owner One',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #11',
        ])->assertStatus(422);

        $this->postJson('/api/vendors', [
            'vendor_code' => 'VND-DUP-3',
            'business_name' => 'Stall Three',
            'owner_name' => 'Owner Two',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #10',
        ])->assertStatus(422);

        // 2. Schedule duplicate (barangay_id, date, pickup_time) blocked
        $date = now()->addDays(2)->toDateString();
        $this->postJson('/api/schedules', [
            'barangay_id' => $brgy->id,
            'date' => $date,
            'pickup_time' => '08:00',
            'status' => 'scheduled',
        ])->assertCreated();

        $this->postJson('/api/schedules', [
            'barangay_id' => $brgy->id,
            'date' => $date,
            'pickup_time' => '08:00',
            'status' => 'scheduled',
        ])->assertStatus(409);

        // 3. Violation rapid double-submit blocked
        $this->postJson('/api/violations', [
            'vendor_id' => $vendorId,
            'violation_type' => 'Improper Segregation',
            'description' => 'Mixed waste in bin',
        ])->assertCreated();

        $this->postJson('/api/violations', [
            'vendor_id' => $vendorId,
            'violation_type' => 'Improper Segregation',
            'description' => 'Mixed waste in bin',
        ])->assertStatus(409);

        // 4. Resident feedback & report rapid double-submit blocked
        Sanctum::actingAs($resident);
        $this->postJson('/api/feedback', ['content' => 'Great collection service!'])->assertCreated();
        $this->postJson('/api/feedback', ['content' => 'Great collection service!'])->assertStatus(409);

        $this->postJson('/api/reports', [
            'barangay_id' => $brgy->id,
            'title' => 'Missed Pickup',
            'description' => 'Truck missed corner street',
        ])->assertCreated();
        $this->postJson('/api/reports', [
            'barangay_id' => $brgy->id,
            'title' => 'Missed Pickup',
            'description' => 'Truck missed corner street',
        ])->assertStatus(409);
    }

    public function test_dashboard_contracts_overview_rbac_and_vendor_inspection_scores(): void
    {
        $superRole = Role::firstOrCreate(['name' => 'super_admin']);
        $adminRole = Role::firstOrCreate(['name' => 'barangay_admin']);
        $vendorRole = Role::firstOrCreate(['name' => 'vendor']);

        $brgy1 = Barangay::create(['name' => 'Barangay 1', 'code' => 'BRGY-1', 'is_active' => true]);
        $brgy2 = Barangay::create(['name' => 'Barangay 2', 'code' => 'BRGY-2', 'is_active' => true]);

        $super = User::factory()->create();
        $super->roles()->sync([$superRole->id]);

        $brgyAdmin = User::factory()->create(['barangay_id' => $brgy1->id]);
        $brgyAdmin->roles()->sync([$adminRole->id]);

        Sanctum::actingAs($super);
        $this->getJson('/api/analytics/overview')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['totals' => ['users', 'residents', 'barangay_admins', 'inspectors'], 'dispatch_readiness']);

        // Barangay Admin cannot override ?barangay_id=2
        Sanctum::actingAs($brgyAdmin);
        $this->getJson("/api/overview/summary?barangay_id={$brgy2->id}")
            ->assertOk()
            ->assertJsonPath('barangay.id', $brgy1->id);

        // Vendor inspections returns actual total_score and grade_letter (not 0 / C)
        $vendorUser = User::factory()->create();
        $vendorUser->roles()->sync([$vendorRole->id]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'vendor_code' => 'VND-SCORE-1',
            'business_name' => 'Score Stall',
            'owner_name' => $vendorUser->name,
            'market' => 'Carmen Public Market',
            'stall_number' => 'Stall #22',
            'status' => 'active',
        ]);
        Inspection::create([
            'vendor_id' => $vendor->id,
            'inspector_id' => $super->id,
            'hygiene_system' => 5,
            'condition_of_premises' => 5,
            'total_score' => 95,
            'grade_letter' => 'A',
            'status' => 'completed',
            'decision' => 'accepted',
            'inspected_at' => now(),
        ]);

        Sanctum::actingAs($vendorUser);
        $this->getJson('/api/vendor/inspections')
            ->assertOk()
            ->assertJsonPath('data.0.total_score', 95)
            ->assertJsonPath('data.0.grade', 'A');
    }
}
