<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Deduplicate vendors.user_id before adding UNIQUE constraint
        $dupUserIds = DB::table('vendors')
            ->select('user_id')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');

        foreach ($dupUserIds as $uid) {
            $keepId = DB::table('vendors')->where('user_id', $uid)->orderBy('id')->value('id');
            DB::table('vendors')
                ->where('user_id', $uid)
                ->where('id', '!=', $keepId)
                ->update(['user_id' => null]);
        }

        // 2. Deduplicate vendors(market, stall_number) before adding composite UNIQUE
        $dupStalls = DB::table('vendors')
            ->select('market', 'stall_number')
            ->whereNotNull('market')
            ->whereNotNull('stall_number')
            ->where('market', '!=', '')
            ->where('stall_number', '!=', '')
            ->groupBy('market', 'stall_number')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupStalls as $pair) {
            $keepId = DB::table('vendors')
                ->where('market', $pair->market)
                ->where('stall_number', $pair->stall_number)
                ->orderBy('id')
                ->value('id');

            $others = DB::table('vendors')
                ->where('market', $pair->market)
                ->where('stall_number', $pair->stall_number)
                ->where('id', '!=', $keepId)
                ->get(['id', 'stall_number']);

            foreach ($others as $row) {
                DB::table('vendors')
                    ->where('id', $row->id)
                    ->update(['stall_number' => $row->stall_number . '-DUP-' . $row->id]);
            }
        }

        // 3. Deduplicate collection_schedules(barangay_id, date, pickup_time)
        $dupSchedules = DB::table('collection_schedules')
            ->select('barangay_id', 'date', 'pickup_time')
            ->whereNotNull('barangay_id')
            ->whereNotNull('date')
            ->whereNotNull('pickup_time')
            ->groupBy('barangay_id', 'date', 'pickup_time')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupSchedules as $sched) {
            $keepId = DB::table('collection_schedules')
                ->where('barangay_id', $sched->barangay_id)
                ->where('date', $sched->date)
                ->where('pickup_time', $sched->pickup_time)
                ->orderBy('id')
                ->value('id');

            DB::table('collection_schedules')
                ->where('barangay_id', $sched->barangay_id)
                ->where('date', $sched->date)
                ->where('pickup_time', $sched->pickup_time)
                ->where('id', '!=', $keepId)
                ->delete();
        }

        // 4. Add unique constraints safely
        try {
            Schema::table('vendors', function (Blueprint $table) {
                $table->unique('user_id', 'vendors_user_id_unique');
            });
        } catch (\Throwable) {
        }

        try {
            Schema::table('vendors', function (Blueprint $table) {
                $table->unique(['market', 'stall_number'], 'vendors_market_stall_unique');
            });
        } catch (\Throwable) {
        }

        try {
            Schema::table('collection_schedules', function (Blueprint $table) {
                $table->unique(['barangay_id', 'date', 'pickup_time'], 'csched_brgy_date_time_unique');
            });
        } catch (\Throwable) {
        }

        // 5. Drop redundant non-unique indexes if present
        $redundantIndexes = [
            ['attendances', 'idx_att_user_date'],
            ['truck_locations', 'idx_tlocs_truck_recorded'],
            ['clenro_pileup_reports', 'idx_pileup_clog_id'],
            ['clenro_pileup_reports', 'idx_pileup_incident_date'],
            ['trucks', 'idx_trucks_driver_id'],
        ];

        foreach ($redundantIndexes as [$tableName, $indexName]) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            } catch (\Throwable) {
            }
        }
    }

    public function down(): void
    {
        foreach ([
            ['vendors', 'vendors_user_id_unique'],
            ['vendors', 'vendors_market_stall_unique'],
            ['collection_schedules', 'csched_brgy_date_time_unique'],
        ] as [$tableName, $indexName]) {
            try {
                Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                    $table->dropUnique($indexName);
                });
            } catch (\Throwable) {
            }
        }
    }
};
