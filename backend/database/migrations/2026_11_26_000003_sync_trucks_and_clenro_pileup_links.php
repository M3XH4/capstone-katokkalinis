<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trucks')) {
            Schema::table('trucks', function (Blueprint $table) {
                if (!Schema::hasColumn('trucks', 'capacity')) {
                    $table->string('capacity', 120)->nullable()->after('truck_type');
                }
                if (!Schema::hasColumn('trucks', 'operating_zone')) {
                    $table->string('operating_zone', 160)->nullable()->after('capacity');
                }
            });
        }

        if (Schema::hasTable('clenro_pileup_reports')) {
            Schema::table('clenro_pileup_reports', function (Blueprint $table) {
                if (!Schema::hasColumn('clenro_pileup_reports', 'collection_log_id')) {
                    $table->foreignId('collection_log_id')
                        ->nullable()
                        ->unique()
                        ->after('id')
                        ->constrained('collection_logs')
                        ->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('clenro_pileup_reports') && Schema::hasColumn('clenro_pileup_reports', 'collection_log_id')) {
            Schema::table('clenro_pileup_reports', function (Blueprint $table) {
                $table->dropForeign(['collection_log_id']);
                $table->dropColumn('collection_log_id');
            });
        }

        if (Schema::hasTable('trucks')) {
            Schema::table('trucks', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['capacity', 'operating_zone'],
                    fn (string $c) => Schema::hasColumn('trucks', $c)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
