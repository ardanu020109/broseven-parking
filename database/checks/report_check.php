<?php

use App\Services\AdminDashboardService;
use App\Services\ReportService;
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

$reports = app(ReportService::class);
$rupiah = fn (int $n) => 'Rp' . number_format($n, 0, ',', '.');

echo 'Pengecekan laporan parkir (dibandingkan dengan SQL mentah)' . PHP_EOL . PHP_EOL;

$labels = ['today' => 'Hari Ini', 'yesterday' => 'Kemarin', 'week' => 'Minggu Ini', 'month' => 'Bulan Ini', 'year' => 'Tahun Ini'];
$table = [];

foreach ($labels as $preset => $label) {
    $report = $reports->report(['preset' => $preset]);
    $period = $reports->period(['preset' => $preset]);
    $range = [$period['start']->format('Y-m-d H:i:s'), $period['end']->format('Y-m-d H:i:s')];
    $summary = $report['summary'];

    $pay = DB::table('parking_payments')->whereBetween('paid_at', $range);
    $in = DB::table('parking_transactions')->where('ticket_status', '!=', 'cancelled')->whereBetween('entry_at', $range);
    $out = DB::table('parking_transactions')->where('ticket_status', 'completed')->whereNotNull('exit_at')->whereBetween('exit_at', $range);

    $check("{$label}: kendaraan masuk = SQL", fn () => $summary['vehicles_in'] === $in->count() ?: "laporan={$summary['vehicles_in']} sql={$in->count()}");
    $check("{$label}: kendaraan keluar = SQL", fn () => $summary['vehicles_out'] === $out->count() ?: "laporan={$summary['vehicles_out']} sql={$out->count()}");
    $check("{$label}: total transaksi = SQL", fn () => $summary['transactions'] === (clone $pay)->count());
    $check("{$label}: pendapatan = SQL", fn () => $summary['revenue'] === (int) (clone $pay)->sum('amount')
        ?: "laporan={$summary['revenue']} sql=" . (int) (clone $pay)->sum('amount'));
    $check("{$label}: transaksi gratis = SQL", fn () => $summary['free_transactions'] === (clone $pay)->where('amount', 0)->count());

    $check("{$label}: grafik berjumlah sama dengan ringkasan", fn () =>
        array_sum(array_column($report['series'], 'revenue')) === $summary['revenue']
        && array_sum(array_column($report['series'], 'transactions')) === $summary['transactions']
        && array_sum(array_column($report['series'], 'entries')) === $summary['vehicles_in']
        && array_sum(array_column($report['series'], 'exits')) === $summary['vehicles_out']);

    foreach (['by_employee' => 'karyawan', 'by_vehicle_type' => 'jenis kendaraan', 'by_method' => 'metode'] as $key => $name) {
        $check("{$label}: rincian {$name} berjumlah sama dengan ringkasan", fn () =>
            array_sum(array_column($report[$key], 'revenue')) === $summary['revenue']
            && array_sum(array_column($report[$key], 'transactions')) === $summary['transactions']);
    }

    $check("{$label}: jumlah periode pada grafik = {$report['period']['days']} hari / kelompok {$report['period']['group']}", function () use ($report) {
        $count = count($report['series']);

        return match ($report['period']['group']) {
            'day' => $count === $report['period']['days'] ?: "{$count} periode",
            'month' => $count >= 1 && $count <= $report['period']['days'],
            default => $count >= 1,
        };
    });

    $table[] = [$label, $summary['vehicles_in'], $summary['vehicles_out'], $summary['transactions'], $summary['revenue'], $summary['average_fee']];
}

// ---------- Rincian jenis kendaraan dan metode dibandingkan dengan SQL ----------
$period = $reports->period(['preset' => 'month']);
$range = [$period['start']->format('Y-m-d H:i:s'), $period['end']->format('Y-m-d H:i:s')];
$monthly = $reports->report(['preset' => 'month']);

