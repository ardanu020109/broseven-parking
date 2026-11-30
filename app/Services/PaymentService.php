<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const NOTE_MAX = 255;

    private const MESSAGES = [
        'payable' => 'Karcis valid. Periksa biaya parkir, lalu proses pembayaran.',
        'used' => 'Karcis ini sudah digunakan untuk keluar dan tidak dapat dipakai lagi.',
        'cancelled' => 'Karcis ini sudah dibatalkan dan tidak dapat dipakai.',
        'invalid' => 'Status karcis tidak konsisten. Hubungi super admin.',
    ];

    public function __construct(
        private readonly TicketService $tickets,
        private readonly ParkingFeeService $fees,
    ) {
    }

    /* ----------------------------------------------------------------
     | Pemeriksaan karcis (hasil pindai QR atau pilihan dari daftar)
     | ---------------------------------------------------------------- */

    /**
     * @return array<string, mixed>
     *
     * @throws PaymentException 404 jika token tidak dikenal atau karcis milik karyawan lain
     */
    public function checkoutByToken(User $employee, string $token): array
    {
        $ticket = ParkingTransaction::query()
            ->where('employee_id', $employee->id)
            ->where('qr_token', $token)
            ->first();

        return $this->presentCheckout($this->foundOrFail($ticket));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PaymentException 404 jika karcis tidak ada atau milik karyawan lain
     */
    public function checkoutByTicket(User $employee, int $ticketId): array
    {
        $ticket = ParkingTransaction::query()
            ->where('employee_id', $employee->id)
            ->whereKey($ticketId)
            ->first();

        return $this->presentCheckout($this->foundOrFail($ticket));
    }

    /* ----------------------------------------------------------------
     | Pembayaran dan kendaraan keluar
     | ---------------------------------------------------------------- */

    /**
     * Membayar dan mengeluarkan kendaraan dalam SATU transaksi.
     *
     * @param  int  $expectedAmount  total yang dilihat kasir; harus sama dengan hitungan server
     *
     * @throws PaymentException jika karcis tidak ditemukan, sudah dipakai, atau biaya berubah
     * @throws ValidationException jika uang tunai kurang atau metode tidak sesuai
     */
    public function pay(
        User $employee,
        int $ticketId,
        string $method,
        int $expectedAmount,
        ?int $amountReceived = null,
        ?string $note = null
    ): ParkingPayment {
        $method = strtolower(trim($method));

        if (! array_key_exists($method, ParkingPayment::METHODS)) {
            throw ValidationException::withMessages(['method' => 'Metode pembayaran tidak valid.']);
        }

        $note = $this->cleanNote($note);

        if ($method === ParkingPayment::METHOD_OTHER && $note === null) {
            throw ValidationException::withMessages([
                'reference_note' => 'Keterangan wajib diisi untuk metode pembayaran lainnya.',
            ]);
        }

        try {
            return DB::transaction(
                fn () => $this->settle($employee, $ticketId, $method, $expectedAmount, $amountReceived, $note),
                self::TRANSACTION_ATTEMPTS
            );
        } catch (QueryException $e) {
            // Pengaman terakhir: unique parking_transaction_id menolak pembayaran ganda.
            if ($this->isDoublePaymentViolation($e)) {
                throw new PaymentException(self::MESSAGES['used'], 'already_used');
            }

            throw $e;
        }
    }

    public function isDoublePaymentViolation(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'parking_transaction_id');
    }

    /** @throws PaymentException 404 jika pembayaran tidak ada atau milik karyawan lain */
    public function findOwned(User $employee, int $paymentId): ParkingPayment
    {
        $payment = ParkingPayment::query()
            ->where('employee_id', $employee->id)
            ->whereKey($paymentId)
            ->first();

        if (! $payment) {
            throw new PaymentException('Pembayaran tidak ditemukan.', 'payment_not_found', 404);
        }

        return $payment;
    }

    /** @return array<string, mixed> Detail pembayaran lengkap dengan rincian biaya. */
    public function presentPayment(ParkingPayment $payment): array
    {
        $payment->loadMissing(['transaction.location:id,name,address,phone', 'employee:id,name']);

        /** @var ParkingTransaction $ticket */
        $ticket = $payment->transaction;

        // Rincian dihitung ulang dari snapshot tarif karcis dan durasi yang tersimpan.
        $fee = $this->fees->forDuration(
            (int) $ticket->rate_per_hour,
            (int) $ticket->minimum_fee,
            (int) $ticket->grace_period_minutes,
            (int) ($ticket->rounding_minutes ?: 60),
            (int) $payment->duration_minutes
        ) + [
            'entry_at' => $ticket->entry_at?->toIso8601String(),
            'exit_at' => $payment->paid_at?->toIso8601String(),
        ];

        return [
            'id' => $payment->id,
            'payment_number' => $payment->payment_number,
            'status' => ParkingTransaction::PAYMENT_PAID,
            'method' => $payment->method,
            'method_label' => $payment->method_label,
            'amount' => $payment->amount,
            'amount_received' => $payment->amount_received,
            'change_amount' => $payment->change_amount,
            'reference_note' => $payment->reference_note,
            'duration_minutes' => $payment->duration_minutes,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'is_free' => $payment->amount === 0,
            'employee_name' => $payment->employee?->name,
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'plate_number' => $ticket->plate_number,
                'vehicle_type' => $ticket->vehicle_type,
                'vehicle_type_label' => $ticket->vehicle_type_label,
                'vehicle_note' => $ticket->vehicle_note,
                'entry_at' => $ticket->entry_at?->toIso8601String(),
                'exit_at' => $ticket->exit_at?->toIso8601String(),
                'ticket_status' => $ticket->ticket_status,
                'payment_status' => $ticket->payment_status,
                'rate_per_hour' => $ticket->rate_per_hour,
                'location' => $ticket->location ? [
                    'name' => $ticket->location->name,
                    'address' => $ticket->location->address,
                    'phone' => $ticket->location->phone,
                ] : null,
            ],
            'fee' => $fee,
        ];
    }

    /* ----------------------------------------------------------------
     | Internal
     | ---------------------------------------------------------------- */

    private function settle(
        User $employee,
        int $ticketId,
        string $method,
        int $expectedAmount,
        ?int $amountReceived,
        ?string $note
    ): ParkingPayment {
        // 1. Kunci baris karcis. Permintaan lain untuk karcis yang sama antre di sini.
        $ticket = $this->foundOrFail(
            ParkingTransaction::query()
                ->where('employee_id', $employee->id)
                ->whereKey($ticketId)
                ->lockForUpdate()
                ->first()
        );

        // 2. Hanya karcis aktif dan belum dibayar yang boleh diproses.
        $this->assertPayable($ticket);

        // 3. Satu waktu keluar untuk biaya, exit_at, dan paid_at.
        $exitAt = now();
        $fee = $this->fees->forTransaction($ticket, $exitAt);
        $amount = $fee['total_fee'];

        // 4. Total harus sama dengan yang dilihat kasir.
        if ($amount !== $expectedAmount) {
            throw new PaymentException(
                'Biaya parkir berubah karena durasi bertambah. Periksa total terbaru, lalu konfirmasi kembali.',
                'fee_changed',
                409,
                ['fee' => $fee]
            );
        }

        // 5. Tunai: uang harus cukup. Non-tunai: tanpa uang diterima.
        [$received, $change] = $this->cashFigures($method, $amount, $amountReceived);

        // 6. Simpan pembayaran, selesaikan karcis, catat audit.
        $payment = ParkingPayment::create([
            'payment_number' => $this->tickets->nextPaymentNumber(),
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $employee->id,
            'method' => $method,
            'amount' => $amount,
            'amount_received' => $received,
            'change_amount' => $change,
            'reference_note' => $note,
            'duration_minutes' => $fee['duration_minutes'],
            'paid_at' => $exitAt,
        ]);

        $ticket->update([
            'exit_at' => $exitAt,
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'duration_minutes' => $fee['duration_minutes'],
            'total_fee' => $amount,
        ]);

        ActivityLog::record(
            'payment.paid',
            $amount === 0
                ? sprintf('Karcis %s keluar tanpa biaya (dalam toleransi)', $ticket->ticket_number)
                : sprintf(
                    'Pembayaran karcis %s sebesar %s (%s)',
                    $ticket->ticket_number,
                    $this->rupiah($amount),
                    ParkingPayment::METHODS[$method]
                ),
            $ticket,
            [
                'payment_number' => $payment->payment_number,
                'method' => $method,
                'amount' => $amount,
                'duration_minutes' => $fee['duration_minutes'],
            ],
            $employee
        );

        return $payment;
    }

    /** @return array{0: int|null, 1: int} [uang diterima, kembalian] */
    private function cashFigures(string $method, int $amount, ?int $received): array
    {
        if ($amount === 0) {
            if ($method !== ParkingPayment::METHOD_CASH) {
                throw ValidationException::withMessages([
                    'method' => 'Biaya Rp0 tidak memerlukan pembayaran. Proses sebagai tunai tanpa uang diterima.',
                ]);
            }

            return [0, 0];
        }

        if ($method !== ParkingPayment::METHOD_CASH) {
            return [null, 0];
        }

        if ($received === null) {
            throw ValidationException::withMessages([
                'amount_received' => 'Uang yang diterima wajib diisi untuk pembayaran tunai.',
            ]);
        }

        if ($received < $amount) {
            throw ValidationException::withMessages([
                'amount_received' => 'Uang yang diterima kurang dari total tagihan.',
            ]);
        }

        return [$received, $received - $amount];
    }

    private function assertPayable(ParkingTransaction $ticket): void
    {
        if ($ticket->isCompleted()) {
            throw new PaymentException(
                self::MESSAGES['used'],
                'already_used',
                409,
                ['payment_id' => $ticket->payment()->value('id')]
            );
        }

        if ($ticket->isCancelled()) {
            throw new PaymentException(self::MESSAGES['cancelled'], 'cancelled');
        }

        if (! $ticket->isActive() || $ticket->payment_status !== ParkingTransaction::PAYMENT_UNPAID) {
            throw new PaymentException(self::MESSAGES['invalid'], 'invalid_state');
        }
    }

    private function foundOrFail(?ParkingTransaction $ticket): ParkingTransaction
    {
        return $ticket ?? throw new PaymentException(
            'Karcis tidak ditemukan atau bukan milik Anda.',
            'ticket_not_found',
            404
        );
    }

    /** @return array<string, mixed> */
    private function presentCheckout(ParkingTransaction $ticket): array
    {
        $now = now();
        $ticket->loadMissing('payment');

        $state = match (true) {
            $ticket->isActive() && $ticket->payment_status === ParkingTransaction::PAYMENT_UNPAID => 'payable',
            $ticket->isCompleted() => 'used',
            $ticket->isCancelled() => 'cancelled',
            default => 'invalid',
        };

        return [
            'state' => $state,
            'message' => self::MESSAGES[$state],
            'quoted_at' => $now->toIso8601String(),
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'plate_number' => $ticket->plate_number,
                'vehicle_type' => $ticket->vehicle_type,
                'vehicle_type_label' => $ticket->vehicle_type_label,
                'vehicle_note' => $ticket->vehicle_note,
                'entry_at' => $ticket->entry_at?->toIso8601String(),
                'exit_at' => $ticket->exit_at?->toIso8601String(),
                'ticket_status' => $ticket->ticket_status,
                'payment_status' => $ticket->payment_status,
                'rate_per_hour' => $ticket->rate_per_hour,
            ],
            'fee' => $state === 'payable' ? $this->fees->forTransaction($ticket, $now) : null,
            'payment' => $ticket->payment ? [
                'id' => $ticket->payment->id,
                'payment_number' => $ticket->payment->payment_number,
                'method' => $ticket->payment->method,
                'method_label' => $ticket->payment->method_label,
                'amount' => $ticket->payment->amount,
                'paid_at' => $ticket->payment->paid_at?->toIso8601String(),
            ] : null,
        ];
    }

    private function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note));

        return $note === '' ? null : mb_substr($note, 0, self::NOTE_MAX);
    }

    private function rupiah(int $amount): string
    {
        return 'Rp' . number_format($amount, 0, ',', '.');
    }
}
