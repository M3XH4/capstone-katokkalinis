<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'employee_code')) {
                $table->string('employee_code', 60)->nullable()->after('name');
            }
            if (!Schema::hasColumn('users', 'personnel_status')) {
                $table->string('personnel_status', 40)->default('active')->after('address');
            }
            if (!Schema::hasColumn('users', 'category')) {
                $table->string('category', 120)->nullable()->after('personnel_status');
            }
            if (!Schema::hasColumn('users', 'contract_type')) {
                $table->string('contract_type', 80)->nullable()->after('category');
            }
            if (!Schema::hasColumn('users', 'partner_agency')) {
                $table->string('partner_agency', 120)->nullable()->after('contract_type');
            }
            if (!Schema::hasColumn('users', 'assigned_zone')) {
                $table->string('assigned_zone', 160)->nullable()->after('partner_agency');
            }
            if (!Schema::hasColumn('users', 'shift_schedule')) {
                $table->string('shift_schedule', 160)->nullable()->after('assigned_zone');
            }
            if (!Schema::hasColumn('users', 'personnel_meta')) {
                $table->json('personnel_meta')->nullable()->after('shift_schedule');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $cols = [
                'employee_code',
                'personnel_status',
                'category',
                'contract_type',
                'partner_agency',
                'assigned_zone',
                'shift_schedule',
                'personnel_meta',
            ];
            $existing = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('users', $c)));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
