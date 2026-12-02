<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionRoute;
use App\Models\CollectionSchedule;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Batch3CollectionSchedulingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_options_returns_real_barangays_with_coordinates_default_schedule_and_distinct_vehicle_capacities(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $driver1 = $this->createUserWithRole('driver');
        $driver2 = $this->createUserWithRole('driver');

        $brgyWithCoords = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'latitude' => 8.4745000,
            'longitude' => 124.6432000,
            'is_active' => true,
        ]);

        $brgyMissingCoords = Barangay::create([
            'name' => 'Barangay NoGPS',
            'code' => 'BRGY-999',
            'city' => 'Cagayan de Oro City',
            'latitude' => null,
            'longitude' => null,
            'is_active' => true,
        ]);

        CollectionSchedule::create([
            'barangay_id' => $brgyWithCoords->id,
            'date' => '2026-12-10',
            'day' => 'Thursday',
            'pickup_time' => '06:30:00',
            'schedule_type' => 'regular',
            'active' => true,
            'status' => 'scheduled',
        ]);

        $compactor = Truck::create([
            'truck_number' => 'TRK-COMP-1',
            'plate_number' => 'KAL-201',
            'driver_id' => $driver1->id,
            'truck_type' => 'Compactor (6.5T)',
            'capacity' => '12 m³ (6.5 MT)',
            'capacity_tons' => 6.50,
            'status' => 'available',
        ]);

        $miniDump = Truck::create([
            'truck_number' => 'TRK-MINI-1',
            'plate_number' => 'KAL-202',
            'driver_id' => $driver2->id,
            'truck_type' => 'Mini Dump Truck',
            'capacity' => '3.0 MT',
            'capacity_tons' => 3.00,
            'status' => 'available',
        ]);

        $missingCapTruck = Truck::create([
            'truck_number' => 'TRK-NOCAP-1',
            'plate_number' => 'KAL-203',
            'truck_type' => 'Tricycle / Auto Rickshaw',
            'capacity' => null,
            'capacity_tons' => null,
            'status' => 'available',
        ]);

        Sanctum::actingAs($admin);

        // 1. Barangay retrieval
        $brgyRes = $this->getJson('/api/barangays?fresh=1');
        $brgyRes->assertOk()->assertJsonPath('success', true);
        $this->assertCount(2, $brgyRes->json('barangays'));

        // 2. Options retrieval (barangays + vehicles + vehicle_types + capacities)
        $optRes = $this->getJson('/api/collection-routes/options');
        $optRes->assertOk()->assertJsonPath('success', true);

        $barangays = collect($optRes->json('barangays'))->keyBy('id');
        $this->assertTrue($barangays[$brgyWithCoords->id]['has_coordinates']);
        $this->assertEquals(8.4745, $barangays[$brgyWithCoords->id]['latitude']);
        $this->assertEquals('06:30', $barangays[$brgyWithCoords->id]['default_schedule']['pickup_time']);
        $this->assertFalse($barangays[$brgyMissingCoords->id]['has_coordinates']);
        $this->assertNull($barangays[$brgyMissingCoords->id]['latitude']);

        $vehicles = collect($optRes->json('vehicles'))->keyBy('id');
        $this->assertEquals(6.5, $vehicles[$compactor->id]['max_capacity_tons']);
        $this->assertFalse($vehicles[$compactor->id]['capacity_missing']);
        $this->assertEquals(3.0, $vehicles[$miniDump->id]['max_capacity_tons']);
        $this->assertFalse($vehicles[$miniDump->id]['capacity_missing']);
        $this->assertNull($vehicles[$missingCapTruck->id]['max_capacity_tons']);
        $this->assertTrue($vehicles[$missingCapTruck->id]['capacity_missing']);
    }

    public function test_redesigned_schedule_creation_persists_osrm_metrics_and_driver_retrieves_only_assigned_schedules(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $driver1 = $this->createUserWithRole('driver');
        $driver2 = $this->createUserWithRole('driver');
        $resident = $this->createUserWithRole('resident');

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

        $truck1 = Truck::create([
            'truck_number' => 'TRK-01',
            'plate_number' => 'KAL-101',
            'driver_id' => $driver1->id,
            'truck_type' => 'Compactor (6.5T)',
            'capacity' => '12 m³ (6.5 MT)',
            'capacity_tons' => 6.50,
            'status' => 'available',
        ]);

        // Super Admin submits redesigned Batch 2 payload (no route_name, no start/end, no expected_load)
        Sanctum::actingAs($admin);
        $createRes = $this->postJson('/api/collection-routes', [
            'barangay_id' => $brgy1->id,
            'schedule_mode' => 'custom',
            'collection_date' => '2026-12-15',
            'start_time' => '07:15',
            'collection_stops' => [
                ['name' => 'Barangay 1'],
                ['name' => 'Barangay 2'],
            ],
            'truck_id' => $truck1->id,
            'assigned_personnel_id' => $driver1->id,
            'distance_km' => 0.72,
            'travel_duration_minutes' => 4,
            'estimated_duration_minutes' => 4,
            'status' => 'scheduled',
        ]);

        $createRes->assertStatus(201)->assertJsonPath('success', true);
        $routeId = $createRes->json('route.id');

        // Verify database persistence in collection_routes & synced collection_schedules
        $this->assertDatabaseHas('collection_routes', [
            'id' => $routeId,
            'barangay_id' => $brgy1->id,
            'truck_id' => $truck1->id,
            'assigned_personnel_id' => $driver1->id,
            'distance_km' => 0.72,
            'estimated_duration_minutes' => 4,
            'status' => 'scheduled',
        ]);

        $this->assertDatabaseHas('collection_schedules', [
            'barangay_id' => $brgy1->id,
            'active' => 1,
        ]);

        // Existing /api/schedules endpoint continues to work
        $pubSchedRes = $this->getJson('/api/schedules?barangay_id=' . $brgy1->id);
        $pubSchedRes->assertOk()->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(1, $pubSchedRes->json('count'));

        // Driver 1 retrieves their assigned schedule via GET /api/driver/schedules
        Sanctum::actingAs($driver1);
        $drv1Res = $this->getJson('/api/driver/schedules');
        $drv1Res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('schedules.0.id', $routeId)
            ->assertJsonPath('schedules.0.barangay_id', $brgy1->id)
            ->assertJsonPath('schedules.0.truck_id', $truck1->id)
            ->assertJsonPath('schedules.0.assigned_vehicle.max_capacity_tons', 6.5)
            ->assertJsonPath('schedules.0.collection_date', '2026-12-15')
            ->assertJsonPath('schedules.0.start_time', '07:15')
            ->assertJsonPath('schedules.0.distance_km', 0.72);

        // Driver 2 (unassigned) sees 0 schedules (no cross-driver leakage)
        Sanctum::actingAs($driver2);
        $drv2Res = $this->getJson('/api/driver/schedules');
        $drv2Res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 0);

        // Resident cannot access driver schedules endpoint (proper authorization)
        Sanctum::actingAs($resident);
        $this->getJson('/api/driver/schedules')->assertStatus(403);
    }
}
