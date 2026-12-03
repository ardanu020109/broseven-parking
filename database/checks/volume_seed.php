<?php

use App\Models\ParkingTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Data uji volume (HANYA untuk development)
|--------------------------------------------------------------------------
| Isi : $env:VOLUME_ACTION='seed'; $env:VOLUME='30000'
| Hapus: $env:VOLUME_ACTION='clean'
| lalu: php artisan tinker --execute="require base_path('database/checks/volume_seed.php');"
*/

if (app()->isProduction()) {
    echo 'Tidak boleh dijalankan di production.' . PHP_EOL;

    return;
}

$action = getenv('VOLUME_ACTION') ?: 'seed';

if ($action === 'clean') {
    $ids = ParkingTransaction::query()->where('ticket_number', 'like', 'PERF%')->pluck('id');

    foreach ($ids->chunk(1000) as $chunk) {
        DB::table('parking_payments')->whereIn('parking_transaction_id', $chunk->all())->delete();
        DB::table('parking_transactions')->whereIn('id', $chunk->all())->delete();
    }

    echo 'Data uji volume dihapus: ' . $ids->count() . ' karcis.' . PHP_EOL;

    return;
}

$volume = max(100, min(200000, (int) (getenv('VOLUME') ?: 20000)));
$employees = User::query()->employees()->active()->orderBy('id')->get();

if ($employees->isEmpty()) {
    echo 'Butuh minimal satu karyawan aktif. Jalankan: php artisan db:seed --class=DemoDataSeeder' . PHP_EOL;

    return;
}

$start = (int) DB::table('parking_transactions')
    ->where('ticket_number', 'like', 'PERF%')
    ->selectRaw('COALESCE(MAX(CAST(SUBSTRING(ticket_number, 5) AS UNSIGNED)), 0) AS n')
    ->value('n');

$today = now()->startOfDay();
$stamp = now()->format('Y-m-d H:i:s');
$buffer = [];
$inserted = 0;

$flush = function () use (&$buffer, &$inserted) {
    if ($buffer !== []) {
        ParkingTransaction::query()->insert($buffer);
        $inserted += count($buffer);
        $buffer = [];
    }
};

for ($i = 1; $i <= $volume; $i++) {
    $n = $start + $i;
    $daysAgo = $n % 120;
    $entry = $today->copy()->subDays($daysAgo)->addMinutes(360 + (($n * 7) % 720));
    $state = $n % 20 === 0 ? 'cancelled' : ($n % 20 === 1 && $daysAgo === 0 ? 'active' : 'completed');
    $duration = 30 + (($n * 13) % 270);
    $exit = $state === 'completed' ? $entry->copy()->addMinutes($duration) : null;

    $buffer[] = [
        'ticket_number' => sprintf('PERF%06d', $n),
        'qr_token' => bin2hex(random_bytes(24)),
        'employee_id' => $employees[$n % $employees->count()]->id,
        'plate_number' => sprintf('DP %06d XX', $n),
        'plate_number_normalized' => sprintf('DP%06dXX', $n),
        'vehicle_type' => ['motor', 'mobil', 'motor', 'truk'][$n % 4],
        'entry_at' => $entry->format('Y-m-d H:i:s'),
        'exit_at' => $exit?->format('Y-m-d H:i:s'),
        'ticket_status' => $state,
        'payment_status' => $state === 'completed' ? 'paid' : ($state === 'cancelled' ? 'cancelled' : 'unpaid'),
        'rate_per_hour' => 5000,
        'minimum_fee' => 5000,
        'grace_period_minutes' => 0,
        'rounding_minutes' => 60,
        'duration_minutes' => $state === 'completed' ? $duration : null,
        'total_fee' => $state === 'completed' ? ((int) ceil($duration / 60)) * 5000 : null,
        'created_at' => $stamp,
        'updated_at' => $stamp,
    ];

    if (count($buffer) >= 1000) {
        $flush();
    }
}

$flush();

$payments = 0;
$batch = [];

ParkingTransaction::query()
    ->where('ticket_number', 'like', 'PERF%')
    ->where('ticket_status', 'completed')
    ->whereDoesntHave('payment')
    ->orderBy('id')
    ->chunkById(1000, function ($tickets) use (&$payments, $stamp) {
        $rows = [];

        foreach ($tickets as $ticket) {
            $rows[] = [
                'payment_number' => 'PRF' . substr($ticket->ticket_number, 4),
                'parking_transaction_id' => $ticket->id,
                'employee_id' => $ticket->employee_id,
                'method' => ['cash', 'qris', 'cash', 'debit'][$ticket->id % 4],
                'amount' => $ticket->total_fee,
                'amount_received' => null,
                'change_amount' => 0,
                'duration_minutes' => $ticket->duration_minutes,
                'paid_at' => $ticket->exit_at->format('Y-m-d H:i:s'),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        DB::table('parking_payments')->insert($rows);
        $payments += count($rows);
    });

echo "Data uji volume dibuat: {$inserted} karcis dan {$payments} pembayaran (nomor karcis berawalan PERF)." . PHP_EOL;
echo 'Hapus dengan: $env:VOLUME_ACTION=''clean'' lalu jalankan skrip ini lagi.' . PHP_EOL;
