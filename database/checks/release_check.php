<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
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

$url = (string) config('app.url');
$https = str_starts_with($url, 'https://');

echo 'Pemeriksaan kesiapan rilis produksi BroSeven! Parking' . PHP_EOL;
echo "APP_URL: {$url}" . PHP_EOL . PHP_EOL;

// ---------- Konfigurasi ----------
$check('APP_ENV = production', fn () => config('app.env') === 'production' ?: 'APP_ENV: ' . config('app.env'));
$check('APP_DEBUG nonaktif', fn () => config('app.debug') === false ?: 'APP_DEBUG masih true (galat dapat membocorkan data)');
$check('Zona waktu Asia/Makassar', fn () => config('app.timezone') === 'Asia/Makassar' ?: 'zona waktu: ' . config('app.timezone'));
$check('Konfigurasi di-cache (php artisan optimize)', fn () => app()->configurationIsCached() ?: 'jalankan php artisan optimize');
$check('Rute di-cache', fn () => app()->routesAreCached() ?: 'jalankan php artisan optimize');
$check('APP_URL memakai https', fn () => $https ?: 'masih http. Kamera pemindai hanya bekerja di localhost atau https (lihat docs/DEPLOYMENT.md)', 'WARN');

// ---------- Sesi dan cookie ----------
$check('Sesi disimpan di database', fn () => config('session.driver') === 'database' ?: 'driver: ' . config('session.driver'), 'WARN');
$check('Cookie sesi HttpOnly', fn () => config('session.http_only') === true ?: 'SESSION_HTTP_ONLY tidak aktif');
$check('Cookie sesi SameSite lax atau strict', fn () => in_array(strtolower((string) config('session.same_site')), ['lax', 'strict'], true) ?: 'SameSite: ' . config('session.same_site'));
$check('Cookie sesi bertanda Secure (wajib bila https)', fn () => (! $https || config('session.secure') === true) ?: 'SESSION_SECURE_COOKIE harus true karena APP_URL memakai https');
$check('Pengaturan HTTPS: FORCE_HTTPS atau proxy tepercaya (bila di belakang proxy)', fn () =>
    (! $https || config('deployment.force_https') || config('deployment.trusted_proxies')) ?: 'APP_URL https tetapi FORCE_HTTPS dan TRUSTED_PROXIES kosong. Abaikan bila server web langsung melayani https', 'WARN');
$check('Content-Security-Policy aktif', fn () => config('deployment.csp_mode') !== 'off' ?: 'CSP_MODE=off. Terapkan bertahap (report-only lalu enforce)', 'WARN');

// ---------- Log ----------
$check('Log harian dengan rotasi', fn () => in_array('daily', (array) config('logging.channels.stack.channels'), true) ?: 'set LOG_STACK=daily', 'WARN');
$check('Tingkat log bukan debug', fn () => config('logging.channels.daily.level') !== 'debug' ?: 'LOG_LEVEL=debug memenuhi disk dan mencatat data berlebih', 'WARN');

// ---------- Database ----------
$check('Pengguna database bukan root dan memakai password', function () {
    $connection = config('database.connections.' . config('database.default'));

    if (($connection['password'] ?? '') === '') {
        return 'DB_PASSWORD kosong';
    }

    return ($connection['username'] ?? '') !== 'root' ?: 'DB_USERNAME=root. Buat pengguna khusus dengan hak hanya pada database ini';
});

