<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class AdminDashboardService
{
    /** Rentang grafik yang diizinkan (jumlah hari). */
    public const RANGES = [7, 14, 30];

    public const DEFAULT_RANGE = 7;

    private const RECENT_TRANSACTIONS = 8;

    private const ACTIVE_EMPLOYEES = 6;

    private const RECENT_REGISTRATIONS = 5;

    private const RECENT_ACTIVITIES = 10;

    /**
     * @return array<string, mixed>
     */
    public function build(int $days = self::DEFAULT_RANGE): array
    {
        $days = in_array($days, self::RANGES, true) ? $days : self::DEFAULT_RANGE;

        $now = now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $now->copy()->endOfMonth();
        $rangeStart = $todayStart->copy()->subDays($days - 1);

        $series = $this->dailySeries($days, $rangeStart, $todayEnd);

        return [
            'generated_at' => $now->toIso8601String(),
            'range' => [
                'days' => $days,
                'start' => $rangeStart->toDateString(),
                'end' => $todayStart->toDateString(),
            ],
            'stats' => [
                'total_users' => User::query()->count(),
                'active_employees' => User::query()->employees()->active()->count(),
                'pending_users' => User::query()->employees()->pending()->count(),
                'parked_now' => ParkingTransaction::query()->active()->count(),
                'transactions_today' => $this->issued()
                    ->whereBetween('entry_at', [$todayStart, $todayEnd])
                    ->count(),
                'revenue_today' => $this->revenueBetween($todayStart, $todayEnd),
                'revenue_month' => $this->revenueBetween($monthStart, $monthEnd),
            ],
            'period' => $this->periodSummary($series),
            'series' => $series,
            'recent_transactions' => $this->recentTransactions(),
            'active_employees' => $this->activeEmployees($todayStart, $todayEnd),
            'recent_registrations' => $this->recentRegistrations(),
            'recent_activities' => $this->recentActivities(),
        ];
    }

    /** Karcis yang sah: karcis yang dibatalkan tidak dihitung sebagai transaksi. */
    private function issued(): Builder
    {
        return ParkingTransaction::query()
            ->where('ticket_status', '!=', ParkingTransaction::STATUS_CANCELLED);
    }

    private function revenueBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) ParkingPayment::query()
            ->whereBetween('paid_at', [$from, $to])
            ->sum('amount');
    }

    /**
     * Data harian untuk grafik. Hari tanpa transaksi tetap ada dengan nilai 0.
     *
     * @return array<int, array{date: string, revenue: int, transactions: int, entries: int, exits: int}>
     */
    private function dailySeries(int $days, CarbonInterface $start, CarbonInterface $end): array
    {
        $revenue = ParkingPayment::query()
            ->selectRaw('DATE(paid_at) as d, SUM(amount) as total, COUNT(*) as trx')
            ->whereBetween('paid_at', [$start, $end])
            ->groupByRaw('DATE(paid_at)')
            ->get()
            ->keyBy('d');

        $entries = $this->issued()
            ->selectRaw('DATE(entry_at) as d, COUNT(*) as total')
            ->whereBetween('entry_at', [$start, $end])
            ->groupByRaw('DATE(entry_at)')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->d => (int) $row->total]);

        $exits = ParkingTransaction::query()
            ->completed()
            ->whereNotNull('exit_at')
            ->selectRaw('DATE(exit_at) as d, COUNT(*) as total')
            ->whereBetween('exit_at', [$start, $end])
            ->groupByRaw('DATE(exit_at)')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->d => (int) $row->total]);

        return collect(range(0, $days - 1))
            ->map(function (int $offset) use ($start, $revenue, $entries, $exits) {
                $date = $start->copy()->addDays($offset)->toDateString();
                $paid = $revenue->get($date);

                return [
                    'date' => $date,
                    'revenue' => (int) ($paid->total ?? 0),
                    'transactions' => (int) ($paid->trx ?? 0),
                    'entries' => $entries->get($date, 0),
                    'exits' => $exits->get($date, 0),
                ];
            })
            ->all();
    }

    /**
     * Ringkasan seluruh periode yang dipilih, dijumlahkan dari data harian.
     *
     * @param  array<int, array<string, mixed>>  $series
     * @return array<string, int>
     */
    private function periodSummary(array $series): array
    {
        $rows = collect($series);
        $revenue = (int) $rows->sum('revenue');
        $transactions = (int) $rows->sum('transactions');

        return [
            'revenue' => $revenue,
            'paid_transactions' => $transactions,
            'vehicles_in' => (int) $rows->sum('entries'),
            'vehicles_out' => (int) $rows->sum('exits'),
            'average_fee' => $transactions > 0 ? (int) round($revenue / $transactions) : 0,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function recentTransactions(): array
    {
        return ParkingTransaction::query()
            ->with('employee:id,name')
            ->orderByDesc('entry_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_TRANSACTIONS)
            ->get()
            ->map(fn (ParkingTransaction $t) => [
                'id' => $t->id,
                'ticket_number' => $t->ticket_number,
                'plate_number' => $t->plate_number,
                'vehicle_type_label' => $t->vehicle_type_label,
                'employee_name' => $t->employee?->name,
                'entry_at' => $t->entry_at?->toIso8601String(),
                'exit_at' => $t->exit_at?->toIso8601String(),
                'total_fee' => $t->total_fee,
                'ticket_status' => $t->ticket_status,
                'payment_status' => $t->payment_status,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function activeEmployees(CarbonInterface $todayStart, CarbonInterface $todayEnd): array
    {
        return User::query()
            ->employees()
            ->active()
            ->withCount([
                'transactions as parked_now' => fn ($q) => $q
                    ->where('ticket_status', ParkingTransaction::STATUS_ACTIVE),
                'transactions as today_transactions' => fn ($q) => $q
                    ->where('ticket_status', '!=', ParkingTransaction::STATUS_CANCELLED)
                    ->whereBetween('entry_at', [$todayStart, $todayEnd]),
            ])
            ->withSum(
                ['payments as today_revenue' => fn ($q) => $q->whereBetween('paid_at', [$todayStart, $todayEnd])],
                'amount'
            )
            ->orderByRaw('last_login_at IS NULL')
            ->orderByDesc('last_login_at')
            ->orderBy('name')
            ->limit(self::ACTIVE_EMPLOYEES)
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'parked_now' => (int) $user->parked_now,
                'today_transactions' => (int) $user->today_transactions,
                'today_revenue' => (int) $user->today_revenue,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function recentRegistrations(): array
    {
        return User::query()
            ->employees()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_REGISTRATIONS)
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'status' => $user->status,
                'created_at' => $user->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function recentActivities(): array
    {
        return ActivityLog::query()
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(self::RECENT_ACTIVITIES)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'user_name' => $log->user?->name,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
