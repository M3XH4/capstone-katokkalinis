<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('barangays') && !Schema::hasColumn('barangays', 'route_number')) {
            Schema::table('barangays', function (Blueprint $table) {
                $table->unsignedTinyInteger('route_number')->nullable()->after('code')->index();
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'availability_status')) {
                    $table->string('availability_status', 30)->default('available')->after('barangay_id')->index();
                }
                if (!Schema::hasColumn('users', 'license_number')) {
                    $table->string('license_number', 60)->nullable()->after('phone');
                }
            });
        }

        if (Schema::hasTable('collection_trips')) {
            Schema::table('collection_trips', function (Blueprint $table) {
                if (!Schema::hasColumn('collection_trips', 'is_manual_override')) {
                    $table->boolean('is_manual_override')->default(false)->after('is_delayed');
                }
                if (!Schema::hasColumn('collection_trips', 'manual_override_reason')) {
                    $table->text('manual_override_reason')->nullable()->after('is_manual_override');
                }
                if (!Schema::hasColumn('collection_trips', 'rescheduled_from_date')) {
                    $table->date('rescheduled_from_date')->nullable()->after('collection_date');
                }
                if (!Schema::hasColumn('collection_trips', 'reschedule_reason')) {
                    $table->text('reschedule_reason')->nullable()->after('rescheduled_from_date');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('barangays') && Schema::hasColumn('barangays', 'route_number')) {
            Schema::table('barangays', function (Blueprint $table) {
                $table->dropColumn('route_number');
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'availability_status')) {
                    $table->dropColumn('availability_status');
                }
                if (Schema::hasColumn('users', 'license_number')) {
                    $table->dropColumn('license_number');
                }
            });
        }

        if (Schema::hasTable('collection_trips')) {
            Schema::table('collection_trips', function (Blueprint $table) {
                foreach (['is_manual_override', 'manual_override_reason', 'rescheduled_from_date', 'reschedule_reason'] as $col) {
                    if (Schema::hasColumn('collection_trips', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
