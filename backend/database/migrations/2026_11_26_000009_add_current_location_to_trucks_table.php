<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            if (!Schema::hasColumn('trucks', 'current_location')) {
                $table->string('current_location', 255)->nullable()->after('operating_zone');
            }
            if (!Schema::hasColumn('trucks', 'current_location_source')) {
                $table->string('current_location_source', 40)->nullable()->after('current_location');
            }
            if (!Schema::hasColumn('trucks', 'location_updated_at')) {
                $table->timestamp('location_updated_at')->nullable()->after('current_location_source');
            }
            if (!Schema::hasColumn('trucks', 'last_collection_total_tons')) {
                $table->decimal('last_collection_total_tons', 10, 2)->nullable()->after('location_updated_at');
            }
            if (!Schema::hasColumn('trucks', 'last_collection_completed_at')) {
                $table->timestamp('last_collection_completed_at')->nullable()->after('last_collection_total_tons');
            }
        });
    }

    public function down(): void
    {
        Schema::table('trucks', function (Blueprint $table) {
            $dropCols = array_values(array_filter([
                'current_location',
                'current_location_source',
                'location_updated_at',
                'last_collection_total_tons',
                'last_collection_completed_at',
            ], fn (string $col) => Schema::hasColumn('trucks', $col)));

            if (!empty($dropCols)) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
