<?php

require __DIR__ . '/../vendor/autoload.php';

// Pengaman: RefreshDatabase menghapus seluruh tabel. Hentikan jika
// database yang dipakai BUKAN database khusus testing.
$database = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE');

if ($database !== 'broseven_parking_test') {
    fwrite(STDERR, "DIHENTIKAN: test harus memakai database 'broseven_parking_test' (terbaca: '{$database}').\n");
    exit(1);
}
