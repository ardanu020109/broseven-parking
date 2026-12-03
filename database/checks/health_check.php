<?php

use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

$counts = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0];

$line = function (string $level, string $name, string $note = '') use (&$counts) {
    $counts[$level]++;
    echo "[{$level}] {$name}" . ($note !== '' ? " -> {$note}" : '') . PHP_EOL;
};

/** $fn mengembalikan true (lolos) atau string berisi alasan. Hasil tidak lolos dilaporkan sebagai $failAs. */
$check = function (string $name, callable $fn, string $failAs = 'FAIL') use ($line) {
    try {
        $result = $fn();

        $result === true ? $line('PASS', $name) : $line($failAs, $name, is_string($result) ? $result : '');
    } catch (Throwable $e) {
        $line($failAs, $name, $e->getMessage());
    }
};

echo 'Pemeriksaan kesehatan sistem BroSeven! Parking' . PHP_EOL . PHP_EOL;

// ---------- Lingkungan ----------
$check('PHP 8.3 atau lebih baru', fn () => PHP_VERSION_ID >= 80300 ?: 'versi ' . PHP_VERSION);

foreach (['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'gd', 'bcmath', 'ctype', 'tokenizer', 'xml', 'curl', 'zip'] as $extension) {
    $check("Ekstensi PHP {$extension}", fn () => extension_loaded($extension) ?: 'belum aktif');
}

$check('Koneksi database dan versi (MySQL 8+ atau MariaDB 10.5+)', function () {
    $version = (string) DB::selectOne('select version() as v')->v;
    preg_match('/^(\d+)\.(\d+)/', $version, $m);
    $major = (int) ($m[1] ?? 0);
    $minor = (int) ($m[2] ?? 0);
    $ok = stripos($version, 'mariadb') !== false ? ($major > 10 || ($major === 10 && $minor >= 5)) : $major >= 8;

    return $ok ?: "versi {$version} terlalu lama (kolom virtual dan JSON dibutuhkan)";
});

// ---------- Konfigurasi ----------
$check('APP_KEY terisi', fn () => config('app.key') ? true : 'jalankan php artisan key:generate');
$check('Zona waktu Asia/Makassar', fn () => config('app.timezone') === 'Asia/Makassar' ?: 'zona waktu: ' . config('app.timezone'), 'WARN');
$check('Bahasa aplikasi Indonesia', fn () => config('app.locale') === 'id' ?: 'locale: ' . config('app.locale'), 'WARN');

// ---------- Skema ----------
$check('Semua migration sudah dijalankan', function () {
    $files = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
    $ran = DB::table('migrations')->pluck('migration')->all();
    $pending = array_values(array_diff($files, $ran));

    return $pending === [] ?: count($pending) . ' belum dijalankan: ' . implode(', ', array_slice($pending, 0, 3));
});

foreach ([
    'users', 'sessions', 'cache', 'jobs', 'notifications', 'parking_locations', 'parking_rates', 'parking_rate_histories',
    'parking_settings', 'ticket_sequences', 'parking_transactions', 'parking_payments', 'website_settings', 'activity_logs',
] as $table) {
    $check("Tabel {$table}", fn () => Schema::hasTable($table) ?: 'tidak ada');
}

$check('Kolom must_change_password ada di users', fn () => Schema::hasColumn('users', 'must_change_password') ?: 'jalankan php artisan migrate');

// ---------- Penyimpanan ----------
foreach (['storage/logs', 'storage/framework', 'bootstrap/cache'] as $path) {
    $check("Folder {$path} dapat ditulisi", fn () => is_writable(base_path($path)) ?: 'tidak dapat ditulisi');
}

$check('Penyimpanan publik dapat menulis dan menghapus berkas', function () {
    Storage::disk('public')->put('.healthcheck', 'ok');
    $ok = Storage::disk('public')->get('.healthcheck') === 'ok';
    Storage::disk('public')->delete('.healthcheck');

    return $ok ?: 'gagal membaca kembali berkas uji';
});
$check('Tautan public/storage ada (foto profil dan logo)', fn () => is_dir(public_path('storage')) ?: 'jalankan php artisan storage:link', 'WARN');

// ---------- Data awal ----------
$check('Ada lokasi parkir aktif', fn () => ParkingLocation::default() !== null ?: 'jalankan db:seed --class=ParkingDefaultsSeeder');
$check('Minimal satu jenis kendaraan sudah punya tarif berlaku', fn () =>
    collect(array_keys(ParkingRate::VEHICLE_TYPES))->contains(fn ($type) => ParkingRate::currentFor($type) !== null) ?: 'belum ada tarif', 'WARN');
$check('Ada super admin aktif', fn () => User::query()->superAdmins()->active()->exists() ?: 'jalankan db:seed --class=SuperAdminSeeder');

// ---------- Kebersihan menjelang produksi ----------
$check('APP_DEBUG nonaktif', fn () => config('app.debug') === false ?: 'APP_DEBUG masih true (wajar saat development)', 'WARN');
$check('APP_ENV bukan local', fn () => config('app.env') !== 'local' ?: 'APP_ENV masih local (wajar saat development)', 'WARN');
$check('Build frontend produksi ada', fn () => is_file(public_path('build/manifest.json')) ?: 'belum ada (jalankan npm run build saat deployment)', 'WARN');
$check('Tidak ada data demo', fn () => User::query()->where('email', 'like', 'demo.%@broseven.test')->doesntExist() ?: 'data demo masih ada (hapus dengan DemoDataCleanSeeder)', 'WARN');
$check('Tidak ada data uji volume', fn () => ! DB::table('parking_transactions')->where('ticket_number', 'like', 'PERF%')->exists() ?: 'data uji volume masih ada (hapus dengan volume_seed.php mode clean)', 'WARN');
$check('Password super admin bukan password bawaan pengembangan', function () {
    foreach (User::query()->superAdmins()->get() as $admin) {
        if (Hash::check('BroSeven@2026', $admin->password)) {
            return "akun {$admin->email} masih memakai password bawaan pengembangan";
        }
    }

    return true;
}, 'WARN');
$check('Email super admin bukan email bawaan pengembangan', fn () =>
    User::query()->where('email', 'admin@broseven.test')->doesntExist() ?: 'akun admin@broseven.test masih ada', 'WARN');

echo PHP_EOL . sprintf('Ringkasan: %d lolos, %d peringatan, %d gagal.', $counts['PASS'], $counts['WARN'], $counts['FAIL']) . PHP_EOL;
echo $counts['FAIL'] === 0
    ? ($counts['WARN'] === 0 ? 'SISTEM SEHAT.' : 'Tidak ada yang gagal. Periksa peringatan sebelum produksi.')
    : 'ADA YANG GAGAL. Perbaiki baris [FAIL] di atas.';
echo PHP_EOL;
