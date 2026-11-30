<?php

use App\Models\ParkingRate;
use App\Models\ParkingRateHistory;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\ParkingFeeService;
use App\Services\ParkingRateService;
use Illuminate\Support\Facades\DB;

$check = function (string $name, callable $fn): void {
    try {
        $result = $fn();
        $ok = $result === true;
        $note = is_string($result) ? " -> {$result}" : '';
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . $note . PHP_EOL;
};

$fees = app(ParkingFeeService::class);
$rates = app(ParkingRateService::class);

echo 'Pengecekan perhitungan biaya dan tarif (database development)' . PHP_EOL . PHP_EOL;

echo 'Tarif yang berlaku sekarang:' . PHP_EOL;
foreach (ParkingRate::VEHICLE_TYPES as $type => $label) {
    $rate = ParkingRate::currentFor($type);
    echo '  ' . str_pad($label, 20) . ($rate
        ? 'Rp' . number_format($rate->rate_per_hour, 0, ',', '.') . '/jam, minimum Rp'
            . number_format($rate->minimum_fee, 0, ',', '.') . ', toleransi ' . $rate->grace_period_minutes
            . ' menit, pembulatan ' . $rate->rounding_minutes . ' menit'
        : 'belum diatur') . PHP_EOL;
}
echo PHP_EOL;

// ---------- Rumus (contoh dari spesifikasi) ----------
$check('1 jam = Rp5.000', fn () => $fees->forDuration(5000, 5000, 0, 60, 60)['total_fee'] === 5000);
$check('2 jam = Rp10.000', fn () => $fees->forDuration(5000, 5000, 0, 60, 120)['total_fee'] === 10000);
$check('3 jam 30 menit = Rp20.000', fn () => $fees->forDuration(5000, 5000, 0, 60, 210)['total_fee'] === 20000);

// ---------- Invarian versi tarif ----------
foreach (array_keys(ParkingRate::VEHICLE_TYPES) as $type) {
    $effective = ParkingRate::query()->where('vehicle_type', $type)->where('is_active', true)->effectiveAt(now())->count();
    $pending = ParkingRate::query()->where('vehicle_type', $type)->where('is_active', true)->where('effective_from', '>', now())->count();

    $check("{$type}: paling banyak 1 tarif berlaku", fn () => $effective <= 1 ?: "{$effective} tarif berlaku bersamaan");
    $check("{$type}: paling banyak 1 perubahan terjadwal", fn () => $pending <= 1 ?: "{$pending} perubahan terjadwal");
}

// ---------- Biaya semua karcis aktif dibandingkan dengan rumus independen ----------
$now = now();
$mismatch = [];
$tickets = ParkingTransaction::query()->active()->get();

foreach ($tickets as $t) {
    $minutes = max(0, intdiv($now->getTimestamp() - $t->entry_at->getTimestamp(), 60));
    $grace = (int) $t->grace_period_minutes;
    $round = (int) ($t->rounding_minutes ?: 60);

    if ($grace > 0 && $minutes <= $grace) {
        $expected = 0;
    } else {
        $units = max(1, (int) ceil($minutes / $round));
        $expected = max((int) ceil($units * $round * $t->rate_per_hour / 60), (int) $t->minimum_fee);
    }

    $expected = min($expected, ParkingFeeService::MAX_FEE);
    $actual = $fees->forTransaction($t, $now)['total_fee'];

    if ($actual !== $expected) {
        $mismatch[] = "{$t->ticket_number}: service={$actual} independen={$expected}";
    }
}

$check('Biaya ' . $tickets->count() . ' karcis aktif cocok dengan rumus independen', fn () =>
    $mismatch === [] ?: implode('; ', array_slice($mismatch, 0, 3)));
$check('Semua karcis memiliki pembulatan dan tarif yang valid', fn () =>
    ParkingTransaction::query()->where(fn ($q) => $q->where('rounding_minutes', '<', 1)->orWhere('rate_per_hour', '<', 1))->doesntExist());

// ---------- Perubahan tarif (dibatalkan dengan rollback) ----------
$before = [
    'rates' => ParkingRate::query()->count(),
    'histories' => ParkingRateHistory::query()->count(),
    'current' => ParkingRate::currentFor('motor')?->only(['id', 'rate_per_hour', 'ended_at']),
];

DB::beginTransaction();

try {
    $user = User::query()->employees()->active()->orderBy('id')->first() ?? User::factory()->employee()->create();
    $current = ParkingRate::currentFor('motor');

    if (! $current) {
        echo '[SKIP] Tarif motor belum ada, pengujian perubahan dilewati.' . PHP_EOL;
    } else {
        $newRate = $current->rate_per_hour + 1000;
        $values = [
            'rate_per_hour' => $newRate,
            'minimum_fee' => $current->minimum_fee,
            'grace_period_minutes' => $current->grace_period_minutes,
            'rounding_minutes' => $current->rounding_minutes,
        ];

        $card = $rates->change($user, 'motor', $values);

        $check('Perubahan langsung: tarif baru berlaku', fn () =>
            ParkingRate::currentFor('motor')->rate_per_hour === $newRate && $card['pending'] === null);
        $check('Perubahan langsung: versi lama tidak ditimpa', fn () =>
            ParkingRate::query()->whereKey($current->id)->value('rate_per_hour') === $current->rate_per_hour);
        $check('Perubahan langsung: riwayat tercatat', fn () =>
            ParkingRateHistory::query()->count() === $before['histories'] + 1);

        $values['rate_per_hour'] = $newRate + 500;
        $card = $rates->change($user, 'motor', $values, now()->addDays(2));

        $check('Perubahan terjadwal: tarif berlaku belum berubah', fn () =>
            ParkingRate::currentFor('motor')->rate_per_hour === $newRate && $card['pending']['rate_per_hour'] === $newRate + 500);

        $card = $rates->cancelPending($user, 'motor');

        $check('Jadwal dibatalkan: tidak ada perubahan terjadwal', fn () => $card['pending'] === null);
        $check('Jadwal dibatalkan: tarif berlaku tetap', fn () => ParkingRate::currentFor('motor')->rate_per_hour === $newRate);
    }
} finally {
    DB::rollBack();
}

$check('Setelah rollback, tarif kembali seperti semula', fn () =>
    ParkingRate::query()->count() === $before['rates']
    && ParkingRateHistory::query()->count() === $before['histories']
    && ParkingRate::currentFor('motor')?->only(['id', 'rate_per_hour', 'ended_at']) == $before['current']);

echo PHP_EOL . 'Selesai.' . PHP_EOL;
