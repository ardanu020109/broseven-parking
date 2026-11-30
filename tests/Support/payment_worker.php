<?php

/*
|--------------------------------------------------------------------------
| Pekerja untuk PaymentConcurrencyTest. JANGAN dijalankan manual.
|--------------------------------------------------------------------------
| Argumen: <waktu-mulai> <id-karyawan> <daftar-id-karcis-dipisah-koma> <total>
*/

use App\Exceptions\PaymentException;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

ini_set('display_errors', 'stderr');

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $employeeId, $ticketIds, $amount] = array_pad($argv, 5, null);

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
$service = app(PaymentService::class);
$results = [];

foreach (explode(',', (string) $ticketIds) as $id) {
    $id = (int) $id;

    try {
        $payment = $service->pay($employee, $id, 'qris', (int) $amount);

        $results[] = ['ticket' => $id, 'result' => 'ok', 'payment' => $payment->payment_number];
    } catch (PaymentException $e) {
        $results[] = ['ticket' => $id, 'result' => $e->errorCode(), 'detail' => $e->getMessage()];
    } catch (ValidationException $e) {
        $results[] = ['ticket' => $id, 'result' => 'invalid', 'detail' => json_encode($e->errors())];
    } catch (Throwable $e) {
        $results[] = ['ticket' => $id, 'result' => 'error', 'detail' => get_class($e) . ': ' . $e->getMessage()];
    }
}

echo json_encode($results), PHP_EOL;
