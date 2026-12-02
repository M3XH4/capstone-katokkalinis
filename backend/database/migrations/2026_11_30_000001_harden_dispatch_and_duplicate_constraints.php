<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        // 1. Trucks: add structured capacity_tons & crew_size + strict 1-driver-per-truck unique index
        if (Schema::hasTable('trucks')) {
            Schema::table('trucks', function (Blueprint $table) {
                if (!Schema::hasColumn('trucks', 'capacity_tons')) {
                    $table->decimal('capacity_tons', 6, 2)->nullable()->after('capacity');
                }
                if (!Schema::hasColumn('trucks', 'crew_size')) {
                    $table->unsignedTinyInteger('crew_size')->default(3)->after('capacity_tons');
                }
            });

            // Deduplicate any existing duplicate driver_id assignments (keep lowest truck id)
            $dupDriverIds = DB::table('trucks')
                ->select('driver_id')
                ->whereNotNull('driver_id')
                ->groupBy('driver_id')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('driver_id');

            foreach ($dupDriverIds as $dupDriverId) {
                $truckIds = DB::table('trucks')
                    ->where('driver_id', $dupDriverId)
                    ->orderBy('id')
                    ->pluck('id');
                $truckIds->shift();
                if ($truckIds->isNotEmpty()) {
                    DB::table('trucks')->whereIn('id', $truckIds)->update(['driver_id' => null]);
                }
            }

            // Backfill capacity_tons & capacity on existing trucks where null
            $trucks = DB::table('trucks')->select('id', 'truck_type', 'capacity', 'capacity_tons')->get();
            foreach ($trucks as $t) {
                if ($t->capacity_tons === null) {
                    $tons = $this->inferCapacityTons($t->capacity, $t->truck_type);
                    $updates = ['capacity_tons' => $tons];
                    if (empty($t->capacity)) {
                        $updates['capacity'] = "12 m³ (Approx. {$tons} MT)";
                    }
                    DB::table('trucks')->where('id', $t->id)->update($updates);
                }
            }

            if (!$this->indexExists('trucks', 'trucks_driver_id_unique')) {
                Schema::table('trucks', function (Blueprint $table) {
                    $table->unique('driver_id', 'trucks_driver_id_unique');
                });
            }
        }

        // 2. Drivers: normalize blank licenses to NULL, deduplicate, add UNIQUE on user_id & license_number
        if (Schema::hasTable('drivers')) {
            DB::table('drivers')->where('license_number', '')->update(['license_number' => null]);

            $dupUserIds = DB::table('drivers')
                ->select('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('user_id');

            foreach ($dupUserIds as $uid) {
                $ids = DB::table('drivers')->where('user_id', $uid)->orderBy('id')->pluck('id');
                $ids->shift();
                if ($ids->isNotEmpty()) {
                    DB::table('drivers')->whereIn('id', $ids)->delete();
                }
            }

            $dupLicenses = DB::table('drivers')
                ->select('license_number')
                ->whereNotNull('license_number')
                ->groupBy('license_number')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('license_number');

            foreach ($dupLicenses as $lic) {
                $ids = DB::table('drivers')->where('license_number', $lic)->orderBy('id')->pluck('id');
                $ids->shift();
                if ($ids->isNotEmpty()) {
                    DB::table('drivers')->whereIn('id', $ids)->update(['license_number' => null]);
                }
            }

            if (!$this->indexExists('drivers', 'drivers_user_id_unique')) {
                Schema::table('drivers', function (Blueprint $table) {
                    $table->unique('user_id', 'drivers_user_id_unique');
                });
            }
            if (!$this->indexExists('drivers', 'drivers_license_number_unique')) {
                Schema::table('drivers', function (Blueprint $table) {
                    $table->unique('license_number', 'drivers_license_number_unique');
                });
            }
        }

        // 3. Users: normalize blank employee_code to NULL & add UNIQUE index
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'employee_code')) {
            DB::table('users')->where('employee_code', '')->update(['employee_code' => null]);

            $dupCodes = DB::table('users')
                ->select('employee_code')
                ->whereNotNull('employee_code')
                ->groupBy('employee_code')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('employee_code');

            foreach ($dupCodes as $code) {
                $rows = DB::table('users')->where('employee_code', $code)->orderBy('id')->get(['id', 'employee_code']);
                $rows->shift();
                foreach ($rows as $row) {
                    DB::table('users')->where('id', $row->id)->update([
                        'employee_code' => $row->employee_code . '-' . $row->id,
                    ]);
                }
            }

            if (!$this->indexExists('users', 'users_employee_code_unique')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->unique('employee_code', 'users_employee_code_unique');
                });
            }
        }

        // 4. Barangays: ensure unique name index
        if (Schema::hasTable('barangays') && !$this->indexExists('barangays', 'barangays_name_unique')) {
            $dupNames = DB::table('barangays')
                ->selectRaw('LOWER(TRIM(name)) as norm_name')
                ->groupBy('norm_name')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('norm_name');

            if ($dupNames->isEmpty()) {
                Schema::table('barangays', function (Blueprint $table) {
                    $table->unique('name', 'barangays_name_unique');
                });
            }
        }

        // 5. CLENRO Pileup Reports: widen MySQL ENUM columns so all CDO historical categories seed cleanly
        if (Schema::hasTable('clenro_pileup_reports') && in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE clenro_pileup_reports MODIFY waste_category VARCHAR(80) NOT NULL DEFAULT 'household_unsegregated'");
            DB::statement("ALTER TABLE clenro_pileup_reports MODIFY root_cause VARCHAR(80) NOT NULL DEFAULT 'delayed_contractor_dispatch'");
            DB::statement("ALTER TABLE clenro_pileup_reports MODIFY status VARCHAR(40) NOT NULL DEFAULT 'resolved'");
            DB::statement("ALTER TABLE clenro_pileup_reports MODIFY severity VARCHAR(30) NOT NULL DEFAULT 'moderate'");
            DB::statement("ALTER TABLE clenro_pileup_reports MODIFY sla_status VARCHAR(40) NOT NULL DEFAULT 'within_sla'");
        }

        // 6. Collection Routes: add shift, substitute driver, reschedule history, and manual override fields
        if (Schema::hasTable('collection_routes')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE collection_routes MODIFY status VARCHAR(40) NOT NULL DEFAULT 'scheduled'");
            }

            Schema::table('collection_routes', function (Blueprint $table) {
                if (!Schema::hasColumn('collection_routes', 'shift')) {
                    $table->string('shift', 40)->nullable()->after('start_time');
                }
                if (!Schema::hasColumn('collection_routes', 'original_driver_id')) {
                    $table->unsignedBigInteger('original_driver_id')->nullable()->after('assigned_personnel_id');
                }
                if (!Schema::hasColumn('collection_routes', 'substitute_reason')) {
                    $table->string('substitute_reason', 255)->nullable()->after('original_driver_id');
                }
                if (!Schema::hasColumn('collection_routes', 'rescheduled_from_date')) {
                    $table->date('rescheduled_from_date')->nullable()->after('status');
                }
                if (!Schema::hasColumn('collection_routes', 'rescheduled_from_time')) {
                    $table->time('rescheduled_from_time')->nullable()->after('rescheduled_from_date');
                }
                if (!Schema::hasColumn('collection_routes', 'reschedule_reason')) {
                    $table->string('reschedule_reason', 255)->nullable()->after('rescheduled_from_time');
                }
                if (!Schema::hasColumn('collection_routes', 'rescheduled_at')) {
                    $table->timestamp('rescheduled_at')->nullable()->after('reschedule_reason');
                }
                if (!Schema::hasColumn('collection_routes', 'reschedule_count')) {
                    $table->unsignedSmallInteger('reschedule_count')->default(0)->after('rescheduled_at');
                }
                if (!Schema::hasColumn('collection_routes', 'is_manual_override')) {
                    $table->boolean('is_manual_override')->default(false)->after('reschedule_count');
                }
                if (!Schema::hasColumn('collection_routes', 'override_reason')) {
                    $table->string('override_reason', 255)->nullable()->after('is_manual_override');
                }
            });

            // Backfill null assigned_personnel_id from linked truck.driver_id & reconcile orphaned ongoing routes
            $routesMissingDriver = DB::table('collection_routes')
                ->whereNull('assigned_personnel_id')
                ->whereNotNull('truck_id')
                ->get(['id', 'truck_id']);

            foreach ($routesMissingDriver as $r) {
                $truckDriverId = DB::table('trucks')->where('id', $r->truck_id)->value('driver_id');
                if ($truckDriverId) {
                    DB::table('collection_routes')->where('id', $r->id)->update([
                        'assigned_personnel_id' => $truckDriverId,
                    ]);
                }
            }

            // Backfill shift label from start_time where null
            $routesNoShift = DB::table('collection_routes')
                ->whereNull('shift')
                ->get(['id', 'start_time']);

            foreach ($routesNoShift as $r) {
                $hour = (int) substr((string) ($r->start_time ?? '08:00:00'), 0, 2);
                $shift = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'night');
                DB::table('collection_routes')->where('id', $r->id)->update(['shift' => $shift]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('trucks')) {
            if ($this->indexExists('trucks', 'trucks_driver_id_unique')) {
                Schema::table('trucks', function (Blueprint $table) {
                    $table->dropUnique('trucks_driver_id_unique');
                });
            }
            Schema::table('trucks', function (Blueprint $table) {
                $cols = array_filter(['capacity_tons', 'crew_size'], fn ($c) => Schema::hasColumn('trucks', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('drivers')) {
            foreach (['drivers_user_id_unique', 'drivers_license_number_unique'] as $idx) {
                if ($this->indexExists('drivers', $idx)) {
                    Schema::table('drivers', function (Blueprint $table) use ($idx) {
                        $table->dropUnique($idx);
                    });
                }
            }
        }

        if (Schema::hasTable('users') && $this->indexExists('users', 'users_employee_code_unique')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique('users_employee_code_unique');
            });
        }

        if (Schema::hasTable('barangays') && $this->indexExists('barangays', 'barangays_name_unique')) {
            Schema::table('barangays', function (Blueprint $table) {
                $table->dropUnique('barangays_name_unique');
            });
        }

        if (Schema::hasTable('collection_routes')) {
            Schema::table('collection_routes', function (Blueprint $table) {
                $cols = array_filter([
                    'shift',
                    'original_driver_id',
                    'substitute_reason',
                    'rescheduled_from_date',
                    'rescheduled_from_time',
                    'reschedule_reason',
                    'rescheduled_at',
                    'reschedule_count',
                    'is_manual_override',
                    'override_reason',
                ], fn ($c) => Schema::hasColumn('collection_routes', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }

    private function inferCapacityTons(?string $capacity, ?string $truckType): float
    {
        $text = strtolower((string) ($capacity ?? ''));
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:mt|tons?|t\b)/i', $text, $m)) {
            return round((float) $m[1], 2);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:m3|m³|cu\.?m)/i', $text, $m)) {
            return round(((float) $m[1]) * 0.5, 2);
        }
        $type = strtolower((string) ($truckType ?? ''));
        if (str_contains($type, 'mini')) {
            return 2.00;
        }
        if (str_contains($type, 'open dump')) {
            return 8.00;
        }
        if (str_contains($type, 'arm-roll')) {
            return 7.50;
        }
        if (str_contains($type, 'dump')) {
            return 5.00;
        }
        return 6.50;
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }
            return false;
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
            return count($rows) > 0;
        }
        return false;
    }
};
