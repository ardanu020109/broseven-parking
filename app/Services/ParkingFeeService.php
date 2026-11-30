<?php

namespace App\Services;

use App\Models\ParkingTransaction;
use Carbon\CarbonInterface;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Satu-satunya tempat perhitungan biaya parkir. Seluruhnya memakai bilangan
 * bulat (rupiah utuh), tanpa float.
 */
class ParkingFeeService
{
    /** Batas nilai kolom unsigned int (total_fee dan amount). */
    public const MAX_FEE = 4294967295;

    public const MAX_RATE_PER_HOUR = 1000000;

    public const MAX_MINIMUM_FEE = 10000000;

    public const MAX_GRACE_MINUTES = 240;

    /** Satuan pembulatan durasi yang diizinkan (menit). */
    public const ROUNDING_OPTIONS = [1, 5, 10, 15, 30, 60];

    /** Aturan validasi nilai tarif, dipakai bersama oleh beberapa request. */
    public static function valueRules(): array
    {
        return [
            'rate_per_hour' => ['required', 'integer', 'min:1', 'max:' . self::MAX_RATE_PER_HOUR],
            'minimum_fee' => ['required', 'integer', 'min:0', 'max:' . self::MAX_MINIMUM_FEE],
            'grace_period_minutes' => ['required', 'integer', 'min:0', 'max:' . self::MAX_GRACE_MINUTES],
            'rounding_minutes' => ['required', 'integer', Rule::in(self::ROUNDING_OPTIONS)],
        ];
    }

    /** Durasi dalam menit penuh. Detik sisa tidak dihitung dan hasilnya tidak pernah negatif. */
    public function durationMinutes(CarbonInterface $entryAt, CarbonInterface $exitAt): int
    {
        return max(0, intdiv($exitAt->getTimestamp() - $entryAt->getTimestamp(), 60));
    }

    /**
     * Menghitung biaya dari parameter tarif dan durasi (menit).
     *
     * @return array<string, mixed>
     */
    public function forDuration(
        int $ratePerHour,
        int $minimumFee,
        int $graceMinutes,
        int $roundingMinutes,
        int $durationMinutes
    ): array {
        if ($ratePerHour < 0 || $minimumFee < 0 || $graceMinutes < 0) {
            throw new InvalidArgumentException('Tarif, tarif minimum, dan toleransi tidak boleh negatif.');
        }

        if ($roundingMinutes < 1) {
            throw new InvalidArgumentException('Pembulatan durasi minimal 1 menit.');
        }

        $duration = max(0, $durationMinutes);

        // Masa gratis hanya berlaku jika toleransi diatur (lebih dari 0 menit).
        $free = $graceMinutes > 0 && $duration <= $graceMinutes;

        $units = 0;
        $billable = 0;
        $calculated = 0;
        $minimumApplied = false;
        $total = 0;

        if (! $free) {
            // Pembulatan ke atas per satuan, minimal satu satuan.
            $units = max(1, intdiv($duration + $roundingMinutes - 1, $roundingMinutes));
            $billable = $units * $roundingMinutes;

            // Pembagian bulat ke atas: ceil(billable * tarif / 60) tanpa float.
            $calculated = intdiv($billable * $ratePerHour + 59, 60);

            $minimumApplied = $calculated < $minimumFee;
            $total = max($calculated, $minimumFee);
        }

        $capped = $total > self::MAX_FEE;

        if ($capped) {
            $total = self::MAX_FEE;
        }

        return [
            'duration_minutes' => $duration,
            'rate_per_hour' => $ratePerHour,
            'minimum_fee' => $minimumFee,
            'grace_period_minutes' => $graceMinutes,
            'rounding_minutes' => $roundingMinutes,
            'is_free' => $free,
            'billable_units' => $units,
            'billable_minutes' => $billable,
            'calculated_fee' => $calculated,
            'minimum_applied' => $minimumApplied,
            'capped' => $capped,
            'total_fee' => $total,
        ];
    }

    /**
     * Biaya untuk satu karcis. Selalu memakai SNAPSHOT tarif yang tersimpan pada
     * karcis, bukan tarif yang berlaku sekarang.
     *
     * @return array<string, mixed>
     */
    public function forTransaction(ParkingTransaction $transaction, ?CarbonInterface $exitAt = null): array
    {
        $exitAt ??= now();

        $result = $this->forDuration(
            (int) $transaction->rate_per_hour,
            (int) $transaction->minimum_fee,
            (int) $transaction->grace_period_minutes,
            (int) ($transaction->rounding_minutes ?: 60),
            $this->durationMinutes($transaction->entry_at, $exitAt)
        );

        return array_merge([
            'entry_at' => $transaction->entry_at->toIso8601String(),
            'exit_at' => $exitAt->toIso8601String(),
        ], $result);
    }

    /**
     * Beberapa contoh durasi sekaligus (pratinjau tarif).
     *
     * @param  array<int, int>  $durations  menit
     * @return array<int, array<string, mixed>>
     */
    public function previews(
        int $ratePerHour,
        int $minimumFee,
        int $graceMinutes,
        int $roundingMinutes,
        array $durations
    ): array {
        return array_values(array_map(
            fn ($minutes) => $this->forDuration($ratePerHour, $minimumFee, $graceMinutes, $roundingMinutes, (int) $minutes),
            $durations
        ));
    }
}
