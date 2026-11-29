<?php

use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Support\Facades\DB;

if (app()->isProduction()) {
    echo 'Tidak boleh dijalankan di production.' . PHP_EOL;

    return;
}

$employee = User::query()->where('email', 'demo.andi@broseven.test')->first();

if (! $employee) {
    echo 'Akun demo.andi@broseven.test belum ada. Jalankan: php artisan db:seed --class=DemoDataSeeder' . PHP_EOL;

    return;
}

$service = app(TicketService::class);
$location = ParkingLocation::default();
$rate = ParkingRate::currentFor('motor');
$issued = [];

// Hapus contoh sebelumnya (hanya yang masih aktif dan belum punya pembayaran).
ParkingTransaction::query()
    ->where('vehicle_note', 'Contoh Tahap 10')
    ->where('ticket_status', 'active')
    ->doesntHave('payment')
    ->delete();

foreach (range(1, 12) as $i) {
    $issued[] = DB::transaction(function () use ($service, $employee, $location, $rate, $i) {
        $number = $service->nextTicketNumber();

        ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => $service->generateQrToken(),
            'location_id' => $location?->id,
            'employee_id' => $employee->id,
            'plate_number' => sprintf('DD %04d ZZ', 9000 + $i),
            'vehicle_type' => 'motor',
            'vehicle_note' => 'Contoh Tahap 10',
            'entry_at' => now()->subMinutes($i * 17),
            'parking_rate_id' => $rate?->id,
            'rate_per_hour' => $rate?->rate_per_hour ?? 5000,
            'minimum_fee' => $rate?->minimum_fee ?? 5000,
            'grace_period_minutes' => $rate?->grace_period_minutes ?? 0,
            'rounding_minutes' => $rate?->rounding_minutes ?? 60,
        ]);

        return $number;
    });
}

echo 'Karcis contoh diterbitkan untuk ' . $employee->name . ': ' . $issued[0] . ' sampai ' . end($issued) . PHP_EOL;
echo 'Untuk menghapusnya: php artisan tinker --execute="App\Models\ParkingTransaction::where(\'vehicle_note\',\'Contoh Tahap 10\')->doesntHave(\'payment\')->delete(); echo \'dihapus\';"' . PHP_EOL;
