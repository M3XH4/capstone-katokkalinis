<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE reports
                MODIFY status ENUM(
                    'pending',
                    'reviewed',
                    'resolved',
                    'rejected'
                ) NOT NULL DEFAULT 'pending'
            ");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE reports
                MODIFY status ENUM(
                    'reviewed',
                    'resolved',
                    'rejected'
                ) NOT NULL DEFAULT 'reviewed'
            ");
        }
    }
};