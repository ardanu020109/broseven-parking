<?php

use App\Models\ParkingRate;
use Illuminate\Support\Facades\DB;

if (app()->isProduction()) {
    echo 'Tidak boleh dijalankan di production.' . PHP_EOL;

    return;
}

$current = ParkingRate::currentFor('motor');

if (! $current) {
    echo 'Tarif motor belum ada. Jalankan: php artisan db:seed --class=ParkingDefaultsSeeder' . PHP_EOL;

    return;
}

$target = $current->rate_per_hour === 5000 ? 7000 : 5000;

DB::transaction(function () use ($current, $target) {
    $current->update(['is_active' => false, 'ended_at' => now()]);

    ParkingRate::create([
        'vehicle_type' => 'motor',
        'rate_per_hour' => $target,
        'minimum_fee' => $target,
        'grace_period_minutes' => $current->grace_period_minutes,
        'rounding_minutes' => $current->rounding_minutes,
        'effective_from' => now(),
        'is_active' => true,
    ]);
});

echo 'Tarif motor sekarang Rp' . number_format($target, 0, ',', '.') . '/jam' . PHP_EOL;
