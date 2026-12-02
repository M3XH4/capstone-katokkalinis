<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CollectionLog;
use App\Models\Driver;
use App\Models\Role;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitorTruckWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $driverUser;
    private Truck $truck;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'super_admin'], ['description' => 'Super Admin']);
        $driverRole = Role::firstOrCreate(['name' => 'driver'], ['description' => 'Driver']);

        $this->superAdmin = User::factory()->create([
            'name' => 'CLENRO Super Admin',
            'email' => 'admin-monitor@katokkalinis.com',
        ]);
        $this->superAdmin->roles()->sync([$adminRole->id]);

        $this->driverUser = User::factory()->create([
            'name' => 'Marco Dalisay',
            'email' => 'marco@katokkalinis.com',
            'employee_code' => 'CLENRO-DRV-777',
            'assigned_zone' => 'Barangay 12 Corridor',
        ]);
        $this->driverUser->roles()->sync([$driverRole->id]);

        Driver::create([
            'user_id' => $this->driverUser->id,
            'license_number' => 'DL-777',
            'status' => 'available',
        ]);

        $this->truck = Truck::create([
            'truck_number' => 'TRK-07',
            'plate_number' => 'KAL-107',
            'driver_id' => $this->driverUser->id,
            'truck_type' => 'Compactor Truck',
            'capacity' => '12 m³',
            'operating_zone' => 'Poblacion Core',
            'status' => 'on_route',
        ]);

        foreach ([12, 15] as $num) {
            Barangay::create([
                'name' => "Barangay {$num}",
                'code' => "CDO-BRGY-{$num}",
                'city' => 'Cagayan de Oro City',
                'latitude' => 8.4800 + ($num * 0.001),
                'longitude' => 124.6450 + ($num * 0.001),
                'is_active' => true,
            ]);
        }
    }

    public function test_driver_inputs_current_location_directly_and_syncs_to_monitor_truck_and_live_tracking(): void
    {
        Sanctum::actingAs($this->driverUser);

        $this->postJson('/api/driver/current-location', [
            'current_location' => 'Barangay 12 - Velez St.',
            'truck_id' => $this->truck->id,
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('current_location', 'Barangay 12 - Velez St.')
            ->assertJsonPath('current_location_source', 'driver_input');

        $this->assertDatabaseHas('trucks', [
            'id' => $this->truck->id,
            'current_location' => 'Barangay 12 - Velez St.',
            'current_location_source' => 'driver_input',
        ]);

        $this->getJson('/api/trucks')
            ->assertOk()
            ->assertJsonPath('trucks.0.current_location', 'Barangay 12 - Velez St.')
            ->assertJsonPath('trucks.0.current_location_source', 'driver_input');

        $this->getJson('/api/trucks/live-tracking')
            ->assertOk()
            ->assertJsonPath('trucks.0.current_location_text', 'Barangay 12 - Velez St.')
            ->assertJsonPath('trucks.0.route_info.current_barangay', 'Barangay 12 - Velez St.');
    }

    public function test_real_time_disposal_logs_connect_to_current_location_and_full_collection_records_total(): void
    {
        Sanctum::actingAs($this->driverUser);

        // Log 1: 1.75 tons at Barangay 12
        $this->postJson('/api/driver/collection-logs', [
            'amount_collected' => 1.75,
            'unit' => 'tons',
            'barangay_name' => 'Barangay 12',
            'truck_id' => $this->truck->id,
            'waste_type' => 'Residual',
            'idempotency_key' => 'mt-log-1',
        ])->assertCreated();

        $this->assertDatabaseHas('trucks', [
            'id' => $this->truck->id,
            'current_location' => 'Barangay 12',
            'current_location_source' => 'disposal_log',
        ]);

        // Log 2: 2.50 tons at Barangay 15
        $this->postJson('/api/driver/collection-logs', [
            'amount_collected' => 2.50,
            'unit' => 'tons',
            'barangay_name' => 'Barangay 15',
            'truck_id' => $this->truck->id,
            'waste_type' => 'Residual',
            'idempotency_key' => 'mt-log-2',
        ])->assertCreated();

        // Log 3: 500 kg (= 0.50 tons) at Barangay 15
        $this->postJson('/api/driver/collection-logs', [
            'amount_collected' => 500,
            'unit' => 'kg',
            'barangay_name' => 'Barangay 15',
            'truck_id' => $this->truck->id,
            'waste_type' => 'Biodegradable',
            'idempotency_key' => 'mt-log-3',
        ])->assertCreated();

        // Current location should follow latest real-time disposal log
        $this->getJson('/api/trucks')
            ->assertOk()
            ->assertJsonPath('trucks.0.current_location', 'Barangay 15')
            ->assertJsonPath('trucks.0.pending_logs_count', 3)
            ->assertJsonPath('trucks.0.total_weight_collected', 4.75);

        // Complete full collection -> finalizes all 3 logs and records 4.75 tons total
        $this->postJson('/api/driver/complete-collection', [
            'truck_id' => $this->truck->id,
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('finalized_count', 3)
            ->assertJsonPath('recorded_run_tons', 4.75)
            ->assertJsonPath('total_weight_collected', 4.75);

        $this->assertEquals(
            0,
            CollectionLog::where('truck_id', $this->truck->id)->where('is_finalized', false)->count()
        );

        $this->truck->refresh();
        $this->assertSame('available', $this->truck->status);
        $this->assertEquals(4.75, (float) $this->truck->last_collection_total_tons);
        $this->assertNotNull($this->truck->last_collection_completed_at);

        $this->getJson('/api/trucks')
            ->assertOk()
            ->assertJsonPath('trucks.0.pending_logs_count', 0)
            ->assertJsonPath('trucks.0.finalized_weight_collected', 4.75)
            ->assertJsonPath('trucks.0.last_collection_total_tons', 4.75)
            ->assertJsonPath('fleet_total_weight_collected', 4.75);
    }

    public function test_admin_can_create_manual_collection_route_schedule(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Create Manual Schedule via collection-routes
        $manualRes = $this->postJson('/api/collection-routes', [
            'route_name' => 'Manual Market Sweep',
            'truck_id' => $this->truck->id,
            'start_location' => 'CLENRO Central Depot',
            'end_location' => 'Pagalungan Sanitary Landfill Facility',
            'collection_stops' => [
                ['stop_order' => 1, 'name' => 'Barangay 12', 'duration_minutes' => 30],
                ['stop_order' => 2, 'name' => 'Barangay 15', 'duration_minutes' => 30],
            ],
            'collection_date' => now()->toDateString(),
            'start_time' => '07:30',
            'estimated_duration_minutes' => 90,
            'status' => 'ongoing',
            'notes' => 'Custom manual schedule from Monitor Truck',
        ]);

        $manualRes->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('route.route_name', 'Manual Market Sweep');

        $this->assertDatabaseHas('collection_routes', [
            'route_name' => 'Manual Market Sweep',
            'truck_id' => $this->truck->id,
        ]);
    }

    public function test_driver_can_create_manual_schedule_edit_date_time_and_add_or_change_stops(): void
    {
        Sanctum::actingAs($this->driverUser);

        // 1. Driver creates a manual route schedule from mobile Assigned Routes
        $createRes = $this->postJson('/api/driver/collection-routes', [
            'route_name' => 'Poblacion North Run',
            'start_location' => 'CLENRO Central Depot',
            'end_location' => 'Pagalungan Sanitary Landfill Facility',
            'collection_stops' => ['Barangay 1', 'Barangay 2'],
            'collection_date' => now()->toDateString(),
            'start_time' => '07:30',
            'estimated_duration_minutes' => 120,
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('route.route_name', 'Poblacion North Run');

        $routeId = (int) $createRes->json('route.id');

        // 2. Driver edits date, time, and locations
        $nextDay = now()->addDay()->toDateString();
        $this->putJson("/api/driver/collection-routes/{$routeId}", [
            'route_name' => 'Poblacion Updated Run',
            'collection_date' => $nextDay,
            'start_time' => '08:00',
            'start_location' => 'Poblacion Dispatch Hub',
            'end_location' => 'Pagalungan Sanitary Landfill Facility',
            'collection_stops' => ['Barangay 1', 'Barangay 2'],
        ])->assertOk()
            ->assertJsonPath('route.route_name', 'Poblacion Updated Run')
            ->assertJsonPath('route.collection_date', $nextDay)
            ->assertJsonPath('route.start_location', 'Poblacion Dispatch Hub');

        // 3. Driver adds a new barangay stop
        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'add_stop',
            'stop_name' => 'Barangay 3',
        ])->assertOk()
            ->assertJsonCount(3, 'route.collection_stops')
            ->assertJsonPath('route.collection_stops.2.name', 'Barangay 3');

        // 4. Driver changes an already-inputted stop location to another location
        $this->postJson("/api/collection-routes/{$routeId}/progress", [
            'action' => 'update_stop',
            'stop_order' => 2,
            'old_stop_name' => 'Barangay 2',
            'new_stop_name' => 'Barangay 4',
        ])->assertOk()
            ->assertJsonPath('route.collection_stops.1.name', 'Barangay 4');
    }

    public function test_driver_can_edit_personal_details_and_license_number_in_profile(): void
    {
        Sanctum::actingAs($this->driverUser);

        $this->putJson('/api/profile', [
            'name' => 'Marco Villanueva',
            'email' => 'marco.jr@katokkalinis.com',
            'contact_number' => '09179876543',
            'address' => 'Barangay 1',
            'assigned_zone' => 'Sector North • Barangay 1–10',
            'shift_schedule' => 'Regular Shift (08:00 AM – 05:00 PM)',
            'license_number' => 'K01-26-889900',
            'module_role' => 'driver',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.name', 'Marco Villanueva')
            ->assertJsonPath('user.email', 'marco.jr@katokkalinis.com')
            ->assertJsonPath('user.phone', '09179876543')
            ->assertJsonPath('user.license_number', 'K01-26-889900')
            ->assertJsonPath('user.shift_schedule', 'Regular Shift (08:00 AM – 05:00 PM)');

        $this->getJson('/api/me?role=driver')
            ->assertOk()
            ->assertJsonPath('user.license_number', 'K01-26-889900')
            ->assertJsonPath('user.assigned_zone', 'Sector North • Barangay 1–10');
    }

    public function test_dashboard_analytics_overview_returns_all_cross_module_metrics(): void
    {
        Sanctum::actingAs($this->superAdmin);

        \App\Models\CollectionLog::create([
            'driver_id' => $this->driverUser->id,
            'truck_id' => $this->truck->id,
            'barangay_name' => 'Barangay 12',
            'amount_collected' => 3.25,
            'unit' => 'tons',
            'waste_type' => 'Residual',
            'idempotency_key' => 'analytics-log-1',
            'is_finalized' => true,
            'finalized_at' => now(),
            'server_timestamp' => now(),
        ]);

        \App\Models\CollectionRoute::create([
            'route_name' => 'Manual Analytics Run',
            'truck_id' => $this->truck->id,
            'assigned_personnel_id' => $this->driverUser->id,
            'barangay_id' => Barangay::first()->id,
            'start_location' => 'CLENRO Depot',
            'end_location' => 'Zayas Landfill',
            'collection_stops' => [
                ['stop_order' => 1, 'name' => 'Barangay 12', 'status' => 'completed'],
                ['stop_order' => 2, 'name' => 'Barangay 15', 'status' => 'pending'],
            ],
            'collection_date' => now()->toDateString(),
            'start_time' => '07:00:00',
            'status' => 'ongoing',
        ]);

        \App\Models\Report::create([
            'user_id' => $this->driverUser->id,
            'barangay_id' => Barangay::first()->id,
            'title' => '[Driver Route Issue] Blocked Road',
            'description' => 'Obstruction near Barangay 12.',
            'location' => 'Barangay 12',
            'status' => 'pending',
        ]);

        \App\Models\Attendance::create([
            'user_id' => $this->driverUser->id,
            'date' => now()->toDateString(),
            'status' => 'present',
        ]);

        $res = $this->getJson('/api/analytics/overview')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('waste_analytics.total_tons', 3.25)
            ->assertJsonPath('waste_analytics.finalized_logs', 1)
            ->assertJsonPath('route_schedule_analytics.total_routes', 1)
            ->assertJsonPath('route_schedule_analytics.completed_stops', 1)
            ->assertJsonPath('route_schedule_analytics.total_stops', 2)
            ->assertJsonPath('reports_analytics.total_reports', 1)
            ->assertJsonPath('reports_analytics.driver_field_issues', 1)
            ->assertJsonPath('attendance_analytics.present', 1)
            ->assertJsonStructure([
                'waste_analytics' => ['daily_trend', 'by_waste_type', 'top_locations'],
                'route_schedule_analytics' => ['completion_rate_pct', 'stops_completion_pct', 'upcoming_schedules_count'],
                'vendor_inspection_analytics' => ['total_vendors', 'avg_compliance_score', 'grade_distribution', 'open_violations'],
                'reports_analytics' => ['resolution_rate_pct', 'top_barangays'],
                'attendance_analytics' => ['attendance_rate_pct', 'roster'],
                'contractor_analytics' => ['total_contractors', 'total_contracts', 'in_house_trucks', 'contractor_trucks'],
            ]);

        $this->assertCount(7, $res->json('waste_analytics.daily_trend'));
    }

    public function test_cors_caches_preflight_and_fleet_endpoints_avoid_n_plus_one_queries(): void
    {
        // 1. CORS preflight response must advertise Access-Control-Max-Age: 86400 (24h)
        $preflight = $this->call('OPTIONS', '/api/trucks', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Authorization',
        ]);
        $preflight->assertStatus(204);
        $this->assertEquals('86400', $preflight->headers->get('Access-Control-Max-Age'));

        // Seed 6 trucks with distinct drivers and logs so any N+1 loop would explode SQL query counts
        for ($i = 2; $i <= 6; $i++) {
            $loopDriver = User::factory()->create([
                'name' => "Perf Driver {$i}",
                'email' => "perf.driver{$i}@katokkalinis.com",
            ]);
            $t = Truck::create([
                'truck_number' => "TRK-0{$i}",
                'plate_number' => "KAL-10{$i}",
                'driver_id' => $loopDriver->id,
                'status' => $i % 2 === 0 ? 'on_route' : 'available',
                'current_location' => "Barangay {$i}",
            ]);
            CollectionLog::create([
                'driver_id' => $loopDriver->id,
                'truck_id' => $t->id,
                'barangay_name' => "Barangay {$i}",
                'amount_collected' => 1.5,
                'unit' => 'tons',
                'waste_type' => 'Residual',
                'idempotency_key' => "perf-test-truck-{$i}",
                'is_finalized' => true,
            ]);
        }

        Sanctum::actingAs($this->superAdmin);

        // 2. GET /api/trucks?lite=1 skips driver/contractor dropdown queries & avoids per-truck N+1
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $liteRes = $this->getJson('/api/trucks?lite=1')->assertOk();
        $liteQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertArrayNotHasKey('driver_options', $liteRes->json());
        $this->assertArrayNotHasKey('contractor_options', $liteRes->json());
        $this->assertGreaterThanOrEqual(6, $liteRes->json('count'));
        $this->assertLessThanOrEqual(10, $liteQueries, "Expected O(1) queries on /api/trucks?lite=1, got {$liteQueries}");

        // 3. GET /api/trucks/live-tracking executes constant batched queries (not 5xN)
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->getJson('/api/trucks/live-tracking')->assertOk()->assertJsonPath('success', true);
        $liveQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertLessThanOrEqual(8, $liveQueries, "Expected O(1) batched queries on /api/trucks/live-tracking, got {$liveQueries}");

        // 4. GET /api/analytics/overview executes single-pass steady-state queries without per-driver attendance N+1
        // Prime DSS sync once (simulating CollectionLogController::store which syncs on write)
        \App\Services\CollectionDssSyncService::syncUnsyncedCollectionLogs();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->getJson('/api/analytics/overview')->assertOk()->assertJsonPath('success', true);
        $analyticsQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertLessThanOrEqual(22, $analyticsQueries, "Expected consolidated steady-state queries on /api/analytics/overview, got {$analyticsQueries}");

        // 5. GET /api/schedules batches routes, trucks, and barangays (no 4xN N+1)
        $brgy = Barangay::first();
        for ($d = 0; $d < 6; $d++) {
            \App\Models\CollectionSchedule::create([
                'barangay_id' => $brgy->id,
                'date' => now()->addDays($d)->toDateString(),
                'day' => now()->addDays($d)->format('l'),
                'pickup_time' => '07:00',
                'schedule_type' => 'regular',
                'active' => true,
                'status' => 'scheduled',
            ]);
        }

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $schedRes = $this->getJson('/api/schedules')->assertOk()->assertJsonPath('success', true);
        $schedQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertGreaterThanOrEqual(6, $schedRes->json('count'));
        $this->assertLessThanOrEqual(12, $schedQueries, "Expected O(1) batched queries on /api/schedules, got {$schedQueries}");

        // 6. GET /api/resident/vendors batches violations (no 2xN N+1)
        for ($v = 1; $v <= 6; $v++) {
            \App\Models\Vendor::create([
                'barangay_id' => $brgy->id,
                'vendor_code' => "VEN-PERF-{$v}",
                'qr_code' => "QR-PERF-{$v}",
                'business_name' => "Clean Stall {$v}",
                'owner_name' => "Owner {$v}",
                'market' => 'Cogon Public Market',
                'status' => 'active',
            ]);
        }

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $vendRes = $this->getJson('/api/resident/vendors')->assertOk()->assertJsonPath('success', true);
        $vendQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertGreaterThanOrEqual(6, $vendRes->json('count'));
        $this->assertLessThanOrEqual(8, $vendQueries, "Expected O(1) batched queries on /api/resident/vendors, got {$vendQueries}");
    }
}
