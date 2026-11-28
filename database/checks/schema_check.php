<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

$rejects = function (callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (QueryException $e) {
        return true;
    }
};

echo 'Database: ' . DB::connection()->getDatabaseName()
    . ' | Versi: ' . DB::selectOne('select version() as v')->v . PHP_EOL . PHP_EOL;

// 1. Semua tabel ada
foreach ([
    'users', 'parking_locations', 'parking_rates', 'parking_rate_histories',
    'parking_settings', 'ticket_sequences', 'parking_transactions',
    'parking_payments', 'website_settings', 'activity_logs', 'notifications',
] as $table) {
    $check("Tabel {$table} ada", fn () => Schema::hasTable($table));
}

// 2. Kolom baru di users
$check('Kolom baru di users lengkap', fn () => Schema::hasColumns('users', [
    'phone', 'role', 'status', 'can_view_all_transactions', 'rejection_reason',
    'approved_by', 'approved_at', 'avatar_path', 'last_login_at', 'last_login_ip',
]));

// 3. Data awal dari seeder
$check('Seeder: 4 tarif aktif (Rp5.000)', fn () =>
    DB::table('parking_rates')->where('is_active', true)->where('rate_per_hour', 5000)->count() === 4);
$check('Seeder: format karcis PARK / 5 digit / mulai 1', fn () =>
    DB::table('ticket_sequences')->where('name', 'ticket')->where('prefix', 'PARK')
        ->where('digits', 5)->where('next_number', 1)->exists());
$check('Seeder: ada 1 lokasi parkir', fn () => DB::table('parking_locations')->count() >= 1);

// 4. Constraint (semua dibatalkan dengan rollback)
DB::beginTransaction();

try {
    $now = now();

    $userId = DB::table('users')->insertGetId([
        'name' => 'Tes Karyawan',
        'email' => 'tes-schema@example.test',
        'password' => 'x',
        'role' => 'employee',
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $base = fn (array $o = []) => array_merge([
        'ticket_number' => 'TEST00001',
        'qr_token' => str_repeat('a', 48),
        'employee_id' => $userId,
        'plate_number' => 'DD 1234 AB',
        'plate_number_normalized' => 'DD1234AB',
        'vehicle_type' => 'motor',
        'entry_at' => $now,
        'ticket_status' => 'active',
        'payment_status' => 'unpaid',
        'rate_per_hour' => 5000,
        'minimum_fee' => 5000,
        'grace_period_minutes' => 0,
        'rounding_minutes' => 60,
        'created_at' => $now,
        'updated_at' => $now,
    ], $o);

    $payment = fn (array $o = []) => array_merge([
        'payment_number' => 'TRXTEST01',
        'parking_transaction_id' => $txId ?? 0,
        'employee_id' => $userId,
        'method' => 'cash',
        'amount' => 5000,
        'amount_received' => 10000,
        'change_amount' => 5000,
        'duration_minutes' => 60,
        'paid_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ], $o);

    $txId = DB::table('parking_transactions')->insertGetId($base());

    $check('Kolom virtual active_plate_key terisi (DD1234AB)', fn () =>
        DB::table('parking_transactions')->where('id', $txId)->value('active_plate_key') === 'DD1234AB');

    $check('Nomor karcis duplikat ditolak', fn () => $rejects(fn () =>
        DB::table('parking_transactions')->insert($base(['qr_token' => str_repeat('b', 48)]))));

    $check('QR token duplikat ditolak', fn () => $rejects(fn () =>
        DB::table('parking_transactions')->insert($base(['ticket_number' => 'TEST00002']))));

    $check('Karcis aktif ganda untuk nopol sama ditolak', fn () => $rejects(fn () =>
        DB::table('parking_transactions')->insert($base([
            'ticket_number' => 'TEST00003',
            'qr_token' => str_repeat('c', 48),
        ]))));

    $check('Employee tidak valid ditolak (foreign key)', fn () => $rejects(fn () =>
        DB::table('parking_transactions')->insert($base([
            'ticket_number' => 'TEST00009',
            'qr_token' => str_repeat('z', 48),
            'plate_number_normalized' => 'DD9999ZZ',
            'employee_id' => 999999999,
        ]))));

    DB::table('parking_transactions')->where('id', $txId)->update(['ticket_status' => 'completed']);

    $check('Nopol sama boleh masuk lagi setelah karcis completed', fn () =>
        DB::table('parking_transactions')->insert($base([
            'ticket_number' => 'TEST00003',
            'qr_token' => str_repeat('c', 48),
        ])));

    $check('Pembayaran pertama berhasil', fn () =>
        DB::table('parking_payments')->insert($payment()));

    $check('Pembayaran ganda untuk transaksi sama ditolak', fn () => $rejects(fn () =>
        DB::table('parking_payments')->insert($payment(['payment_number' => 'TRXTEST02']))));

    $check('Transaksi yang sudah dibayar tidak bisa dihapus (restrict)', fn () => $rejects(fn () =>
        DB::table('parking_transactions')->where('id', $txId)->delete()));
} finally {
    DB::rollBack();
}

$check('Rollback bersih: data uji tidak tersisa', fn () =>
    DB::table('users')->where('email', 'tes-schema@example.test')->doesntExist()
    && DB::table('parking_transactions')->where('ticket_number', 'like', 'TEST%')->doesntExist());

echo PHP_EOL . 'Selesai.' . PHP_EOL;
