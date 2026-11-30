<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingRate;
use App\Models\ParkingRateHistory;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ParkingRateService
{
    /** Durasi contoh pada kartu tarif: 1 jam, 2 jam, 3 jam 30 menit. */
    private const EXAMPLE_MINUTES = [60, 120, 210];

    private const VALUE_KEYS = ['rate_per_hour', 'minimum_fee', 'grace_period_minutes', 'rounding_minutes'];

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(private readonly ParkingFeeService $fees)
    {
    }

    /* ----------------------------------------------------------------
     | Tampilan
     | ---------------------------------------------------------------- */

    /** @return array<string, mixed> */
    public function overview(): array
    {
        return [
            'rates' => collect(array_keys(ParkingRate::VEHICLE_TYPES))
                ->map(fn (string $type) => $this->card($type))
                ->values()
                ->all(),
            'rounding_options' => ParkingFeeService::ROUNDING_OPTIONS,
            'limits' => [
                'max_rate_per_hour' => ParkingFeeService::MAX_RATE_PER_HOUR,
                'max_minimum_fee' => ParkingFeeService::MAX_MINIMUM_FEE,
                'max_grace_minutes' => ParkingFeeService::MAX_GRACE_MINUTES,
            ],
        ];
    }

    /** Kartu tarif satu jenis kendaraan: tarif berlaku, perubahan terjadwal, dan contoh biaya. */
    public function card(string $type): array
    {
        $this->assertType($type);

        $now = now();
        $current = ParkingRate::currentFor($type, $now);
        $pending = $this->pendingQuery($type, $now)->orderBy('effective_from')->orderBy('id')->first();

        return [
            'vehicle_type' => $type,
            'label' => ParkingRate::VEHICLE_TYPES[$type],
            'current' => $this->present($current),
            'pending' => $this->present($pending),
            'examples' => $current
                ? $this->fees->previews(
                    $current->rate_per_hour,
                    $current->minimum_fee,
                    $current->grace_period_minutes,
                    $current->rounding_minutes,
                    self::EXAMPLE_MINUTES
                )
                : [],
        ];
    }

    public function history(?string $type, int $perPage = 10): LengthAwarePaginator
    {
        return ParkingRateHistory::query()
            ->with('changer:id,name')
            ->when($type, fn (Builder $query) => $query->where('vehicle_type', $type))
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** @return array<string, mixed> */
    public function presentHistory(ParkingRateHistory $history): array
    {
        $old = $this->normalizeValues($history->old_values);
        $new = $this->normalizeValues($history->new_values);

        return [
            'id' => $history->id,
            'created_at' => $history->created_at?->toIso8601String(),
            'action' => $history->action,
            'scheduled' => (bool) ($history->new_values['scheduled'] ?? false),
            'reason' => $history->new_values['reason'] ?? null,
            'vehicle_type' => $history->vehicle_type,
            'vehicle_type_label' => ParkingRate::VEHICLE_TYPES[$history->vehicle_type] ?? $history->vehicle_type,
            'user_name' => $history->changer?->name,
            'old' => $old,
            'new' => $new,
            'effective_from' => $new['effective_from'] ?? $old['effective_from'] ?? null,
        ];
    }

    /* ----------------------------------------------------------------
     | Perubahan tarif
     | ---------------------------------------------------------------- */

    /**
     * Membuat versi tarif baru (berlaku sekarang atau dijadwalkan).
     *
     * @param  array<string, int>  $values  rate_per_hour, minimum_fee, grace_period_minutes, rounding_minutes
     * @return array<string, mixed> kartu tarif jenis kendaraan tersebut setelah perubahan
     *
     * @throws ValidationException jika nilainya sama dengan tarif yang sedang berlaku
     */
    public function change(User $user, string $type, array $values, ?CarbonInterface $effectiveFrom = null): array
    {
        $this->assertType($type);

        $values = array_map('intval', Arr::only($values, self::VALUE_KEYS));

        DB::transaction(function () use ($user, $type, $values, $effectiveFrom) {
            $now = now();
            $immediate = $effectiveFrom === null || $effectiveFrom->lessThanOrEqualTo($now);
            $at = $immediate ? $now : $effectiveFrom;

            // Mengunci seluruh versi aktif jenis ini agar dua perubahan tidak saling menimpa.
            $active = ParkingRate::query()
                ->where('vehicle_type', $type)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            $effective = $active->filter(fn (ParkingRate $r) => $this->isEffective($r, $now));
            $pending = $active->filter(fn (ParkingRate $r) => $r->effective_from->greaterThan($now));
            $current = ParkingRate::currentFor($type, $now);

            if ($current && $this->sameValues($current, $values)) {
                throw ValidationException::withMessages([
                    'rate_per_hour' => $pending->isNotEmpty() && $immediate
                        ? 'Tarif sama dengan tarif yang sedang berlaku. Untuk membatalkan perubahan terjadwal, gunakan tombol Batalkan Jadwal.'
                        : 'Tarif sama dengan tarif yang sedang berlaku. Tidak ada perubahan yang disimpan.',
                ]);
            }

            $old = $current ? $this->snapshot($current) : null;

            // Perubahan terjadwal sebelumnya diganti oleh perubahan baru ini.
            foreach ($pending as $superseded) {
                $superseded->update(['is_active' => false]);

                $this->record($superseded, 'deactivated', $this->snapshot($superseded), ['reason' => 'superseded'], $user);
            }

            // Versi yang sedang berlaku berakhir tepat saat versi baru mulai berlaku.
            foreach ($effective as $ending) {
                $ending->update(['ended_at' => $at]);
            }

            $rate = ParkingRate::create($values + [
                'vehicle_type' => $type,
                'effective_from' => $at,
                'ended_at' => null,
                'is_active' => true,
                'created_by' => $user->id,
            ]);

            $this->record($rate, 'created', $old, $this->snapshot($rate) + ['scheduled' => ! $immediate], $user);

            ActivityLog::record(
                $immediate ? 'rate.changed' : 'rate.scheduled',
                sprintf(
                    'Tarif %s %s menjadi %s/jam',
                    ParkingRate::VEHICLE_TYPES[$type],
                    $immediate ? 'diubah' : 'dijadwalkan',
                    $this->rupiah($rate->rate_per_hour)
                ),
                $rate,
                ['old' => $old, 'new' => $this->snapshot($rate), 'scheduled' => ! $immediate],
                $user
            );
        }, self::TRANSACTION_ATTEMPTS);

        return $this->card($type);
    }

    /**
     * Membatalkan perubahan tarif terjadwal yang belum berlaku.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException jika tidak ada perubahan terjadwal
     */
    public function cancelPending(User $user, string $type): array
    {
        $this->assertType($type);

        DB::transaction(function () use ($user, $type) {
            $now = now();

            $active = ParkingRate::query()
                ->where('vehicle_type', $type)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            $pending = $active->filter(fn (ParkingRate $r) => $r->effective_from->greaterThan($now));

            if ($pending->isEmpty()) {
                throw ValidationException::withMessages([
                    'vehicle_type' => 'Tidak ada perubahan tarif terjadwal yang bisa dibatalkan.',
                ]);
            }

            foreach ($pending as $cancelled) {
                $cancelled->update(['is_active' => false]);

                // Tarif yang berlaku kembali tanpa tanggal berakhir.
                foreach ($active as $rate) {
                    if (
                        $this->isEffective($rate, $now)
                        && $rate->ended_at !== null
                        && $rate->ended_at->equalTo($cancelled->effective_from)
                    ) {
                        $rate->update(['ended_at' => null]);
                    }
                }

                $this->record($cancelled, 'deactivated', $this->snapshot($cancelled), ['reason' => 'cancelled'], $user);

                ActivityLog::record(
                    'rate.pending_cancelled',
                    sprintf(
                        'Perubahan tarif terjadwal %s (%s/jam) dibatalkan',
                        ParkingRate::VEHICLE_TYPES[$type],
                        $this->rupiah($cancelled->rate_per_hour)
                    ),
                    $cancelled,
                    ['cancelled' => $this->snapshot($cancelled)],
                    $user
                );
            }
        }, self::TRANSACTION_ATTEMPTS);

        return $this->card($type);
    }

    /* ----------------------------------------------------------------
     | Internal
     | ---------------------------------------------------------------- */

    private function assertType(string $type): void
    {
        if (! array_key_exists($type, ParkingRate::VEHICLE_TYPES)) {
            throw new InvalidArgumentException("Jenis kendaraan tidak valid: {$type}");
        }
    }

    private function pendingQuery(string $type, CarbonInterface $now): Builder
    {
        return ParkingRate::query()
            ->where('vehicle_type', $type)
            ->where('is_active', true)
            ->where('effective_from', '>', $now);
    }

    private function isEffective(ParkingRate $rate, CarbonInterface $now): bool
    {
        return $rate->effective_from->lessThanOrEqualTo($now)
            && ($rate->ended_at === null || $rate->ended_at->greaterThan($now));
    }

    /** @param  array<string, int>  $values */
    private function sameValues(ParkingRate $rate, array $values): bool
    {
        foreach (self::VALUE_KEYS as $key) {
            if ((int) $rate->{$key} !== (int) $values[$key]) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function snapshot(ParkingRate $rate): array
    {
        return [
            'rate_per_hour' => $rate->rate_per_hour,
            'minimum_fee' => $rate->minimum_fee,
            'grace_period_minutes' => $rate->grace_period_minutes,
            'rounding_minutes' => $rate->rounding_minutes,
            'effective_from' => $rate->effective_from->toIso8601String(),
        ];
    }

    private function record(ParkingRate $rate, string $action, ?array $old, ?array $new, User $user): void
    {
        ParkingRateHistory::create([
            'parking_rate_id' => $rate->id,
            'vehicle_type' => $rate->vehicle_type,
            'action' => $action,
            'old_values' => $old,
            'new_values' => $new,
            'changed_by' => $user->id,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function present(?ParkingRate $rate): ?array
    {
        if (! $rate) {
            return null;
        }

        $rate->loadMissing('creator:id,name');

        return [
            'id' => $rate->id,
            'rate_per_hour' => $rate->rate_per_hour,
            'minimum_fee' => $rate->minimum_fee,
            'grace_period_minutes' => $rate->grace_period_minutes,
            'rounding_minutes' => $rate->rounding_minutes,
            'effective_from' => $rate->effective_from?->toIso8601String(),
            'ended_at' => $rate->ended_at?->toIso8601String(),
            'created_by' => $rate->creator?->name,
        ];
    }

    /**
     * Menyamakan format nilai riwayat (data lama dari seeder tidak menyimpan
     * zona waktu pada tanggal berlaku).
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function normalizeValues(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $out = Arr::only($values, self::VALUE_KEYS);

        if (! empty($values['effective_from'])) {
            $out['effective_from'] = Carbon::parse($values['effective_from'])->toIso8601String();
        }

        return $out === [] ? null : $out;
    }

    private function rupiah(int $amount): string
    {
        return 'Rp' . number_format($amount, 0, ',', '.');
    }
}
