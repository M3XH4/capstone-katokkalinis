<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionRoute;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverAssignmentConstraintTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_prevents_duplicate_driver_across_multiple_trucks_and_active_route_double_booking(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $driver = $this->createUserWithRole('driver');
        $driver2 = $this->createUserWithRole('driver');

        $brgy = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'BRGY-001',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        // Assign $driver to Truck 1
        $t1Res = $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-10',
            'plate_number' => 'KAL-910',
            'driver_id' => $driver->id,
            'status' => 'available',
        ]);
        $t1Res->assertStatus(201);
        $truck1Id = $t1Res->json('truck.id');

        // Reject assigning the SAME $driver to Truck 2
        $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-11',
            'plate_number' => 'KAL-911',
            'driver_id' => $driver->id,
            'status' => 'available',
        ])->assertStatus(422);

        // Create Truck 2 with $driver2, then try updating it to $driver -> rejected
        $t2Res = $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-12',
            'plate_number' => 'KAL-912',
            'driver_id' => $driver2->id,
            'status' => 'available',
        ]);
        $t2Res->assertStatus(201);
        $truck2Id = $t2Res->json('truck.id');

        $this->putJson("/api/trucks/{$truck2Id}", [
            'driver_id' => $driver->id,
        ])->assertStatus(422);

        $upcomingDate = now('Asia/Manila')->addDay()->toDateString();
        $nextDayDate = now('Asia/Manila')->addDays(2)->toDateString();

        // Assign an active route to Truck 1 / $driver
        $r1Res = $this->postJson('/api/collection-routes', [
            'route_name' => 'Morning Run',
            'truck_id' => $truck1Id,
            'assigned_personnel_id' => $driver->id,
            'barangay_id' => $brgy->id,
            'start_location' => 'CLENRO Depot',
            'end_location' => 'Pagalungan Landfill',
            'collection_stops' => [['name' => 'Barangay 1', 'duration_minutes' => 20]],
            'collection_date' => $upcomingDate,
            'start_time' => '07:00',
            'status' => 'ongoing',
        ]);
        $r1Res->assertStatus(201);
        $route1Id = $r1Res->json('route.id');

        // Attempt to assign $driver to another active route (even on Truck 2) -> rejected
        $this->postJson('/api/collection-routes', [
            'route_name' => 'Duplicate Driver Run',
            'truck_id' => $truck2Id,
            'assigned_personnel_id' => $driver->id,
            'barangay_id' => $brgy->id,
            'start_location' => 'CLENRO Depot',
            'end_location' => 'Pagalungan Landfill',
            'collection_stops' => [['name' => 'Barangay 1', 'duration_minutes' => 20]],
            'collection_date' => $upcomingDate,
            'start_time' => '09:00',
            'status' => 'scheduled',
        ])->assertStatus(422);

        // Options endpoint marks Truck 1 and $driver as busy
        $optRes = $this->getJson('/api/collection-routes/options')->assertStatus(200);
        $busyVehicle = collect($optRes->json('vehicles'))->firstWhere('id', $truck1Id);
        $busyDriver = collect($optRes->json('personnel'))->firstWhere('id', $driver->id);
        $this->assertTrue((bool) ($busyVehicle['has_active_route'] ?? false));
        $this->assertTrue((bool) ($busyDriver['has_active_route'] ?? false));

        // Complete Route 1 -> $driver can now be assigned to a new route
        $this->putJson("/api/collection-routes/{$route1Id}", ['status' => 'completed'])->assertStatus(200);

        $this->postJson('/api/collection-routes', [
            'route_name' => 'Next Shift Run',
            'truck_id' => $truck1Id,
            'assigned_personnel_id' => $driver->id,
            'barangay_id' => $brgy->id,
            'start_location' => 'CLENRO Depot',
            'end_location' => 'Pagalungan Landfill',
            'collection_stops' => [['name' => 'Barangay 1', 'duration_minutes' => 20]],
            'collection_date' => $nextDayDate,
            'start_time' => '07:00',
            'status' => 'scheduled',
        ])->assertStatus(201);
    }
}
