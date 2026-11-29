<?php

namespace App\Services;

use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class EmployeeDashboardService
{
    private const PARKED_LIST_LIMIT = 8;

    private const RECENT_LIMIT = 8;

    /**
     * Seluruh angka dihitung hanya untuk karyawan yang diberikan.
     * Tidak ada input ID dari request, jadi data karyawan lain tidak
     * mungkin ikut terambil.
     *
     * @return array<string, mixed>
     */
    public function build(User $employee): array
    {
        $now = now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        $oldestEntry = $this->parked($employee)->orderBy('entry_at')->first(['entry_at'])?->entry_at;

        return [
            'generated_at' => $now->toIso8601String(),
            'stats' => [
                'parked_now' => $this->parked($employee)->count(),
                'active_tickets' => $this->own($employee)->active()->count(),
                'unpaid_transactions' => $this->own($employee)
                    ->unpaid()
                    ->where('ticket_status', '!=', ParkingTransaction::STATUS_CANCELLED)
                    ->count(),
                'entries_today' => $this->own($employee)
                    ->where('ticket_status', '!=', ParkingTransaction::STATUS_CANCELLED)
                    ->whereBetween('entry_at', [$todayStart, $todayEnd])
                    ->count(),
                'exits_today' => $this->own($employee)
                    ->completed()
                    ->whereBetween('exit_at', [$todayStart, $todayEnd])
                    ->count(),
                'transactions_today' => $this->paymentsToday($employee, $todayStart, $todayEnd)->count(),
                'revenue_today' => (int) $this->paymentsToday($employee, $todayStart, $todayEnd)->sum('amount'),
                'oldest_parked_minutes' => $oldestEntry ? $this->minutesSince($oldestEntry, $now) : null,
            ],
            'parked_vehicles' => $this->parkedVehicles($employee, $now),
            'recent_transactions' => $this->recentTransactions($employee),
        ];
    }

    /** Semua karcis milik karyawan ini. */
    private function own(User $employee): Builder
    {
        return ParkingTransaction::query()->where('employee_id', $employee->id);
    }

    /** Kendaraan yang saat ini masih berada di lokasi. */
    private function parked(User $employee): Builder
    {
        return $this->own($employee)->active()->whereNull('exit_at');
    }

    private function paymentsToday(User $employee, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return ParkingPayment::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('paid_at', [$from, $to]);
    }

    private function minutesSince(CarbonInterface $time, CarbonInterface $now): int
    {
        return max(0, intdiv($now->getTimestamp() - $time->getTimestamp(), 60));
    }

    /**
     * Kendaraan yang sedang parkir, yang paling lama di urutan pertama.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parkedVehicles(User $employee, CarbonInterface $now): array
    {
        return $this->parked($employee)
            ->orderBy('entry_at')
            ->orderBy('id')
            ->limit(self::PARKED_LIST_LIMIT)
            ->get(['id', 'ticket_number', 'plate_number', 'vehicle_type', 'entry_at', 'ticket_status'])
            ->map(fn (ParkingTransaction $t) => [
                'id' => $t->id,
                'ticket_number' => $t->ticket_number,
                'plate_number' => $t->plate_number,
                'vehicle_type_label' => $t->vehicle_type_label,
                'entry_at' => $t->entry_at?->toIso8601String(),
                'duration_minutes' => $this->minutesSince($t->entry_at, $now),
                'ticket_status' => $t->ticket_status,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function recentTransactions(User $employee): array
    {
        return $this->own($employee)
            ->orderByDesc('entry_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (ParkingTransaction $t) => [
                'id' => $t->id,
                'ticket_number' => $t->ticket_number,
                'plate_number' => $t->plate_number,
                'vehicle_type_label' => $t->vehicle_type_label,
                'entry_at' => $t->entry_at?->toIso8601String(),
                'exit_at' => $t->exit_at?->toIso8601String(),
                'total_fee' => $t->total_fee,
                'ticket_status' => $t->ticket_status,
                'payment_status' => $t->payment_status,
            ])
            ->all();
    }
}
