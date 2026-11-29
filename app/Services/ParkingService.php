<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ParkingService
{
    private const NOTE_MAX = 255;

    /** Percobaan ulang jika terjadi deadlock database. */
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(private readonly TicketService $tickets)
    {
    }

    /**
     * Mencatat kendaraan masuk dan menerbitkan karcis aktif.
     *
     * Seluruh langkah berjalan dalam satu transaksi. Jika ada yang gagal, nomor
     * karcis ikut dibatalkan sehingga tidak ada nomor yang bolong.
     *
     * @throws ValidationException jenis kendaraan tidak valid, tarif belum diatur, atau karcis ganda
     */
    public function checkIn(
        User $employee,
        string $plateNumber,
        string $vehicleType,
        ?string $note = null
    ): ParkingTransaction {
        $vehicleType = strtolower(trim($vehicleType));

        if (! array_key_exists($vehicleType, ParkingRate::VEHICLE_TYPES)) {
            throw ValidationException::withMessages([
                'vehicle_type' => 'Jenis kendaraan tidak valid.',
            ]);
        }

        $normalized = ParkingTransaction::normalizePlate($plateNumber);

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'plate_number' => 'Nomor polisi wajib diisi.',
            ]);
        }

        $rate = ParkingRate::currentFor($vehicleType);

        if (! $rate) {
            throw ValidationException::withMessages([
                'vehicle_type' => sprintf(
                    'Tarif parkir untuk %s belum diatur. Atur terlebih dahulu di menu Tarif Parkir.',
                    ParkingRate::VEHICLE_TYPES[$vehicleType]
                ),
            ]);
        }

        $note = $note === null ? null : trim($note);
        $note = ($note === null || $note === '') ? null : mb_substr($note, 0, self::NOTE_MAX);

        try {
            return DB::transaction(function () use ($employee, $plateNumber, $normalized, $vehicleType, $note, $rate) {
                // Mengunci baris penghitung. Semua penerbitan karcis antre di sini.
                $number = $this->tickets->nextTicketNumber();

                // Pembacaan berkunci: selalu membaca data terbaru yang sudah ter-commit.
                $existing = ParkingTransaction::query()
                    ->where('plate_number_normalized', $normalized)
                    ->active()
                    ->lockForUpdate()
                    ->first(['id', 'ticket_number', 'employee_id']);

                if ($existing) {
                    throw $this->duplicate($existing, $employee);
                }

                $ticket = ParkingTransaction::create([
                    'ticket_number' => $number,
                    'qr_token' => $this->tickets->generateQrToken(),
                    'location_id' => \App\Models\ParkingLocation::default()?->id,
                    'employee_id' => $employee->id,
                    'plate_number' => $plateNumber,
                    'vehicle_type' => $vehicleType,
                    'vehicle_note' => $note,
                    'entry_at' => now(),
                    'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
                    'payment_status' => ParkingTransaction::PAYMENT_UNPAID,

                    // Snapshot tarif: perubahan tarif di kemudian hari tidak memengaruhi karcis ini.
                    'parking_rate_id' => $rate->id,
                    'rate_per_hour' => $rate->rate_per_hour,
                    'minimum_fee' => $rate->minimum_fee,
                    'grace_period_minutes' => $rate->grace_period_minutes,
                    'rounding_minutes' => $rate->rounding_minutes,
                ]);

                ActivityLog::record(
                    'ticket.created',
                    sprintf('Karcis %s diterbitkan untuk %s', $ticket->ticket_number, $ticket->plate_number),
                    $ticket,
                    [
                        'plate_number' => $ticket->plate_number,
                        'vehicle_type' => $vehicleType,
                        'rate_per_hour' => $rate->rate_per_hour,
                    ],
                    $employee
                );

                return $ticket;
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $e) {
            // Pengaman terakhir: unique index active_plate_key menolak karcis aktif ganda.
            if ($this->isActivePlateViolation($e)) {
                throw $this->duplicate(null, $employee);
            }

            throw $e;
        }
    }

    /** Apakah error database ini pelanggaran unique "satu karcis aktif per nomor polisi"? */
    public function isActivePlateViolation(QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $driverCode === 1062 && str_contains($e->getMessage(), 'active_plate_key');
    }

    /**
     * Nomor karcis hanya disebut jika karcis itu milik karyawan yang sedang
     * login, agar data karyawan lain tidak bocor.
     */
    private function duplicate(?ParkingTransaction $existing, User $employee): ValidationException
    {
        $message = 'Kendaraan dengan nomor polisi ini masih tercatat parkir';

        if ($existing && (int) $existing->employee_id === $employee->id) {
            $message .= " pada karcis {$existing->ticket_number}";
        } elseif ($existing) {
            $message .= ' di petugas lain';
        }

        return ValidationException::withMessages([
            'plate_number' => $message . '. Proses kendaraan keluar terlebih dahulu.',
        ]);
    }
}
