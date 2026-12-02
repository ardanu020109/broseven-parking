<?php

namespace App\Services;

use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan parkir. Seluruh angka dihitung langsung dari database dengan
 * bilangan bulat (rupiah utuh), tanpa float. Definisi angka sama dengan
 * dashboard super admin agar keduanya selalu cocok.
 */
class ReportService
{
    public const PRESETS = ['today', 'yesterday', 'week', 'month', 'year', 'custom'];

    public const GROUPS = ['day', 'month', 'year'];

    public const EXPORT_TYPES = ['summary', 'transactions'];

    /** Rentang laporan maksimal (hari). */
    public const MAX_DAYS = 1830;

    /** Pengelompokan per hari hanya untuk rentang sampai sepanjang ini (hari). */
    public const DAY_GROUP_MAX_DAYS = 366;

    public const EXPORT_MAX_ROWS = 200000;

    private const AUTO_DAY_MAX = 62;

    private const AUTO_MONTH_MAX = 1100;

    private const CHUNK = 1000;

    /** Format pengelompokan (daftar tetap, tidak pernah berasal dari input pengguna). */
    private const FORMATS = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'];

    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public function __construct(
        private readonly WebsiteSettingsService $website,
        private readonly int $exportMaxRows = self::EXPORT_MAX_ROWS,
    ) {
    }

    public function exportLimit(): int
    {
        return $this->exportMaxRows;
    }

    /* ----------------------------------------------------------------
     | Periode dan pengelompokan
     | ---------------------------------------------------------------- */

    /**
     * Menentukan rentang laporan. Preset dihitung dari jam server (zona waktu aplikasi).
     *
     * @param  array<string, mixed>  $filters
     * @return array{preset: string, from: string, to: string, days: int, start: Carbon, end: Carbon}
     */
    public function period(array $filters): array
    {
        $preset = (string) ($filters['preset'] ?? 'month');
        $preset = in_array($preset, self::PRESETS, true) ? $preset : 'month';

        $today = now()->startOfDay();

        [$from, $to] = match ($preset) {
            'today' => [$today->copy(), $today->copy()],
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'week' => [$today->copy()->startOfWeek(CarbonInterface::MONDAY), $today->copy()],
            'month' => [$today->copy()->startOfMonth(), $today->copy()],
            'year' => [$today->copy()->startOfYear(), $today->copy()],
            default => [
                $this->day($filters['date_from'] ?? $today->toDateString()),
                $this->day($filters['date_to'] ?? $today->toDateString()),
            ],
        };

        return [
            'preset' => $preset,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => (int) round(abs((float) $from->diffInDays($to))) + 1,
            'start' => $from->copy()->startOfDay(),
            'end' => $to->copy()->endOfDay(),
        ];
    }

    /** Pengelompokan yang dipakai: pilihan pengguna, atau otomatis menurut panjang rentang. */
    public function group(?string $requested, int $days): string
    {
        if ($requested !== null && in_array($requested, self::GROUPS, true)) {
            return $requested;
        }

        return match (true) {
            $days <= self::AUTO_DAY_MAX => 'day',
            $days <= self::AUTO_MONTH_MAX => 'month',
            default => 'year',
        };
    }

    /** @return array<int, string> */
    public function allowedGroups(int $days): array
    {
        return $days <= self::DAY_GROUP_MAX_DAYS ? self::GROUPS : ['month', 'year'];
    }

    /* ----------------------------------------------------------------
     | Laporan
     | ---------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function report(array $filters): array
    {
        $period = $this->period($filters);
        $group = $this->group($filters['group'] ?? null, $period['days']);

        return [
            'generated_at' => now()->toIso8601String(),
            'period' => [
                'preset' => $period['preset'],
                'from' => $period['from'],
                'to' => $period['to'],
                'days' => $period['days'],
                'group' => $group,
                'groups' => $this->allowedGroups($period['days']),
            ],
            'summary' => $this->summary($period),
            'series' => $this->series($period, $group),
            'by_employee' => $this->byEmployee($period),
            'by_vehicle_type' => $this->byVehicleType($period),
            'by_method' => $this->byMethod($period),
        ];
    }

    /** Jumlah pembayaran pada rentang (untuk batas ekspor rincian). */
    public function paymentCount(array $period): int
    {
        return DB::table('parking_payments')->whereBetween('paid_at', [$period['start'], $period['end']])->count();
    }

