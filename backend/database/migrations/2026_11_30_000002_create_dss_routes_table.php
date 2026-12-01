<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dss_routes')) {
            Schema::create('dss_routes', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('route_number')->unique();
                $table->string('route_code', 40)->unique();
                $table->string('name', 120);
                $table->string('sector', 120)->nullable();
                $table->foreignId('assigned_truck_id')->nullable()->constrained('trucks')->nullOnDelete();
                $table->string('default_truck_code', 40)->nullable();
                $table->unsignedInteger('estimated_duration_minutes')->default(180);
                $table->string('schedule_days', 120)->default('Mon, Wed, Fri');
                $table->time('schedule_time')->default('06:00:00');
                $table->boolean('is_active')->default(true)->index();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('barangays')) {
            Schema::table('barangays', function (Blueprint $table) {
                if (!Schema::hasColumn('barangays', 'dss_route_id')) {
                    $table->foreignId('dss_route_id')->nullable()->after('route_number')->constrained('dss_routes')->nullOnDelete();
                }
                if (!Schema::hasColumn('barangays', 'stop_order')) {
                    $table->unsignedInteger('stop_order')->default(1)->after('dss_route_id');
                }
                if (!Schema::hasColumn('barangays', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('stop_order');
                }
            });
        }

        if (Schema::hasTable('collection_checkpoints') && !Schema::hasColumn('collection_checkpoints', 'dss_route_id')) {
            Schema::table('collection_checkpoints', function (Blueprint $table) {
                $table->foreignId('dss_route_id')->nullable()->after('barangay_id')->constrained('dss_routes')->nullOnDelete();
            });
        }

        // Seed the 4 standard CDO collection routes if empty
        if (Schema::hasTable('dss_routes') && DB::table('dss_routes')->count() === 0) {
            $now = now();
            DB::table('dss_routes')->insert([
                [
                    'route_number' => 1,
                    'route_code' => 'KAL-101',
                    'name' => 'Route 1',
                    'sector' => 'Poblacion North (Barangays 1-10)',
                    'default_truck_code' => 'KAL-101',
                    'estimated_duration_minutes' => 180,
                    'schedule_days' => 'Mon, Wed, Fri',
                    'schedule_time' => '06:00:00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'route_number' => 2,
                    'route_code' => 'KAL-102',
                    'name' => 'Route 2',
                    'sector' => 'Central Poblacion (Barangays 11-20)',
                    'default_truck_code' => 'KAL-102',
                    'estimated_duration_minutes' => 180,
                    'schedule_days' => 'Mon, Wed, Fri',
                    'schedule_time' => '06:00:00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'route_number' => 3,
                    'route_code' => 'KAL-103',
                    'name' => 'Route 3',
                    'sector' => 'East Poblacion (Barangays 21-30)',
                    'default_truck_code' => 'KAL-103',
                    'estimated_duration_minutes' => 180,
                    'schedule_days' => 'Tue, Thu, Sat',
                    'schedule_time' => '06:00:00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'route_number' => 4,
                    'route_code' => 'KAL-104',
                    'name' => 'Route 4',
                    'sector' => 'South Poblacion (Barangays 31-40)',
                    'default_truck_code' => 'KAL-104',
                    'estimated_duration_minutes' => 180,
                    'schedule_days' => 'Tue, Thu, Sat',
                    'schedule_time' => '06:00:00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('collection_checkpoints') && Schema::hasColumn('collection_checkpoints', 'dss_route_id')) {
            Schema::table('collection_checkpoints', function (Blueprint $table) {
                $table->dropConstrainedForeignId('dss_route_id');
            });
        }
        if (Schema::hasTable('barangays')) {
            Schema::table('barangays', function (Blueprint $table) {
                if (Schema::hasColumn('barangays', 'dss_route_id')) {
                    $table->dropConstrainedForeignId('dss_route_id');
                }
                if (Schema::hasColumn('barangays', 'stop_order')) {
                    $table->dropColumn('stop_order');
                }
            });
        }
        Schema::dropIfExists('dss_routes');
    }
};
