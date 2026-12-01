<?php

namespace App\Services;

use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class TransactionHistoryService
{
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    public const DEFAULT_PER_PAGE = 10;

    public function __construct(
        private readonly ParkingFeeService $fees,
        private readonly PrintService $prints,
    ) {
    }

    /**
     * Query dasar riwayat. Pembatasan akses data ada di sini: scope visibleTo()
     * hanya meloloskan transaksi milik pengguna, kecuali super admin atau
     * karyawan dengan hak akses khusus.
     *
     * @param  array<string, mixed>  $filters
     */
    public function query(User $viewer, array $filters = []): Builder
    {
        $query = ParkingTransaction::query()->visibleTo($viewer);

        $query->search($filters['search'] ?? null);

        foreach (['ticket_status', 'payment_status', 'vehicle_type'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        // Dipasang SETELAH visibleTo(): karyawan biasa yang mengisi petugas lain tetap tidak mendapat apa pun.
        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->where('entry_at', '>=', $this->day($filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('entry_at', '<=', $this->day($filters['date_to'])->endOfDay());
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(User $viewer, array $filters = []): array
    {
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $all = $viewer->canViewAllTransactions();

        $query = $this->query($viewer, $filters);
        $summary = $this->summary($query);

        $paginator = (clone $query)
            ->with(['employee:id,name', 'payment:id,parking_transaction_id,payment_number,method'])
            ->orderByDesc('entry_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $now = now();

        return [
            'scope' => $all ? 'all' : 'own',
            'items' => $paginator->getCollection()
                ->map(fn (ParkingTransaction $t) => $this->presentRow($t, $viewer, $now))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'summary' => $summary,
            'employees' => $all ? $this->employeeOptions() : [],
        ];
    }

    /** Transaksi yang boleh dilihat pemirsa, atau null (tidak ada atau bukan haknya). */
    public function find(User $viewer, int $id): ?ParkingTransaction
    {
        return ParkingTransaction::query()
            ->visibleTo($viewer)
            ->with(['employee:id,name', 'location:id,name,address,phone', 'payment', 'canceller:id,name'])
            ->whereKey($id)
            ->first();
    }

    /**
     * Detail satu transaksi. Tidak pernah memuat token atau isi QR.
     *
     * @return array<string, mixed>
     */
    public function presentDetail(ParkingTransaction $t, User $viewer): array
    {
        $now = now();
        $payment = $t->payment;

        $fee = null;
        $estimate = false;

        if ($t->isCompleted() && $payment) {
            // Rincian dihitung ulang dari snapshot tarif karcis dan durasi yang tersimpan.
            $fee = $this->fees->forDuration(
                (int) $t->rate_per_hour,
                (int) $t->minimum_fee,
                (int) $t->grace_period_minutes,
                (int) ($t->rounding_minutes ?: 60),
                (int) $payment->duration_minutes
            ) + [
                'entry_at' => $t->entry_at?->toIso8601String(),
                'exit_at' => $payment->paid_at?->toIso8601String(),
            ];
        } elseif ($t->isActive()) {
            $fee = $this->fees->forTransaction($t, $now);
            $estimate = true;
        }

        return $this->presentRow($t, $viewer, $now) + [
            'vehicle_note' => $t->vehicle_note,
            'location' => $t->location ? [
                'name' => $t->location->name,
                'address' => $t->location->address,
                'phone' => $t->location->phone,
            ] : null,
            'rate' => [
                'per_hour' => $t->rate_per_hour,
                'minimum_fee' => $t->minimum_fee,
                'grace_period_minutes' => $t->grace_period_minutes,
                'rounding_minutes' => $t->rounding_minutes,
            ],
            'fee' => $fee,
            'fee_is_estimate' => $estimate,
            'cancellation' => $t->isCancelled() ? [
                'cancelled_at' => $t->cancelled_at?->toIso8601String(),
                'cancelled_by' => $t->canceller?->name,
                'reason' => $t->cancel_reason,
            ] : null,
            'payment_detail' => $payment ? [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'method' => $payment->method,
                'method_label' => $payment->method_label,
                'amount' => $payment->amount,
                'amount_received' => $payment->amount_received,
                'change_amount' => $payment->change_amount,
                'reference_note' => $payment->reference_note,
                'paid_at' => $payment->paid_at?->toIso8601String(),
            ] : null,
            'prints' => [
                'ticket' => $this->prints->count(PrintService::TYPE_TICKET, $t),
                'receipt' => $payment ? $this->prints->count(PrintService::TYPE_RECEIPT, $payment) : 0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function presentRow(ParkingTransaction $t, User $viewer, CarbonInterface $now): array
    {
        return [
            'id' => $t->id,
            'ticket_number' => $t->ticket_number,
            'plate_number' => $t->plate_number,
            'vehicle_type' => $t->vehicle_type,
            'vehicle_type_label' => $t->vehicle_type_label,
            'entry_at' => $t->entry_at?->toIso8601String(),
            'exit_at' => $t->exit_at?->toIso8601String(),
            'duration_minutes' => $t->isActive()
                ? max(0, intdiv($now->getTimestamp() - $t->entry_at->getTimestamp(), 60))
                : $t->duration_minutes,
            'duration_is_live' => $t->isActive(),
            'total_fee' => $t->total_fee,
            'ticket_status' => $t->ticket_status,
            'payment_status' => $t->payment_status,
            'employee' => [
                'id' => $t->employee?->id,
                'name' => $t->employee?->name,
            ],
            'is_mine' => (int) $t->employee_id === (int) $viewer->id,
            'payment' => $t->payment ? [
                'id' => $t->payment->id,
                'payment_number' => $t->payment->payment_number,
                'method' => $t->payment->method,
                'method_label' => $t->payment->method_label,
            ] : null,
        ];
    }

    /**
     * Ringkasan SELURUH hasil filter (bukan hanya halaman yang tampil).
     *
     * @return array<string, int>
     */
    private function summary(Builder $query): array
    {
        $row = (clone $query)->toBase()->reorder()->selectRaw(
            "COUNT(*) AS total,
             COALESCE(SUM(ticket_status = 'active'), 0) AS active,
             COALESCE(SUM(ticket_status = 'completed'), 0) AS completed,
             COALESCE(SUM(ticket_status = 'cancelled'), 0) AS cancelled,
             COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN total_fee ELSE 0 END), 0) AS revenue"
        )->first();

        return [
            'total' => (int) $row->total,
            'active' => (int) $row->active,
            'completed' => (int) $row->completed,
            'cancelled' => (int) $row->cancelled,
            'revenue' => (int) $row->revenue,
        ];
    }

    /** Petugas yang punya transaksi, untuk pilihan filter. */
    private function employeeOptions(): array
    {
        return User::query()
            ->whereIn('id', ParkingTransaction::query()->select('employee_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])
            ->all();
    }

    private function day(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date, config('app.timezone'));
    }
}