    /** @return array<string, int> */
    private function summary(array $period): array
    {
        $range = [$period['start'], $period['end']];

        $payments = DB::table('parking_payments')
            ->whereBetween('paid_at', $range)
            ->selectRaw('COUNT(*) AS transactions, COALESCE(SUM(amount), 0) AS revenue, COALESCE(SUM(amount = 0), 0) AS free')
            ->first();

        $transactions = (int) $payments->transactions;
        $revenue = (int) $payments->revenue;

        return [
            'vehicles_in' => DB::table('parking_transactions')
                ->where('ticket_status', '!=', 'cancelled')
                ->whereBetween('entry_at', $range)
                ->count(),
            'vehicles_out' => DB::table('parking_transactions')
                ->where('ticket_status', 'completed')
                ->whereNotNull('exit_at')
                ->whereBetween('exit_at', $range)
                ->count(),
            'cancelled' => DB::table('parking_transactions')
                ->where('ticket_status', 'cancelled')
                ->whereBetween('entry_at', $range)
                ->count(),
            'transactions' => $transactions,
            'free_transactions' => (int) $payments->free,
            'revenue' => $revenue,
            // Pembulatan setengah ke atas tanpa float.
            'average_fee' => $transactions > 0 ? intdiv(2 * $revenue + $transactions, 2 * $transactions) : 0,
        ];
    }

    /**
     * Data per periode. Periode tanpa transaksi tetap ada dengan nilai 0.
     *
     * @return array<int, array{key: string, revenue: int, transactions: int, entries: int, exits: int}>
     */
    private function series(array $period, string $group): array
    {
        $format = self::FORMATS[$group];
        $range = [$period['start'], $period['end']];

        $payments = DB::table('parking_payments')
            ->whereBetween('paid_at', $range)
            ->selectRaw("DATE_FORMAT(paid_at, '{$format}') AS bucket, SUM(amount) AS revenue, COUNT(*) AS trx")
            ->groupByRaw("DATE_FORMAT(paid_at, '{$format}')")
            ->get()
            ->keyBy('bucket');

        $entries = DB::table('parking_transactions')
            ->where('ticket_status', '!=', 'cancelled')
            ->whereBetween('entry_at', $range)
            ->selectRaw("DATE_FORMAT(entry_at, '{$format}') AS bucket, COUNT(*) AS total")
            ->groupByRaw("DATE_FORMAT(entry_at, '{$format}')")
            ->pluck('total', 'bucket');

        $exits = DB::table('parking_transactions')
            ->where('ticket_status', 'completed')
            ->whereNotNull('exit_at')
            ->whereBetween('exit_at', $range)
            ->selectRaw("DATE_FORMAT(exit_at, '{$format}') AS bucket, COUNT(*) AS total")
            ->groupByRaw("DATE_FORMAT(exit_at, '{$format}')")
            ->pluck('total', 'bucket');

        return array_map(function (string $key) use ($payments, $entries, $exits) {
            $paid = $payments->get($key);

            return [
                'key' => $key,
                'revenue' => (int) ($paid->revenue ?? 0),
                'transactions' => (int) ($paid->trx ?? 0),
                'entries' => (int) ($entries[$key] ?? 0),
                'exits' => (int) ($exits[$key] ?? 0),
            ];
        }, $this->bucketKeys($period, $group));
    }

