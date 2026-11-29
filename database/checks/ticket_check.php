<?php

use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\TicketService;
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

$service = app(TicketService::class);
$format = $service->format();

echo 'Pengecekan sistem karcis (database development)' . PHP_EOL;
echo "Format saat ini : {$format['prefix']} / {$format['digits']} digit / nomor berikutnya {$format['next_number']}" . PHP_EOL;
echo "Contoh nomor    : " . implode(', ', $format['examples']) . PHP_EOL . PHP_EOL;

$before = TicketSequence::query()->where('name', 'ticket')->value('next_number');
$numbers = [];
$tokens = [];

DB::beginTransaction();

try {
    $employee = User::factory()->employee()->create();

    for ($i = 0; $i < 5; $i++) {
        $number = $service->nextTicketNumber();
        $token = $service->generateQrToken();

        ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => $token,
            'employee_id' => $employee->id,
            'plate_number' => 'CHK ' . (1000 + $i),
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'rate_per_hour' => 5000,
        ]);

        $numbers[] = $number;
        $tokens[] = $token;
    }

    $check('Nomor pertama sesuai contoh di format', fn () => $numbers[0] === $format['next_ticket_number']);
    $check('5 nomor karcis unik', fn () => count(array_unique($numbers)) === 5);
    $check('Penghitung maju tepat 5 di dalam transaksi', fn () =>
        TicketSequence::query()->where('name', 'ticket')->value('next_number') === $before + 5);
    $check('5 token unik dan berformat 48 karakter heksadesimal', fn () =>
        count(array_unique($tokens)) === 5
        && collect($tokens)->every(fn ($t) => preg_match(TicketService::TOKEN_PATTERN, $t) === 1));
    $check('Isi QR dapat dibaca kembali menjadi token yang sama', fn () =>
        $service->extractToken($service->qrPayload($tokens[0])) === $tokens[0]);
    $check('Karcis duplikat ditolak database (unique)', function () use ($numbers, $employee, $service) {
        try {
            ParkingTransaction::create([
                'ticket_number' => $numbers[0],
                'qr_token' => $service->generateQrToken(),
                'employee_id' => $employee->id,
                'plate_number' => 'CHK 9999',
                'vehicle_type' => 'motor',
                'entry_at' => now(),
                'rate_per_hour' => 5000,
            ]);
        } catch (Illuminate\Database\QueryException) {
            return true;
        }

        return 'nomor ganda berhasil disimpan';
    });
} finally {
    DB::rollBack();
}

$check('Setelah rollback, penghitung kembali seperti semula', fn () =>
    TicketSequence::query()->where('name', 'ticket')->value('next_number') === $before);
$check('Setelah rollback, tidak ada karcis uji tersisa', fn () =>
    ParkingTransaction::query()->where('plate_number', 'like', 'CHK %')->doesntExist());

$duplicates = DB::table('parking_transactions')
    ->select('ticket_number')->groupBy('ticket_number')->havingRaw('COUNT(*) > 1')->count();
$check('Tidak ada nomor karcis ganda di seluruh data', fn () => $duplicates === 0 ?: "{$duplicates} nomor ganda");

$oldTokens = DB::table('parking_transactions')->whereRaw("qr_token NOT REGEXP '^[a-f0-9]{48}$'")->count();
$check('Semua token QR berformat baru', fn () => $oldTokens === 0
    ?: "{$oldTokens} karcis memiliki token format lama (data demo lama). Jalankan DemoDataCleanSeeder lalu DemoDataSeeder");

echo PHP_EOL . 'Selesai.' . PHP_EOL;
