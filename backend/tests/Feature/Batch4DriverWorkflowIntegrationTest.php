<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Batch4DriverWorkflowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_full_super_admin_to_driver_workflow_vehicle_selection_stop_completion_and_garbage_capacity(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $driver1 = $this->createUserWithRole('driver');
        $driver2 = $this->createUserWithRole('driver');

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

        $availableTruck = Truck::create([
            'truck_number' => 'TRK-AVAIL-1',
            'plate_number' => 'KAL-301',
            'driver_id' => null,
            'truck_type' => 'Compactor (6.5T)',
            'capacity' => '12 m³ (6.5 MT)',
            'capacity_tons' => 6.50,
            'current_load_tons' => 0.00,
            'status' => 'available',
        ]);

        $otherDriverTruck = Truck::create([
            'truck_number' => 'TRK-OTHER-2',
            'plate_number' => 'KAL-302',
            'driver_id' => $driver2->id,
            'truck_type' => 'Mini Dump Truck',
            'capacity' => '3.0 MT',
            'capacity_tons' => 3.00,
            'current_load_tons' => 0.00,
            'status' => 'available',
        ]);

        // 1. Driver 1 checks available vehicles (sees only unassigned available truck, NOT Driver 2's truck)
        Sanctum::actingAs($driver1);
        $vehRes = $this->getJson('/api/driver/vehicles');
        $vehRes->assertOk()->assertJsonPath('success', true);
        $vehIds = collect($vehRes->json('vehicles'))->pluck('id')->all();
        $this->assertContains($availableTruck->id, $vehIds);
        $this->assertNotContains($otherDriverTruck->id, $vehIds);

        // Unauthorized attempt to select Driver 2's vehicle -> 403
        $this->postJson('/api/driver/select-vehicle', ['truck_id' => $otherDriverTruck->id])
            ->assertStatus(403);

        // Driver 1 selects available vehicle
        $selectRes = $this->postJson('/api/driver/select-vehicle', ['truck_id' => $availableTruck->id]);
        $selectRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('truck.truck_id', $availableTruck->id)
            ->assertJsonPath('truck.max_capacity_tons', 6.5);

        // 2. Super Admin creates collection schedule for Barangay 1 & 2 assigned to Driver 1 + Truck
        Sanctum::actingAs($admin);
        $schedRes = $this->postJson('/api/collection-routes', [
            'barangay_id' => $brgy1->id,
            'collection_date' => '2026-12-20',
            'start_time' => '06:30',
            'collection_stops' => [
                ['name' => 'Barangay 1'],
                ['name' => 'Barangay 2'],
            ],
            'truck_id' => $availableTruck->id,
            'assigned_personnel_id' => $driver1->id,
            'distance_km' => 1.15,
            'travel_duration_minutes' => 6,
            'estimated_duration_minutes' => 6,
            'status' => 'scheduled',
        ]);
        $schedRes->assertStatus(201);
        $routeId = $schedRes->json('route.id');

        // 3. Driver 1 retrieves assigned schedule & starts collection
        Sanctum::actingAs($driver1);
        $this->getJson('/api/driver/schedules')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('schedules.0.id', $routeId);

        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'start_route',
            'status' => 'ongoing',
        ])->assertOk()->assertJsonPath('success', true);

        // 4. Driver 1 completes Stop #1
        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'complete_stop',
            'stop_order' => 1,
            'stop_name' => 'Barangay 1',
            'completed' => true,
        ])->assertOk()->assertJsonPath('success', true);

        // 5. Driver 1 updates garbage capacity to 65% (65% of 6.50t = 4.23t)
        $capRes = $this->postJson('/api/driver/garbage-capacity', [
            'fill_percentage' => 65,
            'truck_id' => $availableTruck->id,
        ]);
        $capRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('fill_percentage', 65)
            ->assertJsonPath('max_capacity_tons', 6.5)
            ->assertJsonPath('current_load_tons', 4.23);

        // Driver 2 cannot modify Driver 1's vehicle capacity -> 403
        Sanctum::actingAs($driver2);
        $this->postJson('/api/driver/garbage-capacity', [
            'fill_percentage' => 90,
            'truck_id' => $availableTruck->id,
        ])->assertStatus(403);

        // 6. Super Admin sees updated collection progress & updated truck garbage load
        Sanctum::actingAs($admin);
        $adminRouteRes = $this->getJson("/api/collection-routes/{$routeId}");
        $adminRouteRes->assertOk()
            ->assertJsonPath('route.completed_stops_count', 1)
            ->assertJsonPath('route.total_stops_count', 2);

        $adminTrucksRes = $this->getJson('/api/trucks');
        $adminTrucksRes->assertOk();
        $updatedTruck = collect($adminTrucksRes->json('trucks'))->firstWhere('id', $availableTruck->id);
        $this->assertEquals(4.23, (float) $updatedTruck['current_load_tons']);
        $this->assertEquals(6.5, (float) $updatedTruck['capacity_tons']);
    }
}