    /** @return array<int, string> */
    private function bucketKeys(array $period, string $group): array
    {
        $end = $period['end'];
        $keys = [];

        if ($group === 'day') {
            for ($cursor = $period['start']->copy(); $cursor->lessThanOrEqualTo($end); $cursor->addDay()) {
                $keys[] = $cursor->format('Y-m-d');
            }
        } elseif ($group === 'month') {
            for ($cursor = $period['start']->copy()->startOfMonth(); $cursor->lessThanOrEqualTo($end); $cursor->addMonthNoOverflow()) {
                $keys[] = $cursor->format('Y-m');
            }
        } else {
            for ($cursor = $period['start']->copy()->startOfYear(); $cursor->lessThanOrEqualTo($end); $cursor->addYear()) {
                $keys[] = $cursor->format('Y');
            }
        }

        return $keys;
    }

    /** @return array<int, array<string, mixed>> */
    private function byEmployee(array $period): array
    {
        $rows = DB::table('parking_payments as p')
            ->join('users as u', 'u.id', '=', 'p.employee_id')
            ->whereBetween('p.paid_at', [$period['start'], $period['end']])
            ->groupBy('p.employee_id', 'u.name')
            ->selectRaw('p.employee_id AS id, u.name AS name, COUNT(*) AS transactions, SUM(p.amount) AS revenue')
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'transactions' => (int) $row->transactions,
                'revenue' => (int) $row->revenue,
            ])
            ->all();

        return $this->withShares($rows, 'name');
    }

    /** @return array<int, array<string, mixed>> */
    private function byVehicleType(array $period): array
    {
        $rows = DB::table('parking_payments as p')
            ->join('parking_transactions as t', 't.id', '=', 'p.parking_transaction_id')
            ->whereBetween('p.paid_at', [$period['start'], $period['end']])
            ->groupBy('t.vehicle_type')
            ->selectRaw('t.vehicle_type AS type, COUNT(*) AS transactions, SUM(p.amount) AS revenue')
            ->get()
            ->map(fn ($row) => [
                'type' => (string) $row->type,
                'label' => ParkingRate::VEHICLE_TYPES[$row->type] ?? (string) $row->type,
                'transactions' => (int) $row->transactions,
                'revenue' => (int) $row->revenue,
            ])
            ->all();

        return $this->withShares($rows, 'label');
    }

    /** @return array<int, array<string, mixed>> */
    private function byMethod(array $period): array
    {
        $rows = DB::table('parking_payments')
            ->whereBetween('paid_at', [$period['start'], $period['end']])
            ->groupBy('method')
            ->selectRaw('method, COUNT(*) AS transactions, SUM(amount) AS revenue')
            ->get()
            ->map(fn ($row) => [
                'method' => (string) $row->method,
                'label' => ParkingPayment::METHODS[$row->method] ?? (string) $row->method,
                'transactions' => (int) $row->transactions,
                'revenue' => (int) $row->revenue,
            ])
            ->all();

        return $this->withShares($rows, 'label');
    }

    /**
     * Mengurutkan (pendapatan terbesar dulu, lalu nama) dan menambahkan
     * persentase dalam per mil (0 sampai 1000) dari total pendapatan,
     * dibulatkan setengah ke atas tanpa float.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withShares(array $rows, string $sortKey): array
    {
        usort($rows, fn ($a, $b) => ($b['revenue'] <=> $a['revenue']) ?: strcmp((string) $a[$sortKey], (string) $b[$sortKey]));

        $total = array_sum(array_column($rows, 'revenue'));

        foreach ($rows as $index => $row) {
            $rows[$index]['share_pm'] = $total > 0 ? intdiv(2000 * $row['revenue'] + $total, 2 * $total) : 0;
        }

        return $rows;
    }

    /* ----------------------------------------------------------------
     | Ekspor CSV
     | ---------------------------------------------------------------- */

    public function filename(string $type, array $period): string
    {
        return sprintf(
            'laporan-%s-%s-%s.csv',
            $type === 'transactions' ? 'transaksi' : 'ringkasan',
            str_replace('-', '', $period['from']),
            str_replace('-', '', $period['to'])
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function download(string $type, array $filters): StreamedResponse
    {
        $period = $this->period($filters);
        $name = $this->filename($type, $period);

        if ($type === 'transactions') {
            $callback = function () use ($period) {
                @set_time_limit(300);

                $out = fopen('php://output', 'w');

                fwrite($out, "\xEF\xBB\xBF");
                $this->writeTransactionsCsv($out, $period);
                fclose($out);
            };
        } else {
            // Dihitung sebelum pengiriman dimulai agar kegagalan tetap berupa respons biasa.
            $report = $this->report($filters);

            $callback = function () use ($report) {
                $out = fopen('php://output', 'w');

                fwrite($out, "\xEF\xBB\xBF");
                $this->writeSummaryCsv($out, $report);
                fclose($out);
            };
        }

        return response()->streamDownload($callback, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param  resource  $handle */
    public function writeSummaryCsv($handle, array $report): void
    {
        $period = $report['period'];
        $summary = $report['summary'];
        $group = $period['group'];
        $groupTitle = ['day' => 'HARI', 'month' => 'BULAN', 'year' => 'TAHUN'][$group];

        $this->put($handle, ['Laporan Parkir', $this->website->site()['app_name']]);
        $this->put($handle, ['Periode', $this->dmy($period['from']) . ' - ' . $this->dmy($period['to'])]);
        $this->put($handle, ['Dibuat pada', Carbon::parse($report['generated_at'])->format('d/m/Y H:i:s')]);
        $this->blank($handle);

        $this->put($handle, ['RINGKASAN']);
        $this->put($handle, ['Kendaraan Masuk', $summary['vehicles_in']]);
        $this->put($handle, ['Kendaraan Keluar', $summary['vehicles_out']]);
        $this->put($handle, ['Karcis Dibatalkan', $summary['cancelled']]);
        $this->put($handle, ['Total Transaksi', $summary['transactions']]);
        $this->put($handle, ['Transaksi Gratis', $summary['free_transactions']]);
        $this->put($handle, ['Total Pendapatan (Rp)', $summary['revenue']]);
        $this->put($handle, ['Rata-rata per Transaksi (Rp)', $summary['average_fee']]);
        $this->blank($handle);

        $this->put($handle, ["PENDAPATAN PER {$groupTitle}"]);
        $this->put($handle, ['Periode', 'Kendaraan Masuk', 'Kendaraan Keluar', 'Transaksi', 'Pendapatan (Rp)']);

        foreach ($report['series'] as $row) {
            $this->put($handle, [$this->bucketLabel($row['key'], $group), $row['entries'], $row['exits'], $row['transactions'], $row['revenue']]);
        }

        $this->put($handle, ['TOTAL', $summary['vehicles_in'], $summary['vehicles_out'], $summary['transactions'], $summary['revenue']]);
        $this->blank($handle);

        $this->section($handle, 'PENDAPATAN PER KARYAWAN', 'Karyawan', $report['by_employee'], 'name');
        $this->section($handle, 'PENDAPATAN PER JENIS KENDARAAN', 'Jenis Kendaraan', $report['by_vehicle_type'], 'label');
        $this->section($handle, 'PENDAPATAN PER METODE PEMBAYARAN', 'Metode Pembayaran', $report['by_method'], 'label');
    }

    /**
     * Rincian per pembayaran, dibaca bertahap (keyset) agar hemat memori.
     *
     * @param  resource  $handle
     * @return int jumlah baris data yang ditulis
     */
    public function writeTransactionsCsv($handle, array $period): int
    {
        $this->put($handle, [
            'No. Transaksi', 'Waktu Bayar', 'No. Karcis', 'Nopol', 'Jenis Kendaraan', 'Petugas', 'Waktu Masuk',
            'Waktu Keluar', 'Durasi (menit)', 'Metode', 'Total (Rp)', 'Uang Diterima (Rp)', 'Kembalian (Rp)', 'Referensi',
        ]);

        $count = 0;
        $lastAt = null;
        $lastId = 0;

        while (true) {
            $query = $this->paymentRows($period);

            if ($lastAt !== null) {
                $query->where(function ($where) use ($lastAt, $lastId) {
                    $where->where('p.paid_at', '>', $lastAt)
                        ->orWhere(function ($same) use ($lastAt, $lastId) {
                            $same->where('p.paid_at', $lastAt)->where('p.id', '>', $lastId);
                        });
                });
            }

            $rows = $query->orderBy('p.paid_at')->orderBy('p.id')->limit(self::CHUNK)->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $this->put($handle, [
                    $row->payment_number,
                    $this->dateTime($row->paid_at),
                    $row->ticket_number,
                    $row->plate_number,
                    ParkingRate::VEHICLE_TYPES[$row->vehicle_type] ?? $row->vehicle_type,
                    $row->employee_name,
                    $this->dateTime($row->entry_at),
                    $this->dateTime($row->exit_at),
                    (int) $row->duration_minutes,
                    ParkingPayment::METHODS[$row->method] ?? $row->method,
                    (int) $row->amount,
                    $row->amount_received === null ? '' : (int) $row->amount_received,
                    (int) $row->change_amount,
                    $row->reference_note ?? '',
                ]);

                $count++;
            }

            $last = $rows->last();
            $lastAt = $last->paid_at;
            $lastId = (int) $last->id;

            if ($rows->count() < self::CHUNK) {
                break;
            }
        }

        return $count;
    }

    private function paymentRows(array $period): Builder
    {
        return DB::table('parking_payments as p')
            ->join('parking_transactions as t', 't.id', '=', 'p.parking_transaction_id')
            ->join('users as u', 'u.id', '=', 'p.employee_id')
            ->whereBetween('p.paid_at', [$period['start'], $period['end']])
            ->select([
                'p.id', 'p.payment_number', 'p.paid_at', 'p.method', 'p.amount', 'p.amount_received', 'p.change_amount',
                'p.reference_note', 'p.duration_minutes', 't.ticket_number', 't.plate_number', 't.vehicle_type',
                't.entry_at', 't.exit_at', 'u.name as employee_name',
            ]);
    }

    /**
     * @param  resource  $handle
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function section($handle, string $title, string $firstHeader, array $rows, string $nameKey): void
    {
        $this->put($handle, [$title]);
        $this->put($handle, [$firstHeader, 'Transaksi', 'Pendapatan (Rp)', 'Persentase (%)']);

        foreach ($rows as $row) {
            $this->put($handle, [$row[$nameKey], $row['transactions'], $row['revenue'], $this->percentText($row['share_pm'])]);
        }

        $this->blank($handle);
    }

    /**
     * Menulis satu baris CSV (pemisah titik koma). Sel teks yang diawali karakter
     * rumus diberi awalan ' agar Excel tidak menjalankannya.
     *
     * @param  resource  $handle
     * @param  array<int, mixed>  $cells
     */
    private function put($handle, array $cells): void
    {
        fputcsv($handle, array_map([$this, 'cell'], $cells), ';', '"', '');
    }

    /** @param  resource  $handle */
    private function blank($handle): void
    {
        fwrite($handle, "\n");
    }

    private function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], self::FORMULA_PREFIXES, true)) {
            return "'" . $value;
        }

        return $value;
    }

    private function percentText(int $perMille): string
    {
        return intdiv($perMille, 10) . ',' . ($perMille % 10);
    }

    private function bucketLabel(string $key, string $group): string
    {
        $parts = explode('-', $key);

        return match ($group) {
            'day' => "{$parts[2]}/{$parts[1]}/{$parts[0]}",
            'month' => "{$parts[1]}/{$parts[0]}",
            default => $key,
        };
    }

    private function dmy(string $date): string
    {
        return Carbon::createFromFormat('Y-m-d', $date)->format('d/m/Y');
    }

    private function dateTime(?string $value): string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y H:i:s') : '';
    }

    private function day(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date, config('app.timezone'))->startOfDay();
    }
}
