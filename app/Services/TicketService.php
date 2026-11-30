<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

class TicketService
{
    /** 24 byte acak = 192 bit, ditulis sebagai 48 karakter heksadesimal. */
    public const TOKEN_BYTES = 24;

    public const TOKEN_PATTERN = '/^[a-f0-9]{48}$/';

    /** Awalan isi QR, agar scanner bisa menolak QR milik aplikasi lain. */
    public const QR_PREFIX = 'BS7:';

    public const PREFIX_PATTERN = '/^[A-Z0-9-]{1,10}$/';

    public const MIN_DIGITS = 3;

    public const MAX_DIGITS = 10;

    /** Batas nomor yang boleh dilewati jika bertabrakan dengan nomor yang sudah ada. */
    private const MAX_SKIPPED = 1000;

    private const DEFAULTS = [
        TicketSequence::NAME_TICKET => ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 1],
        TicketSequence::NAME_PAYMENT => ['prefix' => 'TRX', 'digits' => 6, 'next_number' => 1],
    ];

    /* ----------------------------------------------------------------
     | Token dan isi QR
     | ---------------------------------------------------------------- */

    public function generateQrToken(): string
    {
        return bin2hex(random_bytes(self::TOKEN_BYTES));
    }

    /** Teks yang dikodekan ke dalam gambar QR. */
    public function qrPayload(string $token): string
    {
        return self::QR_PREFIX . $token;
    }

    /**
     * Mengambil token dari hasil pindai QR (atau token mentah).
     * Mengembalikan null jika formatnya tidak valid.
     */
    public function extractToken(?string $scanned): ?string
    {
        $value = trim((string) $scanned);

        if ($value === '') {
            return null;
        }

        if (strncasecmp($value, self::QR_PREFIX, strlen(self::QR_PREFIX)) === 0) {
            $value = substr($value, strlen(self::QR_PREFIX));
        }

        $value = strtolower($value);

        return preg_match(self::TOKEN_PATTERN, $value) === 1 ? $value : null;
    }

    /* ----------------------------------------------------------------
     | Nomor karcis dan nomor pembayaran
     | ---------------------------------------------------------------- */

    /**
     * Mengambil nomor karcis berikutnya.
     *
     * WAJIB dipanggil di dalam DB::transaction() yang SAMA dengan penyimpanan
     * karcisnya. Baris penghitung dikunci sampai transaksi selesai, sehingga
     * karyawan lain menunggu dan tidak mungkin mendapat nomor yang sama.
     * Jika penyimpanan gagal, nomor ikut dibatalkan (tidak ada nomor bolong).
     */
    public function nextTicketNumber(): string
    {
        return $this->claimNumber(
            'nextTicketNumber',
            TicketSequence::NAME_TICKET,
            fn (string $candidate) => ParkingTransaction::query()->where('ticket_number', $candidate)->exists(),
            'Terlalu banyak nomor karcis yang bertabrakan. Periksa pengaturan format nomor karcis.'
        );
    }

    /**
     * Mengambil nomor transaksi pembayaran berikutnya (contoh: TRX000001).
     * Aturannya sama dengan nomor karcis: wajib di dalam transaksi database.
     */
    public function nextPaymentNumber(): string
    {
        return $this->claimNumber(
            'nextPaymentNumber',
            TicketSequence::NAME_PAYMENT,
            fn (string $candidate) => ParkingPayment::query()->where('payment_number', $candidate)->exists(),
            'Terlalu banyak nomor pembayaran yang bertabrakan. Periksa data nomor transaksi.'
        );
    }

    /** Format nomor karcis saat ini (untuk halaman pengaturan). */
    public function format(): array
    {
        $sequence = TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->first()
            ?? new TicketSequence(self::DEFAULTS[TicketSequence::NAME_TICKET]);

        $next = $sequence->next_number;

        return [
            'prefix' => $sequence->prefix,
            'digits' => $sequence->digits,
            'next_number' => $next,
            'next_ticket_number' => $sequence->formatNumber($next),
            'examples' => array_map(fn (int $i) => $sequence->formatNumber($next + $i), [0, 1, 2]),
            'capacity' => (10 ** $sequence->digits) - 1,
            'last_issued' => ParkingTransaction::query()->orderByDesc('id')->value('ticket_number'),
            'updated_at' => $sequence->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Mengubah format nomor karcis (berlaku global untuk semua karyawan).
     *
     * @throws ValidationException jika nomor berikutnya bertabrakan dengan nomor yang sudah dipakai
     */
    public function updateFormat(User $user, string $prefix, int $digits, int $nextNumber): TicketSequence
    {
        return DB::transaction(function () use ($user, $prefix, $digits, $nextNumber) {
            // Memakai kunci yang sama dengan penerbitan karcis, jadi tidak bisa bentrok.
            $sequence = $this->lockedSequence(TicketSequence::NAME_TICKET);

            $highest = $this->highestUsedNumber($prefix);

            if ($nextNumber <= $highest) {
                throw ValidationException::withMessages([
                    'next_number' => sprintf(
                        'Nomor berikutnya minimal %d karena nomor karcis berawalan %s sudah digunakan sampai %s.',
                        $highest + 1,
                        $prefix,
                        $prefix . str_pad((string) $highest, $digits, '0', STR_PAD_LEFT)
                    ),
                ]);
            }

            $old = $sequence->only(['prefix', 'digits', 'next_number']);

            $sequence->fill([
                'prefix' => $prefix,
                'digits' => $digits,
                'next_number' => $nextNumber,
                'updated_by' => $user->id,
            ])->save();

            ActivityLog::record(
                'ticket.format_updated',
                sprintf('Format nomor karcis diubah, nomor berikutnya: %s', $sequence->formatNumber($nextNumber)),
                null,
                ['old' => $old, 'new' => $sequence->only(['prefix', 'digits', 'next_number'])],
                $user
            );

            return $sequence;
        });
    }

    /** Angka tertinggi pada nomor karcis berawalan $prefix yang sudah pernah terbit (0 jika belum ada). */
    public function highestUsedNumber(string $prefix): int
    {
        $row = DB::table('parking_transactions')
            ->where('ticket_number', 'like', $prefix . '%')
            ->whereRaw('ticket_number REGEXP ?', ['^' . $prefix . '[0-9]+$'])
            ->selectRaw('MAX(CAST(SUBSTRING(ticket_number, ' . (strlen($prefix) + 1) . ') AS UNSIGNED)) as highest')
            ->first();

        return (int) ($row->highest ?? 0);
    }

    /* ----------------------------------------------------------------
     | Internal
     | ---------------------------------------------------------------- */

    /**
     * Mengklaim nomor berikutnya dari penghitung yang dikunci.
     *
     * @param  Closure(string): bool  $isTaken  apakah nomor kandidat sudah dipakai
     */
    private function claimNumber(string $method, string $name, Closure $isTaken, string $failure): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException(
                "{$method}() harus dipanggil di dalam DB::transaction() agar kunci nomor bertahan sampai data tersimpan."
            );
        }

        $sequence = $this->lockedSequence($name);

        for ($skipped = 0; $skipped <= self::MAX_SKIPPED; $skipped++) {
            $candidate = $sequence->formatNumber($sequence->next_number);
            $sequence->next_number = $sequence->next_number + 1;

            // Pengaman jika format diubah sehingga nomor bertabrakan dengan data lama.
            if (! $isTaken($candidate)) {
                $sequence->save();

                return $candidate;
            }
        }

        throw new RuntimeException($failure);
    }

    /**
     * Mengunci baris penghitung. Jika belum ada, baris dibuat dulu TANPA kunci:
     * membaca-dengan-kunci baris yang belum ada memicu gap lock, dan dua proses
     * yang sama-sama menyisipkan bisa saling buntu (deadlock).
     */
    private function lockedSequence(string $name): TicketSequence
    {
        if (! TicketSequence::query()->where('name', $name)->exists()) {
            $defaults = self::DEFAULTS[$name] ?? throw new RuntimeException("Penomoran '{$name}' tidak dikenal.");

            DB::table('ticket_sequences')->insertOrIgnore([
                $defaults + ['name' => $name, 'created_at' => now(), 'updated_at' => now()],
            ]);
        }

        return TicketSequence::query()->where('name', $name)->lockForUpdate()->first()
            ?? throw new RuntimeException("Penghitung nomor '{$name}' tidak dapat dibuat.");
    }
}
