<?php

/*
|--------------------------------------------------------------------------
| Pekerja untuk CheckInConcurrencyTest. JANGAN dijalankan manual.
|--------------------------------------------------------------------------
| Argumen: <waktu-mulai> <id-karyawan> <daftar-nopol-dipisah-koma>
*/

use App\Models\User;
use App\Services\ParkingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

ini_set('display_errors', 'stderr');

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $employeeId, $plates] = array_pad($argv, 4, null);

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

$employee = User::query()->findOrFail((int) $employeeId);
$service = app(ParkingService::class);
$results = [];

foreach (explode(',', (string) $plates) as $plate) {
    try {
        $ticket = $service->checkIn($employee, $plate, 'motor', null);

        $results[] = ['plate' => $plate, 'result' => 'ok', 'ticket' => $ticket->ticket_number];
    } catch (ValidationException $e) {
        $results[] = [
            'plate' => $plate,
            'result' => isset($e->errors()['plate_number']) ? 'duplicate' : 'invalid',
            'detail' => json_encode($e->errors()),
        ];
    } catch (Throwable $e) {
        $results[] = ['plate' => $plate, 'result' => 'error', 'detail' => get_class($e) . ': ' . $e->getMessage()];
    }
}

echo json_encode($results), PHP_EOL;
