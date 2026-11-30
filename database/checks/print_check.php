<?php

use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\ParkingFeeService;
use App\Services\ParkingService;
use App\Services\PaymentService;
use App\Services\PrintService;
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

$prints = app(PrintService::class);

echo 'Pengecekan cetak karcis dan struk (database development)' . PHP_EOL;
echo 'Lebar kertas bawaan: ' . $prints->paperWidth() . ' mm' . PHP_EOL . PHP_EOL;

$check('Lebar kertas bawaan valid (58 atau 80)', fn () => in_array($prints->paperWidth(), PrintService::PAPER_WIDTHS, true));

if (! ParkingRate::currentFor('motor')) {
    echo '[SKIP] Tarif motor belum ada, pengujian pencatatan cetak dilewati.' . PHP_EOL;
} else {
    DB::beginTransaction();

    try {
        $employee = User::query()->employees()->active()->orderBy('id')->first() ?? User::factory()->employee()->create();
        $ticket = app(ParkingService::class)->checkIn($employee, 'zz 9400 pp', 'motor', 'Uji Tahap 14');
        $fee = app(ParkingFeeService::class)->forTransaction($ticket, now());
        $payment = app(PaymentService::class)->pay($employee, $ticket->id, 'cash', $fee['total_fee'], $fee['total_fee']);

        $check('Cetak karcis pertama = ke-1', fn () => $prints->record($employee, 'ticket', $ticket, '58')['copy'] === 1);
        $check('Cetak karcis kedua = ke-2 (cetak ulang)', fn () => $prints->record($employee, 'ticket', $ticket, '80')['copy'] === 2);
        $check('Jumlah cetak karcis = 2', fn () => $prints->count('ticket', $ticket) === 2);
        $check('Cetak struk dihitung terpisah (ke-1)', fn () => $prints->record($employee, 'receipt', $payment, '58')['copy'] === 1);
        $check('Jumlah cetak struk = 1', fn () => $prints->count('receipt', $payment) === 1);
    } finally {
        DB::rollBack();
    }
}

$check('Setelah rollback, tidak ada data uji tersisa', fn () =>
    ParkingTransaction::query()->where('vehicle_note', 'Uji Tahap 14')->doesntExist());

$one = fn (string $sql) => (int) (DB::selectOne($sql)->n ?? 0);

$check('Semua log cetak karcis menunjuk karcis yang ada', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM activity_logs a WHERE a.action = 'ticket.printed'
        AND NOT EXISTS (SELECT 1 FROM parking_transactions t WHERE t.id = a.subject_id)");

    return $n === 0 ?: "{$n} log cetak karcis tanpa karcis";
});
$check('Semua log cetak struk menunjuk pembayaran yang ada', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM activity_logs a WHERE a.action = 'receipt.printed'
        AND NOT EXISTS (SELECT 1 FROM parking_payments p WHERE p.id = a.subject_id)");

    return $n === 0 ?: "{$n} log cetak struk tanpa pembayaran";
});

echo PHP_EOL . 'Selesai.' . PHP_EOL;
