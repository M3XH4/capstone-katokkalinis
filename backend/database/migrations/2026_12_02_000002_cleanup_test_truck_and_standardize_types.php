<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Remove test truck entries (e.g. "ambot collector truck")
        $testTruckIds = DB::table('trucks')
            ->whereRaw('LOWER(truck_type) LIKE ?', ['%ambot%'])
            ->pluck('id')
            ->all();

        if (!empty($testTruckIds)) {
            $fallbackTruckId = DB::table('trucks')
                ->whereNotIn('id', $testTruckIds)
                ->orderBy('id')
                ->value('id');

            DB::table('collection_logs')->whereIn('truck_id', $testTruckIds)->update(['truck_id' => $fallbackTruckId]);
            if ($fallbackTruckId) {
                DB::table('collection_routes')->whereIn('truck_id', $testTruckIds)->update(['truck_id' => $fallbackTruckId]);
            } else {
                DB::table('collection_routes')->whereIn('truck_id', $testTruckIds)->delete();
            }
            DB::table('trucks')->whereIn('id', $testTruckIds)->delete();
        }

        // Standardize fragmented Compactor labels into non-overlapping canonical categories
        DB::table('trucks')
            ->whereIn('truck_type', ['Compactor', 'Compactor Truck'])
            ->update(['truck_type' => 'Compactor (6.5T)']);
    }

    public function down(): void
    {
        // Intentionally left non-destructive for cleanup migration
    }
};
