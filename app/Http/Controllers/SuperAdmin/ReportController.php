<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\ReportFilterRequest;
use App\Models\ActivityLog;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(ReportFilterRequest $request, ReportService $reports): JsonResponse
    {
        return response()->json($reports->report($request->filters()));
    }

    /** Ekspor CSV. Tindakan ini dicatat di log aktivitas. */
    public function export(ReportFilterRequest $request, ReportService $reports): StreamedResponse
    {
        $filters = $request->filters();
        $type = $filters['type'] ?? 'summary';
        $period = $reports->period($filters);

        $properties = ['type' => $type, 'from' => $period['from'], 'to' => $period['to']];

        if ($type === 'transactions') {
            $rows = $reports->paymentCount($period);

            if ($rows > $reports->exportLimit()) {
                throw ValidationException::withMessages([
                    'date_from' => sprintf(
                        'Rincian transaksi terlalu banyak untuk diekspor (%s baris, maksimal %s). Persempit rentang tanggal.',
                        number_format($rows, 0, ',', '.'),
                        number_format($reports->exportLimit(), 0, ',', '.')
                    ),
                ]);
            }

            $properties['rows'] = $rows;
        }

        $format = fn (string $date) => Carbon::createFromFormat('Y-m-d', $date)->format('d/m/Y');

        ActivityLog::record(
            'report.exported',
            sprintf(
                'Laporan %s diekspor (%s - %s)',
                $type === 'transactions' ? 'rincian transaksi' : 'ringkasan',
                $format($period['from']),
                $format($period['to'])
            ),
            null,
            $properties,
            $request->user()
        );

        return $reports->download($type, $filters);
    }
}
