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
            // Skip duplicate or unsupported indexes safely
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
            // Ignore missing index
        }
    }

    public function up(): void
    {
        // Users & Personnel
        $this->safeAddIndex('users', ['is_archived', 'id'], 'idx_users_archived_id');

        // Vendors & Market Compliance
        $this->safeAddIndex('vendors', ['status', 'business_name'], 'idx_vendors_status_name');
        $this->safeAddIndex('vendors', ['barangay_id'], 'idx_vendors_barangay_id');
        $this->safeAddIndex('vendors', ['user_id'], 'idx_vendors_user_id');

        // Inspections & Violations
        $this->safeAddIndex('inspections', ['vendor_id', 'inspected_at'], 'idx_insp_vendor_date');
        $this->safeAddIndex('inspections', ['change_status', 'updated_at'], 'idx_insp_change_updated');
        $this->safeAddIndex('violations', ['vendor_id', 'created_at'], 'idx_viol_vendor_created');
        $this->safeAddIndex('violations', ['status'], 'idx_viol_status');

        // Citizen & Driver Reports
        $this->safeAddIndex('reports', ['barangay_id', 'status', 'created_at'], 'idx_rep_brgy_status_created');
        $this->safeAddIndex('reports', ['user_id', 'created_at'], 'idx_rep_user_created');

        // Collection Schedules & Route Stops
        $this->safeAddIndex('collection_schedules', ['barangay_id', 'date', 'pickup_time'], 'idx_csched_brgy_date_time');
        $this->safeAddIndex('collection_schedules', ['date', 'status'], 'idx_csched_date_status');
        $this->safeAddIndex('collection_route_stops', ['collection_route_id', 'stop_order'], 'idx_crstops_route_order');

        // Activity Logs
        $this->safeAddIndex('activity_logs', ['created_at'], 'idx_actlog_created');
        $this->safeAddIndex('activity_logs', ['user_id', 'created_at'], 'idx_actlog_user_created');

        // Contractors, Contracts & Fleet Trucks
        $this->safeAddIndex('contracts', ['contractor_id', 'status'], 'idx_contracts_con_status');
        $this->safeAddIndex('trucks', ['status', 'truck_number'], 'idx_trucks_status_num');
        $this->safeAddIndex('trucks', ['driver_id'], 'idx_trucks_driver_id');
        $this->safeAddIndex('trucks', ['contractor_id'], 'idx_trucks_contractor_id');
    }

    public function down(): void
    {
        $this->safeDropIndex('users', 'idx_users_archived_id');
        $this->safeDropIndex('vendors', 'idx_vendors_status_name');
        $this->safeDropIndex('vendors', 'idx_vendors_barangay_id');
        $this->safeDropIndex('vendors', 'idx_vendors_user_id');
        $this->safeDropIndex('inspections', 'idx_insp_vendor_date');
        $this->safeDropIndex('inspections', 'idx_insp_change_updated');
        $this->safeDropIndex('violations', 'idx_viol_vendor_created');
        $this->safeDropIndex('violations', 'idx_viol_status');
        $this->safeDropIndex('reports', 'idx_rep_brgy_status_created');
        $this->safeDropIndex('reports', 'idx_rep_user_created');
        $this->safeDropIndex('collection_schedules', 'idx_csched_brgy_date_time');
        $this->safeDropIndex('collection_schedules', 'idx_csched_date_status');
        $this->safeDropIndex('collection_route_stops', 'idx_crstops_route_order');
        $this->safeDropIndex('activity_logs', 'idx_actlog_created');
        $this->safeDropIndex('activity_logs', 'idx_actlog_user_created');
        $this->safeDropIndex('contracts', 'idx_contracts_con_status');
        $this->safeDropIndex('trucks', 'idx_trucks_status_num');
        $this->safeDropIndex('trucks', 'idx_trucks_driver_id');
        $this->safeDropIndex('trucks', 'idx_trucks_contractor_id');
    }
};
