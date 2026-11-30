<?php

use App\Exceptions\PaymentException;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingFeeService;
use App\Services\ParkingService;
use App\Services\PaymentService;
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

$parking = app(ParkingService::class);
$payments = app(PaymentService::class);
$fees = app(ParkingFeeService::class);
$nextPayment = fn () => (int) TicketSequence::query()->where('name', 'payment')->value('next_number');
$before = $nextPayment();

echo 'Pengecekan pembayaran dan kendaraan keluar (database development)' . PHP_EOL;
echo "Nomor transaksi berikutnya: {$before}" . PHP_EOL . PHP_EOL;

// ---------- Alur pembayaran (dibatalkan dengan rollback) ----------
if (! ParkingRate::currentFor('motor')) {
    echo '[SKIP] Tarif motor belum ada, pengujian alur pembayaran dilewati.' . PHP_EOL;
} else {
    DB::beginTransaction();

    try {
        $employee = User::query()->employees()->active()->orderBy('id')->first() ?? User::factory()->employee()->create();
        $ticket = $parking->checkIn($employee, 'zz 9300 pp', 'motor', 'Uji Tahap 13');
        $quote = $fees->forTransaction($ticket, now());

        $payment = $payments->pay($employee, $ticket->id, 'cash', $quote['total_fee'], $quote['total_fee'] + 5000)->fresh();
        $ticket = $ticket->fresh();

        $check('Pembayaran tersimpan dengan nomor transaksi', fn () => str_starts_with($payment->payment_number, 'TRX'));
        $check('Total = hitungan ParkingFeeService', fn () => $payment->amount === $quote['total_fee']);
        $check('Tunai: kembalian = uang diterima - total', fn () =>
            $payment->amount_received === $quote['total_fee'] + 5000 && $payment->change_amount === 5000);
        $check('Karcis menjadi completed dan paid', fn () =>
            $ticket->ticket_status === 'completed' && $ticket->payment_status === 'paid');
        $check('exit_at = paid_at dan total_fee = amount', fn () =>
            $ticket->exit_at->equalTo($payment->paid_at) && $ticket->total_fee === $payment->amount);
        $check('Penghitung nomor transaksi maju 1', fn () => $nextPayment() === $before + 1);

        $check('Pembayaran kedua untuk karcis yang sama ditolak', function () use ($payments, $employee, $ticket, $quote) {
            try {
                $payments->pay($employee, $ticket->id, 'cash', $quote['total_fee'], $quote['total_fee']);
            } catch (PaymentException $e) {
                return $e->errorCode() === 'already_used' ?: "kode {$e->errorCode()}";
            }

            return 'pembayaran ganda berhasil';
        });
        $check('Penolakan tidak memakai nomor transaksi', fn () => $nextPayment() === $before + 1);

        $again = $parking->checkIn($employee, 'ZZ-9300-PP', 'motor');
        $check('Nopol yang sama boleh masuk lagi setelah keluar', fn () => $again->id !== $ticket->id && $again->isActive());
    } finally {
        DB::rollBack();
    }
}

$check('Setelah rollback, penghitung kembali seperti semula', fn () => $nextPayment() === $before);
$check('Setelah rollback, tidak ada data uji tersisa', fn () =>
    ParkingTransaction::query()->where('vehicle_note', 'Uji Tahap 13')->doesntExist());

// ---------- Konsistensi seluruh data ----------
$one = fn (string $sql) => (int) (DB::selectOne($sql)->n ?? 0);

$check('Setiap karcis completed memiliki tepat satu pembayaran', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM parking_transactions t
        WHERE t.ticket_status = 'completed'
        AND (SELECT COUNT(*) FROM parking_payments p WHERE p.parking_transaction_id = t.id) <> 1");

    return $n === 0 ?: "{$n} karcis completed tanpa pembayaran tunggal";
});
$check('Tidak ada karcis aktif yang sudah punya pembayaran', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM parking_transactions t JOIN parking_payments p ON p.parking_transaction_id = t.id
        WHERE t.ticket_status <> 'completed'");

    return $n === 0 ?: "{$n} karcis non-completed berpembayaran";
});
$check('Status pembayaran karcis completed = paid', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM parking_transactions WHERE ticket_status = 'completed' AND payment_status <> 'paid'");

    return $n === 0 ?: "{$n} karcis completed belum paid";
});
$check('Jumlah pembayaran = total_fee karcis', function () use ($one) {
    $n = $one('SELECT COUNT(*) n FROM parking_transactions t JOIN parking_payments p ON p.parking_transaction_id = t.id
        WHERE p.amount <> t.total_fee');

    return $n === 0 ?: "{$n} pembayaran tidak sama dengan total_fee";
});
$check('Durasi pembayaran = durasi karcis', function () use ($one) {
    $n = $one('SELECT COUNT(*) n FROM parking_transactions t JOIN parking_payments p ON p.parking_transaction_id = t.id
        WHERE p.duration_minutes <> t.duration_minutes');

    return $n === 0 ?: "{$n} pembayaran berbeda durasi";
});
$check('paid_at = exit_at', function () use ($one) {
    $n = $one('SELECT COUNT(*) n FROM parking_transactions t JOIN parking_payments p ON p.parking_transaction_id = t.id
        WHERE p.paid_at <> t.exit_at');

    return $n === 0 ?: "{$n} pembayaran berbeda waktu dengan exit_at";
});
$check('Tunai: kembalian = uang diterima - jumlah', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM parking_payments WHERE method = 'cash' AND amount_received IS NOT NULL
        AND change_amount <> amount_received - amount");

    return $n === 0 ?: "{$n} pembayaran tunai salah kembalian";
});
$check('Non-tunai tidak memiliki uang diterima', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM parking_payments WHERE method <> 'cash' AND amount_received IS NOT NULL");

    return $n === 0 ?: "{$n} pembayaran non-tunai memiliki uang diterima";
});
$check('Nomor transaksi unik', function () use ($one) {
    $n = $one('SELECT COUNT(*) n FROM (SELECT payment_number FROM parking_payments GROUP BY payment_number HAVING COUNT(*) > 1) d');

    return $n === 0 ?: "{$n} nomor transaksi ganda";
});

// Jumlah setiap pembayaran harus sama dengan hitungan ulang dari snapshot tarif.
$mismatch = [];

DB::table('parking_payments as p')
    ->join('parking_transactions as t', 't.id', '=', 'p.parking_transaction_id')
    ->select('p.payment_number', 'p.amount', 'p.duration_minutes', 't.rate_per_hour', 't.minimum_fee', 't.grace_period_minutes', 't.rounding_minutes')
    ->orderBy('p.id')
    ->chunk(500, function ($rows) use ($fees, &$mismatch) {
        foreach ($rows as $row) {
            $expected = $fees->forDuration(
                (int) $row->rate_per_hour, (int) $row->minimum_fee, (int) $row->grace_period_minutes,
                (int) ($row->rounding_minutes ?: 60), (int) $row->duration_minutes
            )['total_fee'];

            if ($expected !== (int) $row->amount) {
                $mismatch[] = "{$row->payment_number}: tersimpan={$row->amount} hitung-ulang={$expected}";
            }
        }
    });

$check('Jumlah semua pembayaran cocok dengan hitung ulang dari snapshot', fn () =>
    $mismatch === [] ?: count($mismatch) . ' selisih, contoh: ' . implode('; ', array_slice($mismatch, 0, 3)));

echo PHP_EOL . 'Selesai.' . PHP_EOL;
