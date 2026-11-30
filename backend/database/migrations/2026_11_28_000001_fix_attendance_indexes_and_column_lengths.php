<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendances')) {
            try {
                Schema::table('attendances', function (Blueprint $table) {
                    $table->index(['user_id', 'date'], 'idx_att_user_date');
                });
            } catch (\Throwable) {
            }

            try {
                Schema::table('attendances', function (Blueprint $table) {
                    $table->index(['date', 'is_archived'], 'idx_att_date_archived');
                });
            } catch (\Throwable) {
            }
        }

        if (Schema::hasTable('collection_logs') && DB::getDriverName() === 'mysql') {
            try {
                DB::statement('ALTER TABLE `collection_logs` MODIFY `barangay_name` VARCHAR(160) NOT NULL');
            } catch (\Throwable) {
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendances')) {
            try {
                Schema::table('attendances', function (Blueprint $table) {
                    $table->dropIndex('idx_att_user_date');
                });
            } catch (\Throwable) {
            }

            try {
                Schema::table('attendances', function (Blueprint $table) {
                    $table->dropIndex('idx_att_date_archived');
                });
            } catch (\Throwable) {
            }
        }
    }
};
