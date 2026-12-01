<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionCheckpoint;
use App\Models\CollectionTrip;
use App\Models\Role;
use App\Models\TripReassignment;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DssWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $barangayAdmin;
    private User $driver;
    private User $otherDriver;
    private User $mrfStaff;
    private User $resident;
    private Barangay $barangay1;
    private Barangay $barangay2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->barangay1 = Barangay::first() ?? Barangay::create([
            'name' => 'Barangay Test 1',
            'code' => 'BRGY-T1',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $this->barangay2 = Barangay::where('id', '!=', $this->barangay1->id)->first() ?? Barangay::create([
            'name' => 'Barangay Test 2',
            'code' => 'BRGY-T2',
            'city' => 'Cagayan de Oro City',
            'is_active' => true,
        ]);

        $this->superAdmin = $this->makeUser('super_admin', null);
        $this->barangayAdmin = $this->makeUser('barangay_admin', $this->barangay1->id);
        $this->driver = $this->makeUser('driver', null);
        $this->otherDriver = $this->makeUser('driver', null);
        $this->mrfStaff = $this->makeUser('mrf_staff', null);
        $this->resident = $this->makeUser('resident', $this->barangay1->id);
    }

    private function makeUser(string $roleName, ?int $barangayId): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user = User::create([
            'name' => 'Test ' . $roleName . ' ' . uniqid(),
            'email' => $roleName . '_' . uniqid() . '@test.local',
            'password' => Hash::make('Password@123'),
            'barangay_id' => $barangayId,
        ]);
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_role_permissions_and_barangay_isolation(): void
    {
        // Barangay Admin CANNOT create trucks, change maintenance, dispatch trips, or view CLENRO overview
        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->postJson('/api/trucks', [
                'truck_number' => 'TRK-UNAUTH-01',
                'plate_number' => 'UNAUTH-01',
            ])
            ->assertStatus(403);

        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->getJson('/api/dss/clenro-overview')
            ->assertStatus(403);

        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->getJson('/api/dss/verifications')
            ->assertStatus(403);

        // Barangay Admin CAN view their own barangay overview
        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->getJson('/api/dss/barangay-overview')
            ->assertStatus(200)
            ->assertJsonPath('barangay.id', $this->barangay1->id);

        // Resident CANNOT scan truck QR or submit disposal
        $this->actingAs($this->resident, 'sanctum')
            ->postJson('/api/dss/disposals', ['trip_qr_code' => 'FAKE'])
            ->assertStatus(403);
    }

    public function test_complete_qr_workflow_capacity_reassignment_and_disposal(): void
    {
        // 1. Super Admin creates active truck, backup truck, and maintenance truck
        $mainTruckRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/trucks', [
                'truck_number' => 'CLENRO-TEST-01',
                'plate_number' => 'TEST-101',
                'size' => 'large',
                'capacity_tons' => 10,
                'driver_id' => $this->driver->id,
            ])->assertStatus(201);
        $mainTruckId = $mainTruckRes->json('truck.id');
        $mainTruckQr = $mainTruckRes->json('truck.qr_code');
        $this->assertNotEmpty($mainTruckQr);

        $backupTruckRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/trucks', [
                'truck_number' => 'CLENRO-TEST-02',
                'plate_number' => 'TEST-102',
                'size' => 'medium',
                'capacity_tons' => 6,
                'driver_id' => $this->otherDriver->id,
            ])->assertStatus(201);
        $backupTruckId = $backupTruckRes->json('truck.id');

        $maintTruckRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/trucks', [
                'truck_number' => 'CLENRO-MAINT-03',
                'plate_number' => 'MAINT-103',
                'size' => 'large',
                'maintenance_status' => 'in_maintenance',
            ])->assertStatus(201);
        $maintTruckId = $maintTruckRes->json('truck.id');

        // Maintenance truck must be excluded from Smart Truck Recommendations & Dispatch
        $recRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/dss/recommend-truck?barangay_id=' . $this->barangay1->id)
            ->assertStatus(200);
        $this->assertNotEquals($maintTruckId, $recRes->json('recommendation.recommended_truck.id'));

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $maintTruckId,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay1->id,
                'collection_date' => now()->toDateString(),
            ])->assertStatus(422);

        // 2. Create checkpoints for Barangay 1 and Barangay 2
        $cp1 = CollectionCheckpoint::create([
            'barangay_id' => $this->barangay1->id,
            'name' => 'Test Checkpoint 1',
            'sequence_order' => 1,
            'expected_arrival_time' => '07:00:00',
            'qr_code' => 'CHK-TEST-B1-1-' . uniqid(),
        ]);
        $cpOther = CollectionCheckpoint::create([
            'barangay_id' => $this->barangay2->id,
            'name' => 'Other Barangay Checkpoint',
            'sequence_order' => 1,
            'qr_code' => 'CHK-TEST-B2-1-' . uniqid(),
        ]);

        // 3. Super Admin dispatches trip
        $tripRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $mainTruckId,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay1->id,
                'collection_date' => now()->toDateString(),
            ])->assertStatus(201);
        $tripId = $tripRes->json('trip.id');
        $tripQr = $tripRes->json('trip.trip_qr_code');

        // Other driver cannot access this trip
        $this->actingAs($this->otherDriver, 'sanctum')
            ->getJson("/api/dss/trips/{$tripId}")
            ->assertStatus(403);

        // 4. Stage 1: Invalid Truck QR rejected; Valid Truck QR starts trip
        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/scan-truck-qr", ['qr_code' => 'WRONG-QR'])
            ->assertStatus(422);

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/scan-truck-qr", ['qr_code' => $mainTruckQr])
            ->assertStatus(200)
            ->assertJsonPath('trip.status', 'in_transit');

        // 5. Stage 2: Invalid/other-barangay checkpoint rejected; valid succeeds; duplicate rejected
        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/scan-checkpoint-qr", ['qr_code' => $cpOther->qr_code])
            ->assertStatus(422);

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/scan-checkpoint-qr", ['qr_code' => $cp1->qr_code])
            ->assertStatus(200)
            ->assertJsonPath('trip.status', 'out_for_collection');

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/scan-checkpoint-qr", ['qr_code' => $cp1->qr_code])
            ->assertStatus(409);

        // 6. Stage 3: Capacity 25% strictly rejected; 50%, 70%, 100% accepted
        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/capacity", ['capacity_percentage' => 25])
            ->assertStatus(422);

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/capacity", ['capacity_percentage' => 50])
            ->assertStatus(200);

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/capacity", ['capacity_percentage' => 70])
            ->assertStatus(200);

        $this->actingAs($this->driver, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/capacity", ['capacity_percentage' => 100])
            ->assertStatus(200);

        $this->assertTrue(CollectionTrip::find($tripId)->is_full);
        $reassignment = TripReassignment::where('original_trip_id', $tripId)->first();
        $this->assertNotNull($reassignment);
        $this->assertEquals('pending_approval', $reassignment->status);

        // Barangay Admin CANNOT approve reassignment; Super Admin CAN
        $this->actingAs($this->barangayAdmin, 'sanctum')
            ->postJson("/api/dss/reassignments/{$reassignment->id}/approve")
            ->assertStatus(403);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/dss/reassignments/{$reassignment->id}/approve")
            ->assertStatus(200)
            ->assertJsonPath('reassignment.status', 'approved');

        // 7. Stage 4: MRF Staff verifies Trip QR & submits weighbridge record -> Trip COMPLETED
        $this->actingAs($this->mrfStaff, 'sanctum')
            ->postJson('/api/dss/disposals', [
                'trip_qr_code' => $tripQr,
                'gross_weight_kg' => 8500,
                'tare_weight_kg' => 3200,
                'status' => 'verified',
            ])
            ->assertStatus(201)
            ->assertJsonPath('disposal_record.net_weight_kg', '5300.00')
            ->assertJsonPath('trip.status', 'completed');
    }

    public function test_driver_unavailable_double_booking_and_same_vehicle_different_place(): void
    {
        $truck1 = Truck::create([
            'truck_number' => 'TRK-AVAIL-01',
            'plate_number' => 'AVAIL-01',
            'size' => 'medium',
            'capacity_tons' => 5,
            'status' => 'available',
            'maintenance_status' => 'no_maintenance_needed',
            'is_active' => true,
        ]);

        $truck2 = Truck::create([
            'truck_number' => 'TRK-AVAIL-02',
            'plate_number' => 'AVAIL-02',
            'size' => 'medium',
            'capacity_tons' => 5,
            'status' => 'available',
            'maintenance_status' => 'no_maintenance_needed',
            'is_active' => true,
        ]);

        // Scenario 2: Unavailable driver rejected
        $this->driver->update(['availability_status' => 'unavailable']);
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck1->id,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay1->id,
                'collection_date' => '2026-12-01',
            ])
            ->assertStatus(422);

        $this->driver->update(['availability_status' => 'available']);

        // First active trip succeeds
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck1->id,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay1->id,
                'collection_date' => '2026-12-01',
            ])
            ->assertStatus(201);

        // Scenario 3: Double-booking same driver on another truck rejected
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck2->id,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay2->id,
                'collection_date' => '2026-12-01',
            ])
            ->assertStatus(422);

        // Scenario 3b: Double-booking same truck without flag rejected
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck1->id,
                'driver_id' => $this->otherDriver->id,
                'barangay_id' => $this->barangay2->id,
                'collection_date' => '2026-12-01',
            ])
            ->assertStatus(422);

        // Scenario 4: Same vehicle, different place, different available driver allowed when flag enabled
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck1->id,
                'driver_id' => $this->otherDriver->id,
                'barangay_id' => $this->barangay2->id,
                'collection_date' => '2026-12-01',
                'allow_same_vehicle_different_place' => true,
            ])
            ->assertStatus(201);
    }

    public function test_reschedule_manual_override_finalized_log_routes_and_pileup(): void
    {
        $truck = Truck::create([
            'truck_number' => 'TRK-OPS-01',
            'plate_number' => 'OPS-01',
            'size' => 'medium',
            'capacity_tons' => 5,
            'status' => 'available',
            'maintenance_status' => 'no_maintenance_needed',
            'is_active' => true,
        ]);

        $tripRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/trips', [
                'truck_id' => $truck->id,
                'driver_id' => $this->driver->id,
                'barangay_id' => $this->barangay1->id,
                'collection_date' => '2026-12-02',
            ])
            ->assertStatus(201);
        $tripId = $tripRes->json('trip.id');

        // Scenario 7: Reschedule trip & reassign driver
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/reschedule", [
                'driver_id' => $this->otherDriver->id,
                'collection_date' => '2026-12-03',
                'expected_start_time' => '07:30',
                'reason' => 'Original driver emergency',
            ])
            ->assertStatus(200)
            ->assertJsonPath('trip.driver_id', $this->otherDriver->id);

        // Scenario 6: Manual Override with full audit
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/dss/trips/{$tripId}/manual-override", [
                'status' => 'in_transit',
                'selected_action' => 'manual_dispatch_fallback',
                'reason' => 'QR scanner hardware offline at depot',
            ])
            ->assertStatus(200)
            ->assertJsonPath('trip.is_manual_override', true)
            ->assertJsonPath('audit.previous_state.status', 'to_dispatch')
            ->assertJsonPath('audit.new_state.status', 'in_transit');

        // Scenario 10 + Route Management: Create Route (prevent duplicate) & Pile-up Report + CSV Export
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/routes', [
                'route_number' => 5,
                'route_code' => 'KAL-105',
                'name' => 'Route 5',
                'sector' => 'West Poblacion',
            ])
            ->assertStatus(201);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/dss/routes', [
                'route_number' => 6,
                'route_code' => 'KAL-105',
                'name' => 'Duplicate Route',
            ])
            ->assertStatus(422);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/clenro/pileup-reports', [
                'location_zone' => 'Poblacion North',
                'barangay_number' => 1,
                'waste_volume_m3' => 12.5,
                'estimated_tonnage' => 4.2,
                'severity' => 'high',
            ])
            ->assertStatus(201);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->get('/api/clenro/pileup-reports/export')
            ->assertStatus(200);
    }
}
