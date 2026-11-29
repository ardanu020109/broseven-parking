<?php

/*
|--------------------------------------------------------------------------
| Pekerja untuk TicketConcurrencyTest. JANGAN dijalankan manual.
|--------------------------------------------------------------------------
| Argumen: <waktu-mulai> <jumlah-karcis> <id-karyawan> <label>
*/

use App\Models\ParkingTransaction;
use App\Services\TicketService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $count, $employeeId, $label] = array_pad($argv, 5, null);

// Pengaman: hanya boleh berjalan di database khusus testing.
$database = DB::connection()->getDatabaseName();

if (! str_ends_with((string) $database, '_test')) {
    fwrite(STDERR, "Pekerja ditolak: database '{$database}' bukan database testing.\n");
    exit(2);
}

// Semua pekerja menunggu sampai waktu yang sama supaya benar-benar serentak.
while (microtime(true) < (float) $startAt) {
    usleep(500);
}

$service = app(TicketService::class);
$numbers = [];

for ($i = 0; $i < (int) $count; $i++) {
    // Nomor diambil dan karcis disimpan di transaksi yang sama (pola yang dipakai aplikasi).
    $numbers[] = DB::transaction(function () use ($service, $employeeId, $label, $i) {
        $number = $service->nextTicketNumber();

        ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => $service->generateQrToken(),
            'employee_id' => (int) $employeeId,
            'plate_number' => sprintf('W%sX%03d', $label, $i),
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'rate_per_hour' => 5000,
        ]);

        return $number;
    }, 5);
}

echo json_encode($numbers), PHP_EOL;
