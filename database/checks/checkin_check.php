<?php

use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\TicketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
$before = (int) TicketSequence::query()->where('name', 'ticket')->value('next_number');
$rate = ParkingRate::currentFor('motor');

echo 'Pengecekan kendaraan masuk (database development)' . PHP_EOL;
echo 'Tarif motor aktif : ' . ($rate ? 'Rp' . number_format($rate->rate_per_hour, 0, ',', '.') . '/jam' : 'BELUM ADA') . PHP_EOL;
echo "Nomor berikutnya  : {$before}" . PHP_EOL . PHP_EOL;

$check('Tarif motor aktif tersedia', fn () => $rate !== null ?: 'Jalankan: php artisan db:seed --class=ParkingDefaultsSeeder');
$check('Lokasi parkir default tersedia', fn () => ParkingLocation::default() !== null);

if ($rate) {
    DB::beginTransaction();

    try {
        $employee = User::query()->employees()->active()->orderBy('id')->first()
            ?? User::factory()->employee()->create();

        $ticket = $parking->checkIn($employee, 'zz  9001   qq', 'motor', 'Uji Tahap 11')->fresh();

        $check('Karcis diterbitkan: aktif dan belum dibayar', fn () =>
            $ticket->ticket_status === 'active' && $ticket->payment_status === 'unpaid');
        $check('Nomor polisi dirapikan dan dinormalisasi', fn () =>
            $ticket->plate_number === 'ZZ 9001 QQ' && $ticket->plate_number_normalized === 'ZZ9001QQ');
        $check('Karyawan = akun yang menerbitkan', fn () => $ticket->employee_id === $employee->id);
        $check('Waktu masuk diambil dari server (selisih < 5 detik)', fn () =>
            abs(now()->getTimestamp() - $ticket->entry_at->getTimestamp()) < 5);
        $check('Snapshot tarif sama dengan tarif aktif', fn () =>
            $ticket->rate_per_hour === $rate->rate_per_hour
            && $ticket->minimum_fee === $rate->minimum_fee
            && $ticket->grace_period_minutes === $rate->grace_period_minutes
            && $ticket->rounding_minutes === $rate->rounding_minutes
            && $ticket->parking_rate_id === $rate->id);
        $check('Token QR berformat 48 karakter heksadesimal', fn () =>
            preg_match(TicketService::TOKEN_PATTERN, $ticket->qr_token) === 1);
        $check('Nomor karcis mengikuti format saat ini', fn () => $ticket->ticket_number === app(TicketService::class)->format()['prefix'] . substr($ticket->ticket_number, strlen(app(TicketService::class)->format()['prefix'])));
        $check('Penghitung maju tepat 1 di dalam transaksi', fn () =>
            (int) TicketSequence::query()->where('name', 'ticket')->value('next_number') === $before + 1);

        $check('Karcis ganda untuk nopol yang sama ditolak', function () use ($parking, $employee) {
            try {
                $parking->checkIn($employee, 'ZZ-9001-QQ', 'mobil');
            } catch (ValidationException $e) {
                return isset($e->errors()['plate_number']) ?: 'error bukan di field plate_number';
            }

            return 'karcis ganda berhasil diterbitkan';
        });
        $check('Penolakan tidak memakai nomor karcis', fn () =>
            (int) TicketSequence::query()->where('name', 'ticket')->value('next_number') === $before + 1);
        $check('Jenis kendaraan tanpa tarif ditolak', function () use ($parking, $employee) {
            $missing = collect(array_keys(ParkingRate::VEHICLE_TYPES))
                ->first(fn ($type) => ParkingRate::currentFor($type) === null);

            if ($missing === null) {
                return true; // semua jenis sudah punya tarif
            }

            try {
                $parking->checkIn($employee, 'ZZ 9002 QQ', $missing);
            } catch (ValidationException $e) {
                return isset($e->errors()['vehicle_type']) ?: 'error bukan di field vehicle_type';
            }

            return "karcis untuk {$missing} berhasil diterbitkan tanpa tarif";
        });
    } finally {
        DB::rollBack();
    }
}

$check('Setelah rollback, penghitung kembali seperti semula', fn () =>
    (int) TicketSequence::query()->where('name', 'ticket')->value('next_number') === $before);
$check('Setelah rollback, tidak ada karcis uji tersisa', fn () =>
    ParkingTransaction::query()->where('vehicle_note', 'Uji Tahap 11')->doesntExist());

// Kondisi seluruh data yang sudah ada.
$activeDuplicates = DB::table('parking_transactions')
    ->where('ticket_status', 'active')
    ->select('plate_number_normalized')
    ->groupBy('plate_number_normalized')
    ->havingRaw('COUNT(*) > 1')
    ->get()
    ->count();
$check('Tidak ada nopol dengan lebih dari satu karcis aktif', fn () =>
    $activeDuplicates === 0 ?: "{$activeDuplicates} nopol punya karcis aktif ganda");

$badNormalization = 0;

DB::table('parking_transactions')->select('plate_number', 'plate_number_normalized')->orderBy('id')
    ->chunk(500, function ($rows) use (&$badNormalization) {
        foreach ($rows as $row) {
            if (ParkingTransaction::normalizePlate($row->plate_number) !== $row->plate_number_normalized) {
                $badNormalization++;
            }
        }
    });
$check('Normalisasi nopol konsisten di seluruh karcis', fn () =>
    $badNormalization === 0 ?: "{$badNormalization} karcis tidak konsisten");

$noSnapshot = DB::table('parking_transactions')->where('rate_per_hour', '<=', 0)->count();
$check('Semua karcis memiliki snapshot tarif', fn () => $noSnapshot === 0 ?: "{$noSnapshot} karcis tanpa tarif");

echo PHP_EOL . 'Selesai.' . PHP_EOL;
