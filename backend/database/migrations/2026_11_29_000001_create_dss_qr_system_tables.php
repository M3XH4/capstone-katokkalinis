<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
        |--------------------------------------------------------------------------
        | 1. ENHANCE TRUCKS TABLE FOR FLEET & QR MANAGEMENT
        |--------------------------------------------------------------------------
        */
        Schema::table('trucks', function (Blueprint $table) {
            if (!Schema::hasColumn('trucks', 'size')) {
                $table->enum('size', ['small', 'medium', 'large'])->default('medium')->after('truck_type');
            }
            if (!Schema::hasColumn('trucks', 'capacity_tons')) {
                $table->decimal('capacity_tons', 8, 2)->default(5.00)->after('size');
            }
            if (!Schema::hasColumn('trucks', 'qr_code')) {
                $table->string('qr_code', 100)->nullable()->unique()->after('plate_number');
            }
            if (!Schema::hasColumn('trucks', 'maintenance_status')) {
                $table->enum('maintenance_status', ['in_maintenance', 'maintenance_needed', 'no_maintenance_needed'])
                    ->default('no_maintenance_needed')
                    ->after('status');
            }
            if (!Schema::hasColumn('trucks', 'is_clenro_owned')) {
                $table->boolean('is_clenro_owned')->default(true)->after('maintenance_status');
            }
            if (!Schema::hasColumn('trucks', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('is_clenro_owned');
            }
            if (!Schema::hasColumn('trucks', 'breakdown_count')) {
                $table->unsignedInteger('breakdown_count')->default(0)->after('is_active');
            }
            if (!Schema::hasColumn('trucks', 'notes')) {
                $table->text('notes')->nullable()->after('breakdown_count');
            }
        });

        /*
        |--------------------------------------------------------------------------
        | 2. VEHICLE MAINTENANCE RECORDS
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('vehicle_maintenance_records')) {
            Schema::create('vehicle_maintenance_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('truck_id')->constrained('trucks')->cascadeOnDelete();
                $table->enum('maintenance_status', ['in_maintenance', 'maintenance_needed', 'no_maintenance_needed']);
                $table->string('issue_type', 120)->nullable();
                $table->text('description')->nullable();
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['truck_id', 'created_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 3. COLLECTION CHECKPOINTS (FIXED QR LOCATIONS IN BARANGAYS/PUROKS)
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('collection_checkpoints')) {
            Schema::create('collection_checkpoints', function (Blueprint $table) {
                $table->id();
                $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
                $table->string('name', 150);
                $table->string('purok', 100)->nullable();
                $table->string('address', 255)->nullable();
                $table->unsignedInteger('sequence_order')->default(1);
                $table->time('expected_arrival_time')->nullable();
                $table->string('qr_code', 100)->unique();
                $table->boolean('is_accessible')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['barangay_id', 'sequence_order']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 4. COLLECTION TRIPS (FULL QR LIFECYCLE)
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('collection_trips')) {
            Schema::create('collection_trips', function (Blueprint $table) {
                $table->id();
                $table->string('trip_code', 50)->unique();
                $table->foreignId('schedule_id')->nullable()->constrained('collection_schedules')->nullOnDelete();
                $table->foreignId('route_id')->nullable()->constrained('collection_routes')->nullOnDelete();
                $table->foreignId('truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('crew_names')->nullable();
                $table->foreignId('barangay_id')->constrained('barangays')->restrictOnDelete();
                $table->date('collection_date');
                $table->time('expected_start_time')->nullable();
                $table->time('expected_end_time')->nullable();
                $table->string('disposal_destination', 150)->default('Sanitary Landfill');
                $table->enum('status', [
                    'to_dispatch',
                    'in_transit',
                    'out_for_collection',
                    'in_progress',
                    'completed',
                    'cancelled',
                    'exception'
                ])->default('to_dispatch');
                $table->string('trip_qr_code', 100)->unique();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedTinyInteger('latest_capacity_pct')->nullable(); // 50, 70, 100 ONLY
                $table->boolean('is_full')->default(false);
                $table->boolean('is_delayed')->default(false);
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['barangay_id', 'collection_date']);
                $table->index(['driver_id', 'status']);
                $table->index(['status', 'collection_date']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 5. CHECKPOINT QR SCANS
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('checkpoint_qr_scans')) {
            Schema::create('checkpoint_qr_scans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('checkpoint_id')->constrained('collection_checkpoints')->cascadeOnDelete();
                $table->foreignId('truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('scanned_at');
                $table->time('expected_time')->nullable();
                $table->integer('delay_minutes')->default(0);
                $table->enum('status', ['on_time', 'delayed'])->default('on_time');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['trip_id', 'checkpoint_id'], 'uniq_trip_checkpoint_scan');
                $table->index(['trip_id', 'scanned_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 6. TRIP CAPACITY LOGS (50%, 70%, 100% ONLY)
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('trip_capacity_logs')) {
            Schema::create('trip_capacity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedTinyInteger('capacity_percentage'); // 50, 70, 100 ONLY
                $table->unsignedInteger('remaining_checkpoints_count')->default(0);
                $table->text('notes')->nullable();
                $table->timestamp('recorded_at');
                $table->timestamps();

                $table->index(['trip_id', 'recorded_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 7. TRIP INCIDENTS & EXCEPTIONS
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('trip_incidents')) {
            Schema::create('trip_incidents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('last_checkpoint_id')->nullable()->constrained('collection_checkpoints')->nullOnDelete();
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->enum('category', [
                    'truck_breakdown',
                    'road_construction',
                    'flooded_street',
                    'driver_emergency',
                    'blocked_road',
                    'other'
                ]);
                $table->text('description');
                $table->text('photo_path')->nullable();
                $table->enum('status', ['open', 'reviewed', 'resolved'])->default('open');
                $table->text('clenro_action_notes')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reported_at');
                $table->timestamps();

                $table->index(['trip_id', 'status']);
                $table->index(['truck_id', 'reported_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 8. TRIP REASSIGNMENTS (REQUIRES CLENRO SUPER ADMIN APPROVAL)
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('trip_reassignments')) {
            Schema::create('trip_reassignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('original_trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('original_truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('backup_truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('backup_driver_id')->nullable()->constrained('users')->nullOnDelete();
                $table->enum('trigger_type', ['capacity_70', 'capacity_100', 'breakdown', 'road_closure', 'manual']);
                $table->text('reason');
                $table->json('remaining_checkpoint_ids')->nullable();
                $table->string('perimeter_dropoff_point', 255)->nullable();
                $table->time('new_expected_time')->nullable();
                $table->enum('status', ['pending_approval', 'approved', 'rejected'])->default('pending_approval');
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['original_trip_id', 'status']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 9. DISPOSAL & WEIGHBRIDGE RECORDS (MRF / SANITARY LANDFILL)
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('disposal_records')) {
            Schema::create('disposal_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('truck_id')->constrained('trucks')->restrictOnDelete();
                $table->foreignId('mrf_staff_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('destination_name', 150);
                $table->string('trip_qr_scanned', 100);
                $table->decimal('gross_weight_kg', 10, 2)->nullable();
                $table->decimal('tare_weight_kg', 10, 2)->nullable();
                $table->decimal('net_weight_kg', 10, 2)->nullable();
                $table->enum('status', ['verified', 'exception'])->default('verified');
                $table->text('exception_reason')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamp('weighed_at');
                $table->timestamps();

                $table->index(['trip_id', 'status']);
                $table->index(['weighed_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 10. PROACTIVE ROAD CLOSURES
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('road_closures')) {
            Schema::create('road_closures', function (Blueprint $table) {
                $table->id();
                $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
                $table->foreignId('checkpoint_id')->nullable()->constrained('collection_checkpoints')->nullOnDelete();
                $table->string('title', 200);
                $table->enum('closure_type', [
                    'road_construction',
                    'temporary_closure',
                    'flood_prone',
                    'inaccessible_point',
                    'other'
                ]);
                $table->text('description')->nullable();
                $table->text('alternative_route_notes')->nullable();
                $table->string('perimeter_dropoff_point', 255)->nullable();
                $table->date('start_date');
                $table->date('end_date')->nullable();
                $table->enum('status', ['active', 'resolved'])->default('active');
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['barangay_id', 'status']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 11. DSS RECOMMENDATIONS
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('dss_recommendations')) {
            Schema::create('dss_recommendations', function (Blueprint $table) {
                $table->id();
                $table->string('type', 60);
                $table->string('title', 255);
                $table->string('affected_entity_type', 60)->nullable();
                $table->unsignedBigInteger('affected_entity_id')->nullable();
                $table->foreignId('truck_id')->nullable()->constrained('trucks')->nullOnDelete();
                $table->foreignId('barangay_id')->nullable()->constrained('barangays')->nullOnDelete();
                $table->foreignId('trip_id')->nullable()->constrained('collection_trips')->nullOnDelete();
                $table->json('supporting_data')->nullable();
                $table->text('explanation');
                $table->text('suggested_action');
                $table->enum('priority', ['low', 'medium', 'high', 'critical'])->default('medium');
                $table->enum('status', ['pending', 'approved', 'rejected', 'dismissed'])->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'priority']);
                $table->index(['type', 'created_at']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 12. THREE-WAY TRIP VERIFICATION & BILLING AUDIT RECORDS
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('trip_verification_records')) {
            Schema::create('trip_verification_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->unique()->constrained('collection_trips')->cascadeOnDelete();
                $table->boolean('dispatch_verified')->default(false);
                $table->boolean('checkpoints_verified')->default(false);
                $table->boolean('disposal_verified')->default(false);
                $table->enum('verification_status', ['verified', 'needs_review', 'incomplete'])->default('incomplete');
                $table->json('discrepancies')->nullable();
                $table->text('clenro_remarks')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['verification_status']);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | 13. HOTSPOT SCORING CONFIGURATION
        |--------------------------------------------------------------------------
        */
        if (!Schema::hasTable('hotspot_configs')) {
            Schema::create('hotspot_configs', function (Blueprint $table) {
                $table->id();
                $table->decimal('weight_complaints', 5, 2)->default(3.00);
                $table->decimal('weight_missed_collections', 5, 2)->default(4.00);
                $table->decimal('weight_delayed_collections', 5, 2)->default(2.00);
                $table->decimal('weight_pileup_reports', 5, 2)->default(2.50);
                $table->decimal('weight_incidents', 5, 2)->default(1.50);
                $table->decimal('threshold_moderate', 6, 2)->default(10.00);
                $table->decimal('threshold_high', 6, 2)->default(25.00);
                $table->decimal('threshold_critical', 6, 2)->default(50.00);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hotspot_configs');
        Schema::dropIfExists('trip_verification_records');
        Schema::dropIfExists('dss_recommendations');
        Schema::dropIfExists('road_closures');
        Schema::dropIfExists('disposal_records');
        Schema::dropIfExists('trip_reassignments');
        Schema::dropIfExists('trip_incidents');
        Schema::dropIfExists('trip_capacity_logs');
        Schema::dropIfExists('checkpoint_qr_scans');
        Schema::dropIfExists('collection_trips');
        Schema::dropIfExists('collection_checkpoints');
        Schema::dropIfExists('vehicle_maintenance_records');

        Schema::table('trucks', function (Blueprint $table) {
            $cols = ['size', 'capacity_tons', 'qr_code', 'maintenance_status', 'is_clenro_owned', 'is_active', 'breakdown_count', 'notes'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('trucks', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
