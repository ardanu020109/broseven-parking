<?php

use App\Models\User;
use App\Services\AdminDashboardService;
use App\Services\EmployeeDashboardService;
use Illuminate\Support\Facades\DB;

$check = function (string $name, callable $fn): void {
    try {
        $result = $fn();
        $ok = $result === true || $result === null;
        $note = is_string($result) ? " -> {$result}" : '';
        if (is_string($result)) {
            $ok = false;
        }
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($note ?? '') . PHP_EOL;
};

$service = app(EmployeeDashboardService::class);
$now = now();
$fmt = 'Y-m-d H:i:s';
$todayStart = $now->copy()->startOfDay()->format($fmt);
$todayEnd = $now->copy()->endOfDay()->format($fmt);

echo 'Pengecekan dashboard karyawan (dibandingkan dengan SQL mentah)' . PHP_EOL . PHP_EOL;

$users = User::query()->orderBy('id')->get();
$results = [];

foreach ($users as $user) {
    $stats = $service->build($user)['stats'];
    $results[$user->id] = $stats;
    $id = $user->id;

    $own = fn () => DB::table('parking_transactions')->where('employee_id', $id);
    $pay = fn () => DB::table('parking_payments')->where('employee_id', $id)
        ->whereBetween('paid_at', [$todayStart, $todayEnd]);

    $expected = [
        'parked_now' => $own()->where('ticket_status', 'active')->whereNull('exit_at')->count(),
        'active_tickets' => $own()->where('ticket_status', 'active')->count(),
        'unpaid_transactions' => $own()->where('payment_status', 'unpaid')->where('ticket_status', '!=', 'cancelled')->count(),
        'entries_today' => $own()->where('ticket_status', '!=', 'cancelled')->whereBetween('entry_at', [$todayStart, $todayEnd])->count(),
        'exits_today' => $own()->where('ticket_status', 'completed')->whereBetween('exit_at', [$todayStart, $todayEnd])->count(),
        'transactions_today' => $pay()->count(),
        'revenue_today' => (int) $pay()->sum('amount'),
    ];

    $diff = [];
    foreach ($expected as $key => $value) {
        if ($stats[$key] !== $value) {
            $diff[] = "{$key}: service={$stats[$key]} sql={$value}";
        }
    }

    $check("{$user->name} ({$user->role}): 7 angka cocok dengan SQL", fn () => $diff === [] ? true : implode('; ', $diff));
}

// Jumlah seluruh pengguna harus sama dengan angka di dashboard super admin.
$admin = app(AdminDashboardService::class)->build(7)['stats'];

$check('Jumlah "masuk hari ini" semua pengguna = "Transaksi Hari Ini" admin', fn () =>
    array_sum(array_column($results, 'entries_today')) === $admin['transactions_today']
        ?: 'karyawan=' . array_sum(array_column($results, 'entries_today')) . ' admin=' . $admin['transactions_today']);

$check('Jumlah pendapatan hari ini semua pengguna = pendapatan hari ini admin', fn () =>
    array_sum(array_column($results, 'revenue_today')) === $admin['revenue_today']
        ?: 'karyawan=' . array_sum(array_column($results, 'revenue_today')) . ' admin=' . $admin['revenue_today']);

$check('Jumlah kendaraan parkir semua pengguna = kendaraan parkir admin', fn () =>
    array_sum(array_column($results, 'parked_now')) === $admin['parked_now']
        ?: 'karyawan=' . array_sum(array_column($results, 'parked_now')) . ' admin=' . $admin['parked_now']);

$check('Tidak ada qr_token / password di respons', function () use ($service, $users) {
    foreach ($users as $user) {
        $json = json_encode($service->build($user));
        if (str_contains($json, 'qr_token') || str_contains($json, 'password')) {
            return false;
        }
    }

    return true;
});

echo PHP_EOL . 'Angka untuk dicocokkan dengan tampilan di browser (karyawan aktif):' . PHP_EOL;
echo str_pad('Nama', 20) . str_pad('Parkir', 8) . str_pad('Masuk', 8) . str_pad('Keluar', 8)
    . str_pad('Transaksi', 11) . str_pad('Belum bayar', 13) . 'Pendapatan' . PHP_EOL;

foreach ($users as $user) {
    if (! $user->isEmployee() || ! $user->isActive()) {
        continue;
    }

    $s = $results[$user->id];

    echo str_pad($user->name, 20) . str_pad((string) $s['parked_now'], 8)
        . str_pad((string) $s['entries_today'], 8) . str_pad((string) $s['exits_today'], 8)
        . str_pad((string) $s['transactions_today'], 11) . str_pad((string) $s['unpaid_transactions'], 13)
        . $s['revenue_today'] . PHP_EOL;
}

echo PHP_EOL . 'Selesai.' . PHP_EOL;
