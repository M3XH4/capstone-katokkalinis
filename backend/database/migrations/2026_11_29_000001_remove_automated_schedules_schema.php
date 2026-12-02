<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $posterBarangayNames = [
            'Carmen', 'Kauswagan', 'Bayabas',
            'Macasandig', 'Cugman', 'Tablon', 'Balubal', 'Puntod', 'Macabalan',
            'Iponan', 'Canitoan',
            'Bugo', 'Puerto', 'Agusan', 'Gusa', 'Lapasan',
            'Bayanga', 'Mambuaya', 'Dansolihon', 'Tignapoloan', 'Besigan',
            'Baikingon', 'San Simon', 'Pagalungan', 'Tagpangi', 'Taglimao', 'Tuburan', 'Pigsag-an', 'Tumpagon',
            'Barangays 1-40', 'Around Agora', 'Vamenta - Calamansi Drive', 'Coastal Road - Lazaro',
            'Patag to Kinasanghan', 'Zayas - Masterson', 'Kauswagan to Bonbon', 'Macanhan - Balulang',
            'Lapasan to Bugo', 'J.R. Borja Extension', 'Bugo to Lapasan', 'Puntod - Macabalan',
            'Carmen & Puerto Market',
        ];

        // 1. Delete poster-generated CollectionRoute & CollectionRouteStop records
        if (Schema::hasTable('collection_routes')) {
            $posterRouteQuery = DB::table('collection_routes')->where(function ($q) {
                if (Schema::hasColumn('collection_routes', 'automated_schedule_key')) {
                    $q->orWhereNotNull('automated_schedule_key');
                }
                $q->orWhere('route_name', 'like', 'Tuesday & Friday%')
                    ->orWhere('route_name', 'like', 'Wednesday & Saturday%')
                    ->orWhere('route_name', 'like', 'Every 1st & 3rd Sunday%')
                    ->orWhere('route_name', 'like', 'Every 2nd & 4th Sunday%')
                    ->orWhere('route_name', 'like', 'Nightly Collection%')
                    ->orWhere('notes', 'like', '%Auto-Schedule%')
                    ->orWhere('notes', 'like', '%Official Schedule%')
                    ->orWhere('notes', 'like', '%Tencil%')
                    ->orWhere('notes', 'like', '%0936 2567%')
                    ->orWhere('notes', 'like', '%0906 1671%')
                    ->orWhere('notes', 'like', '%0936 1856%')
                    ->orWhere('start_location', 'like', '%Motorpool Dispatch%')
                    ->orWhere('start_location', 'like', '%District 2 Dispatch%')
                    ->orWhere('start_location', 'like', '%West Dispatch (Iponan%')
                    ->orWhere('start_location', 'like', '%East Highway Dispatch%')
                    ->orWhere('start_location', 'like', '%Upland Dispatch%')
                    ->orWhere('start_location', 'like', '%Central Night Dispatch%');
            });

            $posterRouteIds = $posterRouteQuery->pluck('id')->all();
            if (!empty($posterRouteIds)) {
                if (Schema::hasTable('collection_route_stops')) {
                    DB::table('collection_route_stops')->whereIn('collection_route_id', $posterRouteIds)->delete();
                }
                DB::table('collection_routes')->whereIn('id', $posterRouteIds)->delete();
            }
        }

        // 2. Delete poster-generated CollectionSchedule records & non-pilot poster Barangays
        if (Schema::hasTable('barangays')) {
            $posterBarangayIds = DB::table('barangays')
                ->where(function ($q) use ($posterBarangayNames) {
                    $q->whereIn('name', $posterBarangayNames)
                        ->orWhere('code', 'like', 'CORR-%')
                        ->orWhere('description', 'like', '%6AM–8AM%')
                        ->orWhere('description', 'like', '%6AM-8AM%')
                        ->orWhere('description', 'like', '%1st & 3rd Sunday%')
                        ->orWhere('description', 'like', '%2nd & 4th Sunday%');
                })
                ->whereNotIn('name', array_merge(
                    array_map(fn ($i) => "Barangay {$i}", range(1, 40)),
                    ['Cogon Market Zone', 'Carmen Market Zone']
                ))
                ->pluck('id')
                ->all();

            if (Schema::hasTable('collection_schedules')) {
                DB::table('collection_schedules')
                    ->where(function ($q) use ($posterBarangayIds) {
                        $q->where('notes', 'like', '%Auto-Schedule%')
                            ->orWhere('notes', 'like', '%Official Schedule%')
                            ->orWhere('notes', 'like', '%Tencil%');
                        if (!empty($posterBarangayIds)) {
                            $q->orWhereIn('barangay_id', $posterBarangayIds);
                        }
                    })
                    ->delete();
            }

            if (!empty($posterBarangayIds)) {
                $fallbackBrgyId = DB::table('barangays')->where('name', 'Barangay 1')->value('id');
                if (Schema::hasTable('users') && Schema::hasColumn('users', 'barangay_id')) {
                    DB::table('users')->whereIn('barangay_id', $posterBarangayIds)->update(['barangay_id' => $fallbackBrgyId]);
                }
                if (Schema::hasTable('reports') && Schema::hasColumn('reports', 'barangay_id')) {
                    DB::table('reports')->whereIn('barangay_id', $posterBarangayIds)->update(['barangay_id' => $fallbackBrgyId]);
                }
                if (Schema::hasTable('collection_logs') && Schema::hasColumn('collection_logs', 'barangay_id')) {
                    DB::table('collection_logs')->whereIn('barangay_id', $posterBarangayIds)->update(['barangay_id' => $fallbackBrgyId]);
                }
                if (Schema::hasTable('collection_routes') && Schema::hasColumn('collection_routes', 'barangay_id')) {
                    DB::table('collection_routes')->whereIn('barangay_id', $posterBarangayIds)->update(['barangay_id' => $fallbackBrgyId]);
                }
                DB::table('barangays')->whereIn('id', $posterBarangayIds)->delete();
            }
        }

        // 3. Reset trucks whose operating_zone was overwritten by poster schedule deployments
        if (Schema::hasTable('trucks') && Schema::hasColumn('trucks', 'operating_zone')) {
            DB::table('trucks')
                ->where(function ($q) {
                    $q->where('operating_zone', 'like', 'Tue & Fri%')
                        ->orWhere('operating_zone', 'like', 'Wed & Sat%')
                        ->orWhere('operating_zone', 'like', '1st & 3rd Sunday%')
                        ->orWhere('operating_zone', 'like', '2nd & 4th Sunday%')
                        ->orWhere('operating_zone', 'like', 'Nightly%');
                })
                ->update(['operating_zone' => 'Poblacion Core']);
        }

        // 4. Remove Tencil poster contractor & automated_schedule audit logs if present
        if (Schema::hasTable('contractors')) {
            $tencilIds = DB::table('contractors')->where('company_name', 'like', '%Tencil%')->pluck('id')->all();
            if (!empty($tencilIds)) {
                if (Schema::hasTable('trucks') && Schema::hasColumn('trucks', 'contractor_id')) {
                    DB::table('trucks')->whereIn('contractor_id', $tencilIds)->update(['contractor_id' => null]);
                }
                DB::table('contractors')->whereIn('id', $tencilIds)->delete();
            }
        }

        if (Schema::hasTable('activity_logs')) {
            DB::table('activity_logs')->where('action', 'like', 'automated_schedule%')->delete();
        }

        // 5. Drop automated_schedule_key column & automated_schedule_assignments table
        if (Schema::hasTable('collection_routes') && Schema::hasColumn('collection_routes', 'automated_schedule_key')) {
            try {
                Schema::table('collection_routes', function (Blueprint $table) {
                    $table->dropIndex(['automated_schedule_key']);
                });
            } catch (\Throwable) {
                // Index may already be absent
            }

            Schema::table('collection_routes', function (Blueprint $table) {
                $table->dropColumn('automated_schedule_key');
            });
        }

        Schema::dropIfExists('automated_schedule_assignments');
    }

    public function down(): void
    {
        // Intentionally empty — Automated Schedule & poster data permanently removed.
    }
};
