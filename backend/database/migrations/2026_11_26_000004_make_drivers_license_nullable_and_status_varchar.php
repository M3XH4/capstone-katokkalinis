<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('drivers')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE drivers MODIFY license_number VARCHAR(255) NULL");
            DB::statement("ALTER TABLE drivers MODIFY status VARCHAR(40) NOT NULL DEFAULT 'available'");
        }
    }

    public function down(): void
    {
        // Keep nullable and varchar(40) for safe multi-status & optional license storage
    }
};
