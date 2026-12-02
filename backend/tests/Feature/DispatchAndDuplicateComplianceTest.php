<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionSchedule;
use App\Models\Driver;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DispatchAndDuplicateComplianceTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $driver1;
    private User $driver2;
    private User $reliefDriver;
    private Truck $truck1;
    private Truck $truck2;
    private Barangay $brgy1;
    private Barangay $brgy2;

    protected function setUp(): void
    {
        parent::setUp();

        $saRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $drvRole = Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);

        $this->superAdmin = User::factory()->create([
            'name' => 'CLENRO Super Admin',
            'email' => 'sa.dispatch@katokkalinis.com',
        ]);
        $this->superAdmin->roles()->sync([$saRole->id]);

        $this->driver1 = User::factory()->create([
            'name' => 'Juan Driver',
            'email' => 'juan.d@katokkalinis.com',
            'employee_code' => 'DRV-101',
            'personnel_status' => 'active',
        ]);
        $this->driver1->roles()->sync([$drvRole->id]);
        Driver::create(['user_id' => $this->driver1->id, 'license_number' => 'LIC-001', 'status' => 'available']);

        $this->driver2 = User::factory()->create([
            'name' => 'Carlos Driver',
            'email' => 'carlos.d@katokkalinis.com',
            'employee_code' => 'DRV-102',
            'personnel_status' => 'active',
        ]);
        $this->driver2->roles()->sync([$drvRole->id]);
        Driver::create(['user_id' => $this->driver2->id, 'license_number' => 'LIC-002', 'status' => 'available']);

        $this->reliefDriver = User::factory()->create([
            'name' => 'Relief Operator',
            'email' => 'relief.d@katokkalinis.com',
            'employee_code' => 'DRV-103',
            'personnel_status' => 'active',
        ]);
        $this->reliefDriver->roles()->sync([$drvRole->id]);
        Driver::create(['user_id' => $this->reliefDriver->id, 'license_number' => 'LIC-003', 'status' => 'available']);

        $this->truck1 = Truck::create([
            'truck_number' => 'TRK-01',
            'plate_number' => 'KAL-101',
            'driver_id' => $this->driver1->id,
            'truck_type' => 'Compactor Truck',
            'capacity' => '12 m³ (Approx. 6.5 MT)',
            'capacity_tons' => 6.5,
            'crew_size' => 3,
            'operating_zone' => 'Barangay 1',
            'status' => 'available',
        ]);

        $this->truck2 = Truck::create([
            'truck_number' => 'TRK-02',
            'plate_number' => 'KAL-102',
            'driver_id' => $this->driver2->id,
            'truck_type' => 'Dump Truck',
            'capacity' => '10 m³ (Approx. 5.0 MT)',
            'capacity_tons' => 5.0,
            'crew_size' => 3,
            'operating_zone' => 'Barangay 2',
            'status' => 'available',
        ]);

        $this->brgy1 = Barangay::create([
            'name' => 'Barangay 1',
            'code' => 'CDO-B01',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $this->brgy2 = Barangay::create([
            'name' => 'Barangay 2',
            'code' => 'CDO-B02',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);
    }

    public function test_prevents_driver_duplication_across_trucks_and_duplicate_licenses_plates_and_codes(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // 1. Block assigning driver1 (on TRK-01) to a new truck
        $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-03',
            'plate_number' => 'KAL-103',
            'driver_id' => $this->driver1->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['driver_id']);

        // 2. Block normalized plate duplicate ("KAL 101" vs "KAL-101")
        $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-04',
            'plate_number' => 'KAL 101',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['plate_number']);

        // 3. Block employee creation from stealing TRK-01 from driver1
        $this->postJson('/api/employees', [
            'name' => 'New Stealer Driver',
            'email' => 'stealer@katokkalinis.com',
            'password' => 'Secret@123',
            'role' => 'driver',
            'employee_code' => 'DRV-200',
            'license_no' => 'LIC-200',
            'assigned_truck_id' => $this->truck1->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['assigned_truck_id']);

        // 4. Block duplicate license_no and duplicate employee_code
        $this->postJson('/api/employees', [
            'name' => 'Duplicate Lic Driver',
            'email' => 'duplic@katokkalinis.com',
            'password' => 'Secret@123',
            'role' => 'driver',
            'employee_code' => 'DRV-201',
            'license_no' => 'lic-001',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['license_no']);

        $this->postJson('/api/employees', [
            'name' => 'Duplicate Code Driver',
            'email' => 'dupcode@katokkalinis.com',
            'password' => 'Secret@123',
            'role' => 'driver',
            'employee_code' => 'DRV-101',
            'license_no' => 'LIC-202',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['employee_code']);
    }

    public function test_blocks_overlapping_double_booking_but_allows_same_vehicle_different_place_non_overlapping(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $date = now()->addDays(2)->toDateString();

        // Trip 1: TRK-01 + driver1 at 07:00 - 08:30 (Barangay 1)
        $this->postJson('/api/collection-routes', [
            'route_name' => 'Morning Run 1',
            'truck_id' => $this->truck1->id,
            'start_location' => 'Depot',
            'end_location' => 'Landfill',
            'collection_stops' => ['Barangay 1'],
            'collection_date' => $date,
            'start_time' => '07:00',
            'estimated_duration_minutes' => 90,
        ])->assertCreated()
            ->assertJsonPath('route.assigned_personnel_id', $this->driver1->id)
            ->assertJsonPath('route.shift', 'morning');

        // Overlapping Trip on same TRK-01 at 07:45 -> BLOCKED (422)
        $this->postJson('/api/collection-routes', [
            'route_name' => 'Overlapping Run',
            'truck_id' => $this->truck1->id,
            'start_location' => 'Depot',
            'end_location' => 'Landfill',
            'collection_stops' => ['Barangay 2'],
            'collection_date' => $date,
            'start_time' => '07:45',
            'estimated_duration_minutes' => 60,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['truck_id']);

        // Non-overlapping Trip 2 (Same Vehicle, Different Place) at 10:00 -> ALLOWED (201)
        $this->postJson('/api/collection-routes', [
            'route_name' => 'Midday Run 2',
            'truck_id' => $this->truck1->id,
            'start_location' => 'Depot',
            'end_location' => 'Landfill',
            'collection_stops' => ['Barangay 2'],
            'collection_date' => $date,
            'start_time' => '10:00',
            'estimated_duration_minutes' => 60,
        ])->assertCreated();
    }

    public function test_blocks_unavailable_drivers_supports_relief_reassignment_reschedule_and_stop_order(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $date = now()->addDays(3)->toDateString();

        // Mark driver2 absent in attendance on $date
        Attendance::create([
            'user_id' => $this->driver2->id,
            'date' => $date,
            'status' => 'absent',
        ]);

        // Dispatching TRK-02 with absent driver2 is blocked
        $this->postJson('/api/collection-routes', [
            'route_name' => 'Blocked Absent Run',
            'truck_id' => $this->truck2->id,
            'start_location' => 'Depot',
            'end_location' => 'Landfill',
            'collection_stops' => ['Barangay 2'],
            'collection_date' => $date,
            'start_time' => '08:00',
            'estimated_duration_minutes' => 60,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['assigned_personnel_id']);

        // Dispatching TRK-01 with 2 stops succeeds
        $routeRes = $this->postJson('/api/collection-routes', [
            'route_name' => 'Two Stop Run',
            'truck_id' => $this->truck1->id,
            'start_location' => 'Depot',
            'end_location' => 'Landfill',
            'collection_stops' => ['Barangay 1', 'Barangay 2'],
            'collection_date' => $date,
            'start_time' => '08:00',
            'estimated_duration_minutes' => 90,
        ])->assertCreated();
        $routeId = (int) $routeRes->json('route.id');

        // Reassign to reliefDriver with audit trail
        $this->postJson("/api/collection-routes/{$routeId}/reassign-driver", [
            'assigned_personnel_id' => $this->reliefDriver->id,
            'substitute_reason' => 'Primary driver sick leave',
        ])->assertOk()
            ->assertJsonPath('route.assigned_personnel_id', $this->reliefDriver->id)
            ->assertJsonPath('route.original_driver_id', $this->driver1->id)
            ->assertJsonPath('route.substitute_reason', 'Primary driver sick leave');

        // Dedicated reschedule moves date and cleans up stale old-date collection_schedules row
        $newDate = now()->addDays(4)->toDateString();
        $this->assertTrue(CollectionSchedule::whereDate('date', $date)->where('barangay_id', $this->brgy1->id)->exists());

        $this->postJson("/api/collection-routes/{$routeId}/reschedule", [
            'collection_date' => $newDate,
            'start_time' => '09:00',
            'reschedule_reason' => 'weather_or_road_block',
        ])->assertOk()
            ->assertJsonPath('route.collection_date', $newDate)
            ->assertJsonPath('route.reschedule_count', 1)
            ->assertJsonPath('route.reschedule_reason', 'weather_or_road_block');

        $this->assertFalse(CollectionSchedule::whereDate('date', $date)->where('barangay_id', $this->brgy1->id)->exists());
        $this->assertTrue(CollectionSchedule::whereDate('date', $newDate)->where('barangay_id', $this->brgy1->id)->exists());

        // Enforce sequential stop order (cannot complete Stop #2 before Stop #1)
        Sanctum::actingAs($this->reliefDriver);
        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'complete_stop',
            'stop_order' => 2,
        ])->assertStatus(422);

        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'complete_stop',
            'stop_order' => 1,
        ])->assertOk();

        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'complete_stop',
            'stop_order' => 2,
        ])->assertOk();
    }

    public function test_dispatch_recommendations_api_calculates_priority_trucks_needed_and_readiness(): void
    {
        Sanctum::actingAs($this->superAdmin);

        ClenroPileupReport::create([
            'incident_code' => 'CDO-B01-2026-9991',
            'location_zone' => 'Barangay 1',
            'barangay_number' => 1,
            'specific_landmark' => 'Main Road',
            'latitude' => 8.48,
            'longitude' => 124.64,
            'incident_date' => now()->subDays(2),
            'sla_status' => 'breached_24h',
            'waste_volume_m3' => 22.5,
            'estimated_tonnage' => 9.0,
            'severity' => 'critical',
            'waste_category' => 'household_unsegregated',
            'root_cause' => 'delayed_contractor_dispatch',
            'status' => 'resolved',
        ]);

        $res = $this->getJson('/api/dispatch/recommendations')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('metrics.total_trucks', 2)
            ->assertJsonPath('metrics.ready_trucks_count', 2)
            ->assertJsonPath('metrics.total_drivers', 3)
            ->assertJsonPath('metrics.available_drivers', 3)
            ->assertJsonPath('priority_barangays.0.barangay_name', 'Barangay 1');

        // 9.0 tons + pickup gap / avg 5.75t truck capacity -> needs 2 trucks/trips
        $this->assertGreaterThanOrEqual(2, (int) $res->json('priority_barangays.0.trucks_needed'));
    }
}
