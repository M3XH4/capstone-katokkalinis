<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\ClenroPileupReport;
use App\Models\CollectionLog;
use App\Models\Contractor;
use App\Models\Driver;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TruckDssConnectionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $driverUser;
    private Contractor $contractor;
    private Truck $truck;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $driverRole = Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'admin-dss@katokkalinis.com',
        ]);
        $this->superAdmin->roles()->sync([$adminRole->id]);

        $this->driverUser = User::factory()->create([
            'name' => 'Ramon Bautista',
            'email' => 'ramon@katokkalinis.com',
            'employee_code' => 'CLENRO-DRV-901',
            'phone' => '09171234567',
            'assigned_zone' => 'Barangay 15 Corridor',
        ]);
        $this->driverUser->roles()->sync([$driverRole->id]);

        Driver::create([
            'user_id' => $this->driverUser->id,
            'license_number' => 'DL-901',
            'status' => 'available',
        ]);

        $this->contractor = Contractor::create([
            'contractor_code' => 'CON-IPM-002',
            'company_name' => 'IPM CDO Urban Waste Haulers',
            'contact_person' => 'Engr. Cruz',
            'contact_number' => '09178889999',
            'email' => 'ipm@katokkalinis.com',
            'status' => 'active',
        ]);

        $this->truck = Truck::create([
            'truck_number' => 'TRK-02',
            'plate_number' => 'KAL-102',
            'driver_id' => $this->driverUser->id,
            'contractor_id' => $this->contractor->id,
            'truck_type' => 'Dump Truck',
            'capacity' => '10 m³',
            'operating_zone' => 'Barangay 15',
            'status' => 'available',
        ]);

        Barangay::create([
            'name' => 'Barangay 15',
            'code' => 'CDO-BRGY-15',
            'city' => 'Cagayan de Oro City',
            'latitude' => 8.4810,
            'longitude' => 124.6490,
            'is_active' => true,
        ]);
    }

    public function test_mobile_driver_assigned_truck_status_and_collection_log_syncs_to_monitor_truck_and_clenro_dss(): void
    {
        Sanctum::actingAs($this->driverUser);

        // 1. Mobile resolves authenticated driver's real assigned truck (not hardcoded KAL-104)
        $statusRes = $this->getJson('/api/driver/status')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('my_truck.plate_number', 'KAL-102')
            ->assertJsonPath('my_truck.driver_employee_code', 'CLENRO-DRV-901')
            ->assertJsonPath('my_truck.contractor_name', 'IPM CDO Urban Waste Haulers');

        // 2. Driver submits collection log on mobile with plate_number -> attaches to truck & syncs CLENRO DSS
        $createRes = $this->postJson('/api/driver/collection-logs', [
            'amount_collected' => 4.50,
            'unit' => 'tons',
            'barangay_name' => 'Barangay 15',
            'plate_number' => 'KAL-102',
            'waste_type' => 'Residual',
            'notes' => 'Morning pickup sweep',
            'idempotency_key' => 'test-sync-log-1',
        ])->assertCreated()
            ->assertJsonPath('data.truck.plate_number', 'KAL-102')
            ->assertJsonPath('data.pileup_report.location_zone', 'Barangay 15');

        $logId = $createRes->json('data.id');

        $this->assertDatabaseHas('collection_logs', [
            'id' => $logId,
            'truck_id' => $this->truck->id,
            'driver_id' => $this->driverUser->id,
            'amount_collected' => 4.50,
        ]);

        $this->assertDatabaseHas('clenro_pileup_reports', [
            'collection_log_id' => $logId,
            'location_zone' => 'Barangay 15',
            'estimated_tonnage' => 4.50,
            'waste_volume_m3' => 11.25,
            'truck_plate' => 'KAL-102',
            'contractor_assigned' => 'IPM CDO Urban Waste Haulers',
        ]);

        // 3. Typo correction recalibrates the existing CLENRO DSS entry without duplicating rows
        $this->putJson("/api/driver/collection-logs/{$logId}", [
            'amount_collected' => 6.20,
            'reason' => 'Weighbridge verified correction',
        ])->assertOk();

        $this->assertSame(1, ClenroPileupReport::where('collection_log_id', $logId)->count());
        $this->assertDatabaseHas('clenro_pileup_reports', [
            'collection_log_id' => $logId,
            'estimated_tonnage' => 6.20,
            'waste_volume_m3' => 15.50,
            'status' => 'in_progress',
        ]);

        // 4. Finalize locks log and marks CLENRO entry resolved
        $this->postJson("/api/driver/collection-logs/{$logId}/finalize")->assertOk();
        $this->assertDatabaseHas('clenro_pileup_reports', [
            'collection_log_id' => $logId,
            'status' => 'resolved',
        ]);

        // 5. Monitor Truck reflects updated total weight & personnel metadata
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/trucks')
            ->assertOk()
            ->assertJsonPath('trucks.0.total_weight_collected', 6.2)
            ->assertJsonPath('trucks.0.driver.employee_code', 'CLENRO-DRV-901')
            ->assertJsonPath('trucks.0.contractor.company_name', 'IPM CDO Urban Waste Haulers');
    }

    public function test_monitor_truck_save_weight_and_clenro_manual_log_calibrate_analytics(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Monitor Truck "Save Weight" modal endpoint
        $weightRes = $this->postJson("/api/trucks/{$this->truck->id}/weights", [
            'location_zone' => 'Cogon Market Zone',
            'amount_collected' => 5.75,
            'unit' => 'tons',
            'waste_type' => 'Commercial Market',
            'notes' => 'Night Sweep Weighbridge Ticket #88',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_finalized', true)
            ->assertJsonPath('pileup_report.location_zone', 'Cogon Market Zone')
            ->assertJsonPath('pileup_report.severity', 'critical');

        $this->assertDatabaseHas('clenro_pileup_reports', [
            'location_zone' => 'Cogon Market Zone',
            'barangay_number' => null,
            'estimated_tonnage' => 5.75,
            'waste_volume_m3' => 14.38,
            'truck_plate' => 'KAL-102',
            'status' => 'resolved',
        ]);

        // Direct CLENRO Historical Data manual log endpoint
        $this->postJson('/api/clenro/pileup-reports', [
            'location_zone' => 'Barangay 15',
            'incident_date' => now()->toDateString(),
            'estimated_tonnage' => 2.25,
            'contractor_assigned' => 'IPM CDO Urban Waste Haulers',
        ])->assertCreated();

        // Analytics endpoints aggregate calibrated totals
        $this->getJson('/api/clenro/pileup-reports-analytics')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.total_incidents', 2)
            ->assertJsonPath('summary.total_tonnage', 8);

        $this->getJson('/api/analytics/overview')
            ->assertOk()
            ->assertJsonPath('collection_summary.total_tons_collected', 5.75)
            ->assertJsonPath('collection_summary.pileup_total_tonnage', 8);
    }

    public function test_truck_crud_persists_driver_contractor_capacity_and_zone_and_syncs_contractors(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Assigning the same driver already on TRK-02 to a second truck must be rejected (1 Truck = 1 Driver)
        $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-09',
            'plate_number' => 'KAL-109',
            'driver_id' => $this->driverUser->id,
            'contractor_id' => $this->contractor->id,
            'truck_type' => 'Compactor Truck (10–12 cu.m / Heavy Duty - 16T)',
            'capacity' => '12 m³ (Approx. 6.5 MT)',
            'operating_zone' => 'Cogon Market Commercial Zone',
            'status' => 'available',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['driver_id']);

        $driverRole = Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);
        $secondDriver = User::factory()->create([
            'name' => 'Pedro Santos',
            'email' => 'pedro.driver@katokkalinis.com',
            'employee_code' => 'CLENRO-DRV-902',
        ]);
        $secondDriver->roles()->sync([$driverRole->id]);
        Driver::create([
            'user_id' => $secondDriver->id,
            'license_number' => 'DL-902',
            'status' => 'available',
        ]);

        $createRes = $this->postJson('/api/trucks', [
            'truck_number' => 'TRK-09',
            'plate_number' => 'KAL-109',
            'driver_id' => $secondDriver->id,
            'contractor_id' => $this->contractor->id,
            'truck_type' => 'Compactor Truck (10–12 cu.m / Heavy Duty - 16T)',
            'capacity' => '12 m³ (Approx. 6.5 MT)',
            'operating_zone' => 'Cogon Market Commercial Zone',
            'status' => 'available',
        ])->assertCreated()
            ->assertJsonPath('truck.capacity', '12 m³ (Approx. 6.5 MT)')
            ->assertJsonPath('truck.capacity_tons', 6.5)
            ->assertJsonPath('truck.operating_zone', 'Cogon Market Commercial Zone');

        $newTruckId = $createRes->json('truck.id');

        $this->putJson("/api/trucks/{$newTruckId}", [
            'capacity' => '14 m³',
            'operating_zone' => 'Carmen Market Zone',
        ])->assertOk()
            ->assertJsonPath('truck.operating_zone', 'Carmen Market Zone');

        $this->putJson("/api/trucks/{$newTruckId}/status", [
            'status' => 'on_route',
        ])->assertOk();

        $this->assertDatabaseHas('drivers', [
            'user_id' => $secondDriver->id,
            'status' => 'on_route',
        ]);

        // Contractors endpoint shows live assigned trucks count from Monitor Truck
        $this->getJson('/api/contractors')
            ->assertOk()
            ->assertJsonPath('data.0.trucks_count', 2);

        $this->getJson('/api/overview/summary')
            ->assertOk()
            ->assertJsonPath('stats.fleet_summary.total_trucks', 2)
            ->assertJsonPath('stats.fleet_summary.on_route', 1);
    }
}