$check('Bulan Ini: pendapatan per jenis kendaraan = SQL', function () use ($monthly, $range) {
    $sql = DB::table('parking_payments as p')->join('parking_transactions as t', 't.id', '=', 'p.parking_transaction_id')
        ->whereBetween('p.paid_at', $range)->groupBy('t.vehicle_type')->selectRaw('t.vehicle_type AS k, SUM(p.amount) AS v')->pluck('v', 'k')->map(fn ($v) => (int) $v)->all();
    $report = collect($monthly['by_vehicle_type'])->mapWithKeys(fn ($r) => [$r['type'] => $r['revenue']])->all();
    ksort($sql);
    ksort($report);

    return $sql === $report ?: 'selisih: ' . json_encode(['sql' => $sql, 'laporan' => $report]);
});
$check('Bulan Ini: pendapatan per metode = SQL', function () use ($monthly, $range) {
    $sql = DB::table('parking_payments')->whereBetween('paid_at', $range)->groupBy('method')->selectRaw('method AS k, SUM(amount) AS v')->pluck('v', 'k')->map(fn ($v) => (int) $v)->all();
    $report = collect($monthly['by_method'])->mapWithKeys(fn ($r) => [$r['method'] => $r['revenue']])->all();
    ksort($sql);
    ksort($report);

    return $sql === $report ?: 'selisih: ' . json_encode(['sql' => $sql, 'laporan' => $report]);
});
$check('Bulan Ini: pendapatan per karyawan = SQL', function () use ($monthly, $range) {
    $sql = DB::table('parking_payments')->whereBetween('paid_at', $range)->groupBy('employee_id')->selectRaw('employee_id AS k, SUM(amount) AS v')->pluck('v', 'k')->map(fn ($v) => (int) $v)->all();
    $report = collect($monthly['by_employee'])->mapWithKeys(fn ($r) => [$r['id'] => $r['revenue']])->all();
    ksort($sql);
    ksort($report);

    return $sql === $report ?: 'selisih: ' . json_encode(['sql' => $sql, 'laporan' => $report]);
});

// ---------- Kecocokan dengan dashboard super admin ----------
$dashboard = app(AdminDashboardService::class)->build(7);
$today = $reports->report(['preset' => 'today'])['summary'];
$month = $monthly['summary'];
$last7 = $reports->report([
    'preset' => 'custom',
    'date_from' => now()->subDays(6)->toDateString(),
    'date_to' => now()->toDateString(),
])['summary'];

$check('Pendapatan hari ini = dashboard', fn () => $today['revenue'] === $dashboard['stats']['revenue_today']);
$check('Kendaraan masuk hari ini = "Transaksi Hari Ini" dashboard', fn () => $today['vehicles_in'] === $dashboard['stats']['transactions_today']);
$check('Pendapatan bulan ini = dashboard', fn () => $month['revenue'] === $dashboard['stats']['revenue_month']);
$check('Ringkasan 7 hari terakhir = dashboard', fn () =>
    $last7['revenue'] === $dashboard['period']['revenue']
    && $last7['transactions'] === $dashboard['period']['paid_transactions']
    && $last7['vehicles_in'] === $dashboard['period']['vehicles_in']
    && $last7['vehicles_out'] === $dashboard['period']['vehicles_out']
    && $last7['average_fee'] === $dashboard['period']['average_fee']);

// ---------- Pembuatan CSV ----------
$check('CSV ringkasan memuat baris TOTAL yang sama dengan ringkasan', function () use ($reports, $monthly) {
    $handle = fopen('php://memory', 'w+');
    $reports->writeSummaryCsv($handle, $monthly);
    rewind($handle);
    $found = false;

    while (($row = fgetcsv($handle, 0, ';', '"', '')) !== false) {
        if (($row[0] ?? null) === 'TOTAL') {
            $found = (int) $row[1] === $monthly['summary']['vehicles_in']
                && (int) $row[2] === $monthly['summary']['vehicles_out']
                && (int) $row[3] === $monthly['summary']['transactions']
                && (int) $row[4] === $monthly['summary']['revenue'];
        }
    }

    fclose($handle);

    return $found ?: 'baris TOTAL tidak ditemukan atau tidak cocok';
});
$check('CSV rincian: jumlah baris = jumlah pembayaran dan total sama dengan pendapatan', function () use ($reports, $month) {
    $period = $reports->period(['preset' => 'month']);
    $handle = fopen('php://memory', 'w+');
    $written = $reports->writeTransactionsCsv($handle, $period);
    rewind($handle);
    fgetcsv($handle, 0, ';', '"', '');

    $rows = 0;
    $sum = 0;

    while (($row = fgetcsv($handle, 0, ';', '"', '')) !== false) {
        $rows++;
        $sum += (int) $row[10];
    }

    fclose($handle);

    return ($written === $reports->paymentCount($period) && $rows === $written && $sum === $month['revenue'])
        ?: "ditulis={$written} dibaca={$rows} jumlah={$sum} pendapatan={$month['revenue']}";
});

echo PHP_EOL . 'Angka untuk dicocokkan dengan tampilan di browser:' . PHP_EOL;
echo str_pad('Periode', 14) . str_pad('Masuk', 8) . str_pad('Keluar', 8) . str_pad('Transaksi', 11) . str_pad('Pendapatan', 16) . 'Rata-rata' . PHP_EOL;

foreach ($table as [$label, $in, $out, $trx, $revenue, $average]) {
    echo str_pad($label, 14) . str_pad((string) $in, 8) . str_pad((string) $out, 8) . str_pad((string) $trx, 11)
        . str_pad($rupiah($revenue), 16) . $rupiah($average) . PHP_EOL;
}

echo PHP_EOL . 'Selesai.' . PHP_EOL;
