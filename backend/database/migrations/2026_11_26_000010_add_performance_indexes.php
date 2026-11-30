<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function safeAddIndex(string $table, array $columns, string $indexName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $col) {
            if (!Schema::hasColumn($table, $col)) {
                return;
            }
        }
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName) {
                $blueprint->index($columns, $indexName);
            });
        } catch (\Throwable) {
            // Index already exists or driver skipped duplicate index creation
        }
    }

    private function safeDropIndex(string $table, string $indexName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
                $blueprint->dropIndex($indexName);
            });
        } catch (\Throwable) {
            // Ignore missing index on rollback
        }
    }

    public function up(): void
    {
        $this->safeAddIndex('collection_logs', ['truck_id', 'id'], 'idx_clogs_truck_id');
        $this->safeAddIndex('collection_logs', ['created_at'], 'idx_clogs_created_at');

        $this->safeAddIndex('collection_routes', ['truck_id', 'collection_date'], 'idx_croutes_truck_date');
        $this->safeAddIndex('collection_routes', ['status'], 'idx_croutes_status');

        $this->safeAddIndex('truck_locations', ['truck_id', 'recorded_at'], 'idx_tlocs_truck_recorded');

        $this->safeAddIndex('notifications', ['user_id', 'is_read', 'created_at'], 'idx_notifs_user_read_created');

        $this->safeAddIndex('attendance', ['user_id', 'date'], 'idx_att_user_date');
        $this->safeAddIndex('attendance', ['date', 'is_archived'], 'idx_att_date_archived');

        $this->safeAddIndex('clenro_pileup_reports', ['collection_log_id'], 'idx_pileup_clog_id');
        $this->safeAddIndex('clenro_pileup_reports', ['incident_date'], 'idx_pileup_incident_date');
    }

    public function down(): void
    {
        $this->safeDropIndex('collection_logs', 'idx_clogs_truck_id');
        $this->safeDropIndex('collection_logs', 'idx_clogs_created_at');

        $this->safeDropIndex('collection_routes', 'idx_croutes_truck_date');
        $this->safeDropIndex('collection_routes', 'idx_croutes_status');

        $this->safeDropIndex('truck_locations', 'idx_tlocs_truck_recorded');

        $this->safeDropIndex('notifications', 'idx_notifs_user_read_created');

        $this->safeDropIndex('attendance', 'idx_att_user_date');
        $this->safeDropIndex('attendance', 'idx_att_date_archived');

        $this->safeDropIndex('clenro_pileup_reports', 'idx_pileup_clog_id');
        $this->safeDropIndex('clenro_pileup_reports', 'idx_pileup_incident_date');
    }
};
