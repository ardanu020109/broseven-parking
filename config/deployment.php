<?php

/*
|--------------------------------------------------------------------------
| Pengaturan deployment
|--------------------------------------------------------------------------
| Semua nilai dibaca lewat config() agar tetap bekerja setelah
| "php artisan config:cache" (env() di luar folder config tidak berfungsi
| ketika konfigurasi di-cache).
*/

return [

    // Alamat IP atau CIDR reverse proxy yang dipercaya, dipisah koma. "*" mempercayai
    // koneksi langsung (gunakan hanya jika aplikasi hanya bisa dijangkau lewat proxy).
    // Kosong = header X-Forwarded-* diabaikan.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Paksa semua URL yang dibuat aplikasi (aset, rute) memakai https.
    'force_https' => (bool) env('FORCE_HTTPS', false),

    // off | report-only | enforce
    'csp_mode' => env('CSP_MODE', 'off'),

    'backup' => [
        'enabled' => (bool) env('BACKUP_ENABLED', false),
        'time' => env('BACKUP_TIME', '02:00'),
        'keep' => (int) env('BACKUP_KEEP', 14),
        'mysqldump' => env('MYSQLDUMP_PATH', 'mysqldump'),
        // Opsi tambahan mysqldump, misalnya "--no-tablespaces" bila pengguna database tidak punya hak PROCESS.
        'mysqldump_args' => env('BACKUP_MYSQLDUMP_ARGS', ''),
    ],
];
