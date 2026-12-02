<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('barangays')) {
            Schema::table('barangays', function (Blueprint $table) {
                if (!Schema::hasColumn('barangays', 'zone_name')) {
                    $table->string('zone_name', 120)->nullable()->after('city');
                }
                if (!Schema::hasColumn('barangays', 'puroks')) {
                    $table->json('puroks')->nullable()->after('zone_name');
                }
                if (!Schema::hasColumn('barangays', 'historical_daily_tons')) {
                    $table->decimal('historical_daily_tons', 8, 2)->nullable()->after('puroks');
                }
            });
        }

        if (Schema::hasTable('trucks')) {
            Schema::table('trucks', function (Blueprint $table) {
                if (!Schema::hasColumn('trucks', 'qr_code')) {
                    $table->string('qr_code', 120)->nullable()->unique()->after('plate_number');
                }
                if (!Schema::hasColumn('trucks', 'current_load_tons')) {
                    $table->decimal('current_load_tons', 6, 2)->default(0)->after('capacity_tons');
                }
                if (!Schema::hasColumn('trucks', 'breakdown_count_90d')) {
                    $table->unsignedInteger('breakdown_count_90d')->default(0)->after('current_load_tons');
                }
                if (!Schema::hasColumn('trucks', 'last_maintenance_date')) {
                    $table->date('last_maintenance_date')->nullable()->after('breakdown_count_90d');
                }
            });

            // Backfill unique truck QR tokens for depot departure verification
            $trucks = DB::table('trucks')->select('id', 'truck_number', 'plate_number', 'qr_code')->get();
            foreach ($trucks as $t) {
                if (empty($t->qr_code)) {
                    $cleanPlate = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $t->plate_number));
                    $cleanNum = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $t->truck_number));
                    $qr = "KK-TRK-{$t->id}-{$cleanNum}-{$cleanPlate}";
                    DB::table('trucks')->where('id', $t->id)->update(['qr_code' => $qr]);
                }
            }
        }

        if (Schema::hasTable('collection_routes')) {
            Schema::table('collection_routes', function (Blueprint $table) {
                if (!Schema::hasColumn('collection_routes', 'destination_type')) {
                    $table->string('destination_type', 40)->default('sanitary_landfill')->after('end_location');
                }
                if (!Schema::hasColumn('collection_routes', 'expected_tonnage')) {
                    $table->decimal('expected_tonnage', 8, 2)->nullable()->after('destination_type');
                }
                if (!Schema::hasColumn('collection_routes', 'crew_size')) {
                    $table->unsignedTinyInteger('crew_size')->default(3)->after('expected_tonnage');
                }
                if (!Schema::hasColumn('collection_routes', 'cycle_number')) {
                    $table->unsignedTinyInteger('cycle_number')->default(1)->after('crew_size');
                }
                if (!Schema::hasColumn('collection_routes', 'parent_route_id')) {
                    $table->unsignedBigInteger('parent_route_id')->nullable()->after('cycle_number');
                }
                if (!Schema::hasColumn('collection_routes', 'capacity_overloaded')) {
                    $table->boolean('capacity_overloaded')->default(false)->after('parent_route_id');
                }
                if (!Schema::hasColumn('collection_routes', 'depot_qr_verified_at')) {
                    $table->timestamp('depot_qr_verified_at')->nullable()->after('capacity_overloaded');
                }
                if (!Schema::hasColumn('collection_routes', 'disposal_qr_verified_at')) {
                    $table->timestamp('disposal_qr_verified_at')->nullable()->after('depot_qr_verified_at');
                }
                if (!Schema::hasColumn('collection_routes', 'disposal_net_weight_tons')) {
                    $table->decimal('disposal_net_weight_tons', 8, 2)->nullable()->after('disposal_qr_verified_at');
                }
                if (!Schema::hasColumn('collection_routes', 'wacs_breakdown')) {
                    $table->json('wacs_breakdown')->nullable()->after('disposal_net_weight_tons');
                }
                if (!Schema::hasColumn('collection_routes', 'emergency_type')) {
                    $table->string('emergency_type', 60)->nullable()->after('wacs_breakdown');
                }
                if (!Schema::hasColumn('collection_routes', 'emergency_reported_at')) {
                    $table->timestamp('emergency_reported_at')->nullable()->after('emergency_type');
                }
                if (!Schema::hasColumn('collection_routes', 'emergency_notes')) {
                    $table->text('emergency_notes')->nullable()->after('emergency_reported_at');
                }
            });
        }

        if (Schema::hasTable('collection_route_stops')) {
            Schema::table('collection_route_stops', function (Blueprint $table) {
                if (!Schema::hasColumn('collection_route_stops', 'purok')) {
                    $table->string('purok', 120)->nullable()->after('location_name');
                }
                if (!Schema::hasColumn('collection_route_stops', 'zone_name')) {
                    $table->string('zone_name', 120)->nullable()->after('purok');
                }
                if (!Schema::hasColumn('collection_route_stops', 'qr_verified_at')) {
                    $table->timestamp('qr_verified_at')->nullable()->after('estimated_time');
                }
                if (!Schema::hasColumn('collection_route_stops', 'collected_tons')) {
                    $table->decimal('collected_tons', 6, 2)->nullable()->after('qr_verified_at');
                }
                if (!Schema::hasColumn('collection_route_stops', 'wacs_category')) {
                    $table->string('wacs_category', 40)->nullable()->after('collected_tons');
                }
            });
        }

        if (Schema::hasTable('collection_logs')) {
            Schema::table('collection_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('collection_logs', 'purok')) {
                    $table->string('purok', 120)->nullable()->after('barangay_name');
                }
                if (!Schema::hasColumn('collection_logs', 'destination_type')) {
                    $table->string('destination_type', 40)->default('sanitary_landfill')->after('waste_type');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('barangays')) {
            Schema::table('barangays', function (Blueprint $table) {
                foreach (['zone_name', 'puroks', 'historical_daily_tons'] as $col) {
                    if (Schema::hasColumn('barangays', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('trucks')) {
            Schema::table('trucks', function (Blueprint $table) {
                foreach (['qr_code', 'current_load_tons', 'breakdown_count_90d', 'last_maintenance_date'] as $col) {
                    if (Schema::hasColumn('trucks', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('collection_routes')) {
            Schema::table('collection_routes', function (Blueprint $table) {
                foreach ([
                    'destination_type', 'expected_tonnage', 'crew_size', 'cycle_number',
                    'parent_route_id', 'capacity_overloaded', 'depot_qr_verified_at',
                    'disposal_qr_verified_at', 'disposal_net_weight_tons', 'wacs_breakdown',
                    'emergency_type', 'emergency_reported_at', 'emergency_notes'
                ] as $col) {
                    if (Schema::hasColumn('collection_routes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('collection_route_stops')) {
            Schema::table('collection_route_stops', function (Blueprint $table) {
                foreach (['purok', 'zone_name', 'qr_verified_at', 'collected_tons', 'wacs_category'] as $col) {
                    if (Schema::hasColumn('collection_route_stops', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('collection_logs')) {
            Schema::table('collection_logs', function (Blueprint $table) {
                foreach (['purok', 'destination_type'] as $col) {
                    if (Schema::hasColumn('collection_logs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
