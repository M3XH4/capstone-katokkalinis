<?php

namespace Database\Seeders;

use App\Models\Barangay;
use App\Models\CollectionCheckpoint;
use App\Models\HotspotConfig;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DssSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Ensure mrf_staff role exists
        DB::table('roles')->updateOrInsert(
            ['name' => 'mrf_staff'],
            [
                'description' => 'MRF / Sanitary Landfill Staff',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        // 2. Ensure MRF Staff user exists
        $mrfUser = User::where('email', 'mrf@katokkalinis.com')->first();
        if (!$mrfUser) {
            $mrfUser = User::create([
                'name' => 'MRF Landfill Officer',
                'email' => 'mrf@katokkalinis.com',
                'password' => Hash::make('MrfStaff@123'),
                'joined_at' => now()->toDateString(),
            ]);
        }
        $mrfRoleId = DB::table('roles')->where('name', 'mrf_staff')->value('id');
        if ($mrfRoleId) {
            DB::table('user_roles')->updateOrInsert(
                ['user_id' => $mrfUser->id, 'role_id' => $mrfRoleId],
                ['updated_at' => now(), 'created_at' => now()]
            );
        }

        // 3. Ensure Barangay Admin has a barangay_id assigned if missing
        $firstBarangay = Barangay::orderBy('id')->first();
        if ($firstBarangay) {
            User::whereIn('email', ['admin@katokkalinis.com'])
                ->whereNull('barangay_id')
                ->update(['barangay_id' => $firstBarangay->id]);
        }

        // 4. Ensure all existing trucks have a unique qr_code, size, and capacity_tons
        $trucks = Truck::all();
        foreach ($trucks as $idx => $truck) {
            $dirty = false;
            if (empty($truck->qr_code)) {
                $truck->qr_code = Truck::generateQrCode($truck->truck_number, $truck->plate_number);
                $dirty = true;
            }
            if (empty($truck->size)) {
                $truck->size = ['large', 'medium', 'small'][$idx % 3];
                $dirty = true;
            }
            if (empty($truck->capacity_tons) || (float)$truck->capacity_tons <= 0) {
                $truck->capacity_tons = match ($truck->size) {
                    'large' => 10.00,
                    'small' => 3.50,
                    default => 6.00,
                };
                $dirty = true;
            }
            if ($dirty) {
                $truck->save();
            }
        }

        // 5. Ensure at least 3 default checkpoints exist per active barangay (first 10 barangays if none exist)
        if (CollectionCheckpoint::count() === 0) {
            $barangays = Barangay::orderBy('id')->take(10)->get();
            foreach ($barangays as $brgy) {
                $points = [
                    ['name' => "{$brgy->name} - Main Entrance / Purok 1", 'purok' => 'Purok 1', 'time' => '07:00:00'],
                    ['name' => "{$brgy->name} - Barangay Hall / Purok 2", 'purok' => 'Purok 2', 'time' => '07:30:00'],
                    ['name' => "{$brgy->name} - Market / Purok 3", 'purok' => 'Purok 3', 'time' => '08:00:00'],
                ];
                foreach ($points as $i => $pt) {
                    CollectionCheckpoint::create([
                        'barangay_id' => $brgy->id,
                        'name' => $pt['name'],
                        'purok' => $pt['purok'],
                        'address' => "{$brgy->name}, Cagayan de Oro City",
                        'sequence_order' => $i + 1,
                        'expected_arrival_time' => $pt['time'],
                        'qr_code' => CollectionCheckpoint::generateQrCode($brgy->id, $i + 1),
                        'is_accessible' => true,
                        'is_active' => true,
                    ]);
                }
            }
        }

        // 6. Ensure HotspotConfig exists
        HotspotConfig::current();
    }
}
