<?php

use Illuminate\Support\Facades\DB;

$scripts = [
    'dashboard_check',
    'employee_dashboard_check',
    'ticket_check',
    'checkin_check',
    'rates_check',
    'payment_check',
    'print_check',
    'history_check',
    'users_check',
    'website_check',
    'report_check',
];

/** Setiap skrip dijalankan di lingkup variabel sendiri agar tidak saling menimpa. */
$run = function (string $path): string {
    ob_start();

    try {
        require $path;
    } catch (Throwable $e) {
        echo '[FAIL] Skrip berhenti karena error -> ' . $e->getMessage() . PHP_EOL;
    }

    return (string) ob_get_clean();
};

$total = ['pass' => 0, 'fail' => 0, 'skip' => 0];

echo 'Menjalankan seluruh skrip pengecekan data' . PHP_EOL . PHP_EOL;

foreach ($scripts as $name) {
    $path = base_path("database/checks/{$name}.php");

    if (! is_file($path)) {
        echo str_pad($name, 28) . '[FAIL] berkas tidak ditemukan' . PHP_EOL;
        $total['fail']++;

        continue;
    }

    $output = $run($path);

    // Pengaman: transaksi yang tertinggal (seharusnya tidak pernah terjadi) dibatalkan.
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $pass = preg_match_all('/^\[PASS\]/m', $output);
    $fail = preg_match_all('/^\[FAIL\]/m', $output);
    $skip = preg_match_all('/^\[SKIP\]/m', $output);

    $total['pass'] += $pass;
    $total['fail'] += $fail;
    $total['skip'] += $skip;

    echo str_pad($name, 28) . sprintf('PASS %-4d FAIL %-3d SKIP %d', $pass, $fail, $skip) . PHP_EOL;

    foreach (explode("\n", $output) as $text) {
        if (str_starts_with($text, '[FAIL]')) {
            echo '    ' . $text . PHP_EOL;
        }
    }
}

echo PHP_EOL . sprintf('TOTAL: %d lolos, %d gagal, %d dilewati.', $total['pass'], $total['fail'], $total['skip']) . PHP_EOL;
echo $total['fail'] === 0 ? 'SEMUA PENGECEKAN LOLOS.' : 'ADA PENGECEKAN YANG GAGAL.';
echo PHP_EOL;
