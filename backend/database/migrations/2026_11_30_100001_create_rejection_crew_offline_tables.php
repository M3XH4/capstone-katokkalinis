<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Collection Rejection Audits (segregation non-compliance)
        if (! Schema::hasTable('collection_rejection_audits')) {
            Schema::create('collection_rejection_audits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('checkpoint_scan_id')->nullable()->constrained('checkpoint_qr_scans')->nullOnDelete();
                $table->foreignId('barangay_id')->constrained('barangays')->restrictOnDelete();
                $table->enum('rejection_reason', [
                    'mixed_waste',
                    'hazardous_waste',
                    'improper_segregation',
                    'other',
                ])->default('improper_segregation');
                $table->string('rejection_label', 80)->nullable(); // human-readable label
                $table->text('description')->nullable();
                $table->string('photo_path', 300)->nullable();
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['barangay_id', 'created_at']);
                $table->index(['trip_id', 'created_at']);
            });
        }

        // 2. Crew Assignments per trip
        if (! Schema::hasTable('crew_assignments')) {
            Schema::create('crew_assignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('trip_id')->constrained('collection_trips')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 50)->default('crew');
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->enum('status', ['assigned', 'active', 'completed', 'removed'])->default('assigned');
                $table->timestamps();
                $table->unique(['trip_id', 'user_id']);
                $table->index(['user_id', 'status']);
            });
        }

        // 3. Offline sync queue (for mobile offline-first support)
        if (! Schema::hasTable('offline_sync_queue')) {
            Schema::create('offline_sync_queue', function (Blueprint $table) {
                $table->id();
                $table->string('device_id', 100);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action_type', 80); // scan_checkpoint|capacity_report|incident_report|rejection_audit
                $table->json('payload');
                $table->string('idempotency_key', 120)->unique();
                $table->boolean('synced')->default(false);
                $table->timestamp('synced_at')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'synced']);
                $table->index(['device_id', 'synced']);
            });
        }

        // 4. Add final_destination_type to collection_trips if missing
        if (Schema::hasTable('collection_trips') && ! Schema::hasColumn('collection_trips', 'final_destination_type')) {
            Schema::table('collection_trips', function (Blueprint $table) {
                $table->enum('final_destination_type', ['sanitary_landfill', 'mrf', 'transfer_station', 'other'])
                      ->default('sanitary_landfill')
                      ->after('disposal_destination');
            });
        }

        // 5. Add crew_count to collection_trips if missing
        if (Schema::hasTable('collection_trips') && ! Schema::hasColumn('collection_trips', 'crew_count')) {
            Schema::table('collection_trips', function (Blueprint $table) {
                $table->unsignedTinyInteger('crew_count')->default(0)->after('crew_names');
            });
        }

        // 6. Add last_maintenance_date to trucks if missing
        if (Schema::hasTable('trucks') && ! Schema::hasColumn('trucks', 'last_maintenance_date')) {
            Schema::table('trucks', function (Blueprint $table) {
                $table->date('last_maintenance_date')->nullable()->after('breakdown_count');
                $table->date('next_maintenance_due')->nullable()->after('last_maintenance_date');
                $table->unsignedInteger('total_trips_completed')->default(0)->after('next_maintenance_due');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_sync_queue');
        Schema::dropIfExists('crew_assignments');
        Schema::dropIfExists('collection_rejection_audits');
    }
};
