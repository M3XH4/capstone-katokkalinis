<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 0 schema stabilization:
     * - Restores missing tables from deleted migrations (drivers, inspectors, tasks, feedback, notifications)
     * - Adds missing columns written by controllers (collection_logs.photo_url, reports.admin_notes,
     *   drivers.status, drivers.status_updated_at, vendors.points)
     * - Aligns violations table status enum and nullable inspection_id on MySQL
     */
    public function up(): void
    {
        // 1. Drivers table + status columns
        if (!Schema::hasTable('drivers')) {
            Schema::create('drivers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('license_number')->nullable();
                $table->decimal('performance_score', 5, 2)->default(100.00);
                $table->integer('merits')->default(0);
                $table->string('status', 40)->default('available');
                $table->timestamp('status_updated_at')->nullable();
                $table->timestamps();
            });
        } else {
            Schema::table('drivers', function (Blueprint $table) {
                if (!Schema::hasColumn('drivers', 'status')) {
                    $table->string('status', 40)->default('available')->after('merits');
                }
                if (!Schema::hasColumn('drivers', 'status_updated_at')) {
                    $table->timestamp('status_updated_at')->nullable()->after('status');
                }
            });
        }

        // 2. Inspectors table
        if (!Schema::hasTable('inspectors')) {
            Schema::create('inspectors', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('badge_number')->nullable();
                $table->timestamps();
            });
        }

        // 3. Tasks table
        if (!Schema::hasTable('tasks')) {
            Schema::create('tasks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
                $table->foreignId('collection_schedule_id')->constrained('collection_schedules')->cascadeOnDelete();
                $table->string('status', 40)->default('pending');
                $table->timestamp('start_time')->nullable();
                $table->timestamp('end_time')->nullable();
                $table->decimal('current_gps_lat', 10, 8)->nullable();
                $table->decimal('current_gps_lng', 11, 8)->nullable();
                $table->timestamps();
            });
        }

        // 4. Feedback table
        if (!Schema::hasTable('feedback')) {
            Schema::create('feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('resident_id')->constrained('users')->cascadeOnDelete();
                $table->text('content');
                $table->string('status', 40)->default('submitted');
                $table->timestamps();
            });
        }

        // 5. Notifications table
        if (!Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title');
                $table->text('message');
                $table->string('type', 50)->default('general');
                $table->boolean('is_read')->default(false);
                $table->timestamps();

                $table->index(['user_id', 'is_read']);
            });
        }

        // 6. Missing columns referenced by active controllers & models
        if (Schema::hasTable('collection_logs') && !Schema::hasColumn('collection_logs', 'photo_url')) {
            Schema::table('collection_logs', function (Blueprint $table) {
                $table->string('photo_url', 500)->nullable()->after('notes');
            });
        }

        if (Schema::hasTable('reports') && !Schema::hasColumn('reports', 'admin_notes')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->text('admin_notes')->nullable()->after('status');
            });
        }

        if (Schema::hasTable('vendors') && !Schema::hasColumn('vendors', 'points')) {
            Schema::table('vendors', function (Blueprint $table) {
                $table->integer('points')->default(0)->after('status');
            });
        }

        // 7. Reconcile legacy MySQL violations schema (ENUM & nullable inspection_id)
        if (DB::getDriverName() === 'mysql' && Schema::hasTable('violations')) {
            DB::statement("ALTER TABLE violations MODIFY COLUMN inspection_id BIGINT UNSIGNED NULL");
            DB::statement("ALTER TABLE violations MODIFY COLUMN status ENUM('open', 'pending', 'resolved', 'appealed') NOT NULL DEFAULT 'pending'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('reports') && Schema::hasColumn('reports', 'admin_notes')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropColumn('admin_notes');
            });
        }

        if (Schema::hasTable('collection_logs') && Schema::hasColumn('collection_logs', 'photo_url')) {
            Schema::table('collection_logs', function (Blueprint $table) {
                $table->dropColumn('photo_url');
            });
        }
    }
};
