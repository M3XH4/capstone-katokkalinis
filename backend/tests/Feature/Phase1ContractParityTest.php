<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Contractor;
use App\Models\Feedback;
use App\Models\Inspection;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Truck;
use App\Models\TruckLocation;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Violation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase1ContractParityTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $barangayAdmin;
    private User $inspector;
    private User $resident;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $superRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $adminRole = Role::firstOrCreate(['name' => 'admin'], ['description' => 'Barangay Admin']);
        $inspectorRole = Role::firstOrCreate(['name' => 'inspector'], ['description' => 'Inspector']);
        $residentRole = Role::firstOrCreate(['name' => 'resident'], ['description' => 'Resident']);

        $this->superAdmin = User::factory()->create([
            'email' => 'sa.phase1@katokkalinis.com',
            'password' => Hash::make('Password123!'),
        ]);
        $this->superAdmin->roles()->attach($superRole->id);

        $this->barangayAdmin = User::factory()->create([
            'email' => 'ba.phase1@katokkalinis.com',
            'password' => Hash::make('Password123!'),
        ]);
        $this->barangayAdmin->roles()->attach($adminRole->id);

        $this->inspector = User::factory()->create([
            'email' => 'insp.phase1@katokkalinis.com',
            'password' => Hash::make('Password123!'),
        ]);
        $this->inspector->roles()->attach($inspectorRole->id);

        $this->resident = User::factory()->create([
            'email' => 'res.phase1@katokkalinis.com',
            'password' => Hash::make('Password123!'),
        ]);
        $this->resident->roles()->attach($residentRole->id);

        $this->vendor = Vendor::create([
            'vendor_code' => 'VND-P1-001',
            'business_name' => 'Cogon Test Produce Stall',
            'owner_name' => 'Aling Maria',
            'market' => 'Cogon Public Market',
            'stall_number' => 'Stall #11',
            'status' => 'active',
        ]);
    }

    public function test_login_does_not_overwrite_or_create_attendance_records(): void
    {
        $existing = Attendance::create([
            'user_id' => $this->inspector->id,
            'date' => today()->toDateString(),
            'time_in' => '08:00:00',
            'time_out' => '17:00:00',
            'status' => 'present',
        ]);

        $res = $this->postJson('/api/login', [
            'email' => $this->inspector->email,
            'password' => 'Password123!',
        ]);

        $res->assertStatus(200)->assertJsonPath('success', true);

        $this->assertDatabaseCount('attendances', 1);
        $this->assertSame('17:00:00', $existing->fresh()->time_out);
    }

    public function test_contractor_persists_extended_phase1_fields_and_statuses(): void
    {
        $createRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/contractors', [
                'contractor_code' => 'CON-P1-001',
                'company_name' => 'Oro Metro Clean Haulers Inc.',
                'type' => 'Private Hauler',
                'assigned_sector' => 'Commercial Markets (Cogon & Carmen)',
                'fleet_size' => 14,
                'sla_rate' => '99.1%',
                'contact_person' => 'Engr. Pedro Santos',
                'contact_number' => '09171234567',
                'email' => 'pedro@orometro.ph',
                'status' => 'under_audit',
                'contract_expiry' => '2028-06-30',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', 'Private Hauler')
            ->assertJsonPath('data.assigned_sector', 'Commercial Markets (Cogon & Carmen)')
            ->assertJsonPath('data.fleet_size', 14)
            ->assertJsonPath('data.sla_rate', '99.1%')
            ->assertJsonPath('data.status', 'under_audit');

        $id = $createRes->json('data.id');

        $updateRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/contractors/{$id}", [
                'contractor_code' => 'CON-P1-001',
                'company_name' => 'Oro Metro Clean Haulers Inc.',
                'contact_person' => 'Engr. Pedro Santos',
                'status' => 'standby',
                'fleet_size' => 16,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.status', 'standby')
            ->assertJsonPath('data.fleet_size', 16);

        $delRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/contractors/{$id}");
        $delRes->assertStatus(200)->assertJsonPath('success', true);
    }

    public function test_inspection_persists_photo_upload_and_admin_direct_update(): void
    {
        Storage::fake('public');

        $pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        $createRes = $this->actingAs($this->inspector, 'sanctum')
            ->postJson('/api/inspections', [
                'vendor_id' => $this->vendor->id,
                'inspector_id' => $this->inspector->id,
                'hygiene_system' => 90,
                'condition_of_premises' => 80,
                'notes' => 'Clean stall surfaces',
                'status' => 'completed',
                'photo' => $pngBase64,
            ]);

        $createRes->assertStatus(201)->assertJsonPath('success', true);
        $photoUrl = $createRes->json('inspection.photo_url');
        $this->assertNotEmpty($photoUrl);

        $inspectionId = $createRes->json('inspection.id');

        $updateRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/inspections/{$inspectionId}", [
                'hygiene_system' => 95,
                'condition_of_premises' => 95,
                'status' => 'reviewed',
                'notes' => 'Verified on central review',
                'is_admin_direct' => true,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('inspection.total_score', 95)
            ->assertJsonPath('inspection.status', 'reviewed');
    }

    public function test_feedback_respond_and_violation_resolve_endpoints(): void
    {
        $feedback = Feedback::create([
            'resident_id' => $this->resident->id,
            'content' => 'Morning pickup crew left two corner bags uncollected.',
            'status' => 'new',
        ]);

        // Resident cannot respond
        $this->actingAs($this->resident, 'sanctum')
            ->putJson("/api/feedback/{$feedback->id}", [
                'admin_response' => 'Self-approved',
            ])
            ->assertStatus(403);

        $respRes = $this->actingAs($this->barangayAdmin, 'sanctum')
            ->putJson("/api/feedback/{$feedback->id}", [
                'status' => 'reviewed',
                'admin_response' => 'Relief crew dispatched to Zone 2.',
            ]);

        $respRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('feedback.status', 'reviewed')
            ->assertJsonPath('feedback.admin_response', 'Relief crew dispatched to Zone 2.');

        $violation = Violation::create([
            'vendor_id' => $this->vendor->id,
            'inspector_id' => $this->inspector->id,
            'violation_type' => 'Improper Segregation',
            'description' => 'Mixed biodegradable and plastic bins.',
            'penalty' => 'Written Warning',
            'status' => 'pending',
        ]);

        // Resident cannot resolve violations
        $this->actingAs($this->resident, 'sanctum')
            ->putJson("/api/violations/{$violation->id}/resolve", [
                'status' => 'resolved',
            ])
            ->assertStatus(403);

        $resolveRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson("/api/violations/{$violation->id}/status", [
                'status' => 'resolved',
                'resolution_notes' => 'Color-coded bins installed and verified.',
            ]);

        $resolveRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('violation.status', 'resolved')
            ->assertJsonPath('violation.resolution_notes', 'Color-coded bins installed and verified.');
    }

    public function test_notifications_mark_all_read_updates_unread_records(): void
    {
        Notification::create([
            'user_id' => $this->resident->id,
            'title' => 'Unread 1',
            'message' => 'Test message 1',
            'type' => 'advisory',
            'is_read' => false,
        ]);
        Notification::create([
            'user_id' => $this->resident->id,
            'title' => 'Unread 2',
            'message' => 'Test message 2',
            'type' => 'schedule',
            'is_read' => false,
        ]);

        $res = $this->actingAs($this->resident, 'sanctum')
            ->putJson('/api/notifications/mark-all-read');

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('updated_count', 2);

        $this->assertSame(0, Notification::where('user_id', $this->resident->id)->where('is_read', false)->count());
    }

    public function test_live_tracking_returns_non_negative_seconds_since_last_ping(): void
    {
        $truck = Truck::create([
            'truck_number' => 'TRK-P1-09',
            'plate_number' => 'KAL-909',
            'truck_type' => 'Compactor',
            'status' => 'on_route',
        ]);

        TruckLocation::create([
            'truck_id' => $truck->id,
            'plate_number' => $truck->plate_number,
            'latitude' => 8.4776,
            'longitude' => 124.6482,
            'speed_kmh' => 24,
            'heading' => 90,
            'recorded_at' => now()->subSeconds(12),
        ]);

        $res = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/trucks/live-tracking');

        $res->assertStatus(200)->assertJsonPath('success', true);
        $entry = collect($res->json('trucks'))->firstWhere('id', $truck->id);
        $this->assertNotNull($entry);
        $this->assertStringNotContainsString('-', (string) $entry['current_location']['time_ago']);
        $this->assertMatchesRegularExpression('/^\d+[smh] ago$/', (string) $entry['current_location']['time_ago']);
    }
}