// ---------- Frontend ----------
$check('Server pengembangan Vite tidak aktif (tidak ada public/hot)', fn () => ! is_file(public_path('hot')) ?: 'public\hot ada. Hentikan npm run dev dan hapus berkasnya');
$check('Build frontend lengkap (manifest dan semua berkasnya ada)', function () {
    $file = public_path('build/manifest.json');

    if (! is_file($file)) {
        return 'public\build\manifest.json belum ada. Jalankan npm run build';
    }

    $manifest = json_decode((string) file_get_contents($file), true);

    if (! is_array($manifest) || $manifest === []) {
        return 'manifest.json kosong atau rusak';
    }

    foreach ($manifest as $entry) {
        foreach (array_merge([$entry['file'] ?? null], $entry['css'] ?? [], $entry['assets'] ?? []) as $asset) {
            if ($asset && ! is_file(public_path('build/' . $asset))) {
                return "berkas hilang: {$asset}";
            }
        }
    }

    return true;
});
$check('Modul WASM pemindai QR ikut build (tidak bergantung CDN)', fn () => glob(public_path('build/assets/*.wasm')) !== [] ?: 'tidak ada berkas .wasm di public\build\assets. Ulangi langkah Hosting lokal WASM lalu npm run build', 'WARN');
$check('Halaman /design sudah dihapus', fn () => ! is_file(resource_path('js/pages/public/DesignSystemPage.vue')) ?: 'DesignSystemPage.vue masih ada');
$check('Tautan public/storage ada', fn () => is_dir(public_path('storage')) ?: 'jalankan php artisan storage:link');

// ---------- Data ----------
$check('Ada super admin aktif', fn () => User::query()->superAdmins()->active()->exists() ?: 'jalankan php artisan broseven:create-admin');
$check('Tidak ada akun yang memakai password bawaan pengembangan', function () {
    foreach (User::query()->where('status', 'active')->get() as $user) {
        foreach (['BroSeven@2026', 'Demo12345', 'Rahasia123', 'password'] as $default) {
            if (Hash::check($default, $user->password)) {
                return "akun {$user->email} masih memakai password bawaan";
            }
        }
    }

    return true;
});
$check('Akun pengembangan admin@broseven.test tidak aktif', fn () =>
    User::query()->where('email', 'admin@broseven.test')->where('status', 'active')->doesntExist() ?: 'masih aktif');
$check('Tidak ada data demo', fn () => User::query()->where('email', 'like', 'demo.%@broseven.test')->doesntExist() ?: 'akun demo masih ada');
$check('Tidak ada data uji volume', fn () => ! DB::table('parking_transactions')->where('ticket_number', 'like', 'PERF%')->exists() ?: 'data uji PERF masih ada');

// ---------- Pencadangan ----------
$check('Pencadangan terjadwal aktif', fn () => config('deployment.backup.enabled') === true ?: 'BACKUP_ENABLED=false', 'WARN');
$check('mysqldump dapat dijalankan', function () {
    $result = Process::timeout(15)->run([(string) config('deployment.backup.mysqldump'), '--version']);

    return $result->successful() ?: 'tidak ditemukan. Isi MYSQLDUMP_PATH dengan jalur lengkap';
}, 'WARN');
$check('Ada cadangan dalam 36 jam terakhir', function () {
    $latest = collect(Storage::disk('local')->files('backups'))
        ->filter(fn ($file) => preg_match('#broseven-(\d{8}-\d{6})\.sql\.gz$#', $file) === 1)
        ->sort()
        ->last();

    if (! $latest) {
        return 'belum ada cadangan. Jalankan php artisan broseven:backup';
    }

    preg_match('#broseven-(\d{8}-\d{6})#', $latest, $match);
    $hours = (int) Carbon::createFromFormat('Ymd-His', $match[1])->diffInHours(now());

    return $hours <= 36 ?: "cadangan terakhir {$hours} jam lalu";
}, 'WARN');

echo PHP_EOL . sprintf('Ringkasan: %d lolos, %d peringatan, %d gagal.', $counts['PASS'], $counts['WARN'], $counts['FAIL']) . PHP_EOL;
echo $counts['FAIL'] === 0
    ? ($counts['WARN'] === 0 ? 'SIAP RILIS.' : 'Tidak ada yang gagal. Catat alasan setiap peringatan sebelum rilis.')
    : 'BELUM SIAP RILIS. Perbaiki baris [FAIL] di atas.';
echo PHP_EOL;
