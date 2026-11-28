<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ParkingDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        // Lokasi parkir
        if (! DB::table('parking_locations')->exists()) {
            DB::table('parking_locations')->insert([
                'name' => 'BroSeven! Parking - Lokasi Utama',
                'address' => 'Makassar, Sulawesi Selatan',
                'phone' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Tarif default: Rp5.000 per jam untuk setiap jenis kendaraan
        foreach (['motor', 'mobil', 'truk', 'lainnya'] as $type) {
            if (DB::table('parking_rates')->where('vehicle_type', $type)->exists()) {
                continue;
            }

            $values = [
                'vehicle_type' => $type,
                'rate_per_hour' => 5000,
                'minimum_fee' => 5000,
                'grace_period_minutes' => 0,
                'rounding_minutes' => 60,
                'effective_from' => now()->startOfDay()->format('Y-m-d H:i:s'),
                'is_active' => true,
            ];

            $rateId = DB::table('parking_rates')->insertGetId($values + [
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('parking_rate_histories')->insert([
                'parking_rate_id' => $rateId,
                'vehicle_type' => $type,
                'action' => 'created',
                'old_values' => null,
                'new_values' => json_encode($values),
                'changed_by' => null,
                'created_at' => $now,
            ]);
        }

        // Format nomor: karcis (PARK00001) dan pembayaran (TRX000001)
        DB::table('ticket_sequences')->insertOrIgnore([
            [
                'name' => 'ticket',
                'prefix' => 'PARK',
                'digits' => 5,
                'next_number' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'payment',
                'prefix' => 'TRX',
                'digits' => 6,
                'next_number' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Pengaturan operasional
        DB::table('parking_settings')->insertOrIgnore([
            [
                'key' => 'receipt_paper_width',
                'value' => '58',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'receipt_footer_note',
                'value' => 'Simpan karcis ini. Karcis hilang dapat dikenakan denda sesuai ketentuan.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }
}
