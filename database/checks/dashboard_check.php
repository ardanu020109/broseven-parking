<?php

use App\Services\AdminDashboardService;
use Illuminate\Support\Facades\DB;

$check = function (string $name, callable $fn): void {
    try {
        $ok = (bool) $fn();
        $note = '';
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . $note . PHP_EOL;
};

$days = 7;
$data = app(AdminDashboardService::class)->build($days);

$now = now();
$fmt = 'Y-m-d H:i:s';
$todayStart = $now->copy()->startOfDay()->format($fmt);
$todayEnd = $now->copy()->endOfDay()->format($fmt);
$monthStart = $now->copy()->startOfMonth()->format($fmt);
$monthEnd = $now->copy()->endOfMonth()->format($fmt);
$rangeStart = $now->copy()->startOfDay()->subDays($days - 1)->format($fmt);

$sumPayments = fn (string $from, string $to) => (int) DB::table('parking_payments')
    ->whereBetween('paid_at', [$from, $to])->sum('amount');
$countPayments = fn (string $from, string $to) => (int) DB::table('parking_payments')
    ->whereBetween('paid_at', [$from, $to])->count();
$countIssued = fn (string $from, string $to) => (int) DB::table('parking_transactions')
    ->where('ticket_status', '!=', 'cancelled')->whereBetween('entry_at', [$from, $to])->count();
$countExited = fn (string $from, string $to) => (int) DB::table('parking_transactions')
    ->where('ticket_status', 'completed')->whereNotNull('exit_at')->whereBetween('exit_at', [$from, $to])->count();

echo 'Pengecekan dashboard super admin (dibandingkan dengan SQL mentah)' . PHP_EOL . PHP_EOL;

$s = $data['stats'];

$check('Total pengguna', fn () => $s['total_users'] === DB::table('users')->count());
$check('Karyawan aktif', fn () => $s['active_employees'] === DB::table('users')
    ->where('role', 'employee')->where('status', 'active')->count());
$check('Menunggu persetujuan', fn () => $s['pending_users'] === DB::table('users')
    ->where('role', 'employee')->where('status', 'pending')->count());
$check('Kendaraan parkir saat ini', fn () => $s['parked_now'] === DB::table('parking_transactions')
    ->where('ticket_status', 'active')->count());
$check('Transaksi hari ini', fn () => $s['transactions_today'] === $countIssued($todayStart, $todayEnd));
$check('Pendapatan hari ini', fn () => $s['revenue_today'] === $sumPayments($todayStart, $todayEnd));
$check('Pendapatan bulan ini', fn () => $s['revenue_month'] === $sumPayments($monthStart, $monthEnd));

$series = $data['series'];

$check("Grafik memuat tepat {$days} hari", fn () => count($series) === $days);
$check('Tanggal grafik berurutan tanpa celah', function () use ($series, $rangeStart) {
    foreach ($series as $i => $row) {
        $expected = date('Y-m-d', strtotime($rangeStart . " +{$i} day"));
        if ($row['date'] !== $expected) {
            return false;
        }
    }
    return true;
});
$check('Total pendapatan grafik = SQL', fn () => array_sum(array_column($series, 'revenue')) === $sumPayments($rangeStart, $todayEnd));
$check('Total kendaraan masuk grafik = SQL', fn () => array_sum(array_column($series, 'entries')) === $countIssued($rangeStart, $todayEnd));
$check('Total kendaraan keluar grafik = SQL', fn () => array_sum(array_column($series, 'exits')) === $countExited($rangeStart, $todayEnd));
$check('Ringkasan periode konsisten dengan grafik', function () use ($data, $series) {
    $p = $data['period'];
    $revenue = array_sum(array_column($series, 'revenue'));
    $trx = array_sum(array_column($series, 'transactions'));

    return $p['revenue'] === $revenue
        && $p['paid_transactions'] === $trx
        && $p['average_fee'] === ($trx > 0 ? (int) round($revenue / $trx) : 0);
});
$check('Jumlah pembayaran grafik = SQL', fn () => array_sum(array_column($series, 'transactions')) === $countPayments($rangeStart, $todayEnd));

$check('Batas jumlah baris tiap tabel', fn () =>
    count($data['recent_transactions']) <= 8
    && count($data['active_employees']) <= 6
    && count($data['recent_registrations']) <= 5
    && count($data['recent_activities']) <= 10);
$check('Tidak ada qr_token / password di respons', function () use ($data) {
    $json = json_encode($data);

    return ! str_contains($json, 'qr_token') && ! str_contains($json, 'password');
});

echo PHP_EOL . 'Angka untuk dicocokkan dengan tampilan di browser:' . PHP_EOL;
foreach ($s as $key => $value) {
    echo '  ' . str_pad($key, 20) . $value . PHP_EOL;
}
echo '  ' . str_pad('periode 7 hari', 20) . 'pendapatan ' . $data['period']['revenue']
    . ', masuk ' . $data['period']['vehicles_in']
    . ', keluar ' . $data['period']['vehicles_out'] . PHP_EOL;

echo PHP_EOL . 'Selesai.' . PHP_EOL;
