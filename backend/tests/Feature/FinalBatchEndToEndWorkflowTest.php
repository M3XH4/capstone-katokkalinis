<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinalBatchEndToEndWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName, ?int $barangayId = null): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::factory()->create(['barangay_id' => $barangayId]);
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_all_nine_end_to_end_workflows_and_role_isolation(): void
    {
        $brgy1 = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'latitude' => 8.4745000,
            'longitude' => 124.6432000,
            'is_active' => true,
        ]);
        $brgy2 = Barangay::create([
            'name' => 'Barangay 2',
            'code' => 'BRGY-002',
            'city' => 'Cagayan de Oro City',
            'latitude' => 8.4758000,
            'longitude' => 124.6441000,
            'is_active' => true,
        ]);

        $superAdmin = $this->createUserWithRole('super_admin');
        $barangayAdmin = $this->createUserWithRole('barangay_admin', $brgy1->id);
        $driver1 = $this->createUserWithRole('driver');
        $driver2 = $this->createUserWithRole('driver');
        $resident = $this->createUserWithRole('resident', $brgy1->id);

        $truck1 = Truck::create([
            'truck_number' => 'TRK-W1',
            'plate_number' => 'KAL-501',
            'driver_id' => $driver1->id,
            'truck_type' => 'Compactor (6.5T)',
            'capacity' => '12 m³ (6.5 MT)',
            'capacity_tons' => 6.50,
            'current_load_tons' => 0.00,
            'status' => 'available',
        ]);

        $scheduleDate = now('Asia/Manila')->addDays(2)->toDateString();

        // WORKFLOW 1, 2, 3: Super Admin creates schedule, assigns vehicle & driver, configures route stops
        Sanctum::actingAs($superAdmin);
        $createRes = $this->postJson('/api/collection-routes', [
            'barangay_id' => $brgy1->id,
            'collection_date' => $scheduleDate,
            'start_time' => '06:45',
            'collection_stops' => [
                ['name' => 'Barangay 1'],
                ['name' => 'Barangay 2'],
            ],
            'truck_id' => $truck1->id,
            'assigned_personnel_id' => $driver1->id,
            'distance_km' => 0.85,
            'travel_duration_minutes' => 5,
            'estimated_duration_minutes' => 5,
            'status' => 'scheduled',
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('route.assigned_vehicle.max_capacity_tons', 6.5)
            ->assertJsonPath('route.distance_km', 0.85)
            ->assertJsonPath('route.estimated_duration_minutes', 5);
        $routeId = $createRes->json('route.id');

        // Driver 1 retrieves assigned schedule, vehicle capacity, and stops
        Sanctum::actingAs($driver1);
        $this->getJson('/api/driver/schedules')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('schedules.0.id', $routeId)
            ->assertJsonPath('schedules.0.assigned_vehicle.max_capacity_tons', 6.5)
            ->assertJsonPath('schedules.0.total_stops_count', 2);

        // WORKFLOW 4 & 5: Driver starts collection and completes Stop #1 -> Super Admin sees updated progress
        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'start_route',
            'status' => 'ongoing',
        ])->assertOk();

        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'complete_stop',
            'stop_order' => 1,
            'stop_name' => 'Barangay 1',
            'completed' => true,
        ])->assertOk();

        // WORKFLOW 6: Driver updates garbage capacity -> Super Admin sees updated capacity
        $this->postJson('/api/driver/garbage-capacity', [
            'fill_percentage' => 80,
            'truck_id' => $truck1->id,
        ])->assertOk()
            ->assertJsonPath('fill_percentage', 80)
            ->assertJsonPath('current_load_tons', 5.2);

        Sanctum::actingAs($superAdmin);
        $this->getJson("/api/collection-routes/{$routeId}")
            ->assertOk()
            ->assertJsonPath('route.status', 'ongoing')
            ->assertJsonPath('route.completed_stops_count', 1);

        $trucksRes = $this->getJson('/api/trucks')->assertOk();
        $foundTruck = collect($trucksRes->json('trucks'))->firstWhere('id', $truck1->id);
        $this->assertEquals(5.2, (float) $foundTruck['current_load_tons']);

        // WORKFLOW 7: Resident submits report -> Super Admin sees report
        Sanctum::actingAs($resident);
        $repRes = $this->postJson('/api/reports', [
            'title' => 'Overflowing Bin',
            'description' => 'Corner roadside bin needs clearing.',
            'barangay_id' => $brgy1->id,
            'location' => 'Barangay 1',
        ]);
        $repRes->assertStatus(201);
        $reportId = $repRes->json('report.id');

        Sanctum::actingAs($superAdmin);
        $adminReps = $this->getJson('/api/reports')->assertOk();
        $this->assertTrue(collect($adminReps->json('reports'))->contains('id', $reportId));

        // WORKFLOW 8: Super Admin updates schedule time -> Driver & Resident retrieve updated schedule
        $this->putJson("/api/collection-routes/{$routeId}", [
            'start_time' => '08:00',
        ])->assertOk();

        Sanctum::actingAs($driver1);
        $this->getJson('/api/driver/schedules')
            ->assertOk()
            ->assertJsonPath('schedules.0.start_time', '08:00');

        // WORKFLOW 9: Unauthorized role / cross-driver spoofing rejected by backend
        Sanctum::actingAs($driver2);
        // Driver 2 attempting to spoof driver1's ID on /collection-routes MUST receive 0 routes
        $this->getJson('/api/collection-routes?driver_id=' . $driver1->id)
            ->assertOk()
            ->assertJsonPath('count', 0);
        // Driver 2 cannot access Super Admin endpoints
        $this->getJson('/api/activity-logs')->assertStatus(403);
        $this->postJson('/api/collection-routes', ['barangay_id' => $brgy1->id])->assertStatus(403);

        Sanctum::actingAs($resident);
        $this->getJson('/api/driver/schedules')->assertStatus(403);
        $this->getJson('/api/collection-routes/options')->assertStatus(403);

        Sanctum::actingAs($barangayAdmin);
        // Barangay Admin cannot access Super Admin exclusive endpoints (e.g. activity-logs, report deletion)
        $this->getJson('/api/activity-logs')->assertStatus(403);
        $this->deleteJson("/api/reports/{$reportId}")->assertStatus(403);
    }
}
