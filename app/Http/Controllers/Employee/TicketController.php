<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Resources\TicketDetailResource;
use App\Models\ParkingTransaction;
use App\Services\ParkingFeeService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    private const PER_PAGE = 10;

    /** Daftar karcis AKTIF milik karyawan yang login (yang paling lama parkir di atas). */
    public function index(Request $request, ParkingFeeService $fees): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $now = now();

        $paginator = ParkingTransaction::query()
            ->where('employee_id', $request->user()->id)
            ->active()
            ->search($validated['search'] ?? null)
            ->orderBy('entry_at')
            ->orderBy('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'items' => $paginator->getCollection()
                ->map(fn (ParkingTransaction $t) => $this->summary($t, $now, $fees))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * Detail satu karcis, termasuk isi QR. Hanya pemilik karcis yang boleh melihatnya.
     * Karcis milik orang lain dijawab 404 (tidak membocorkan bahwa karcis itu ada).
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $ticket = ParkingTransaction::query()
            ->where('employee_id', $request->user()->id)
            ->whereKey((int) $id)
            ->first();

        if (! $ticket) {
            abort(404, 'Karcis tidak ditemukan.');
        }

        return response()->json([
            'ticket' => (new TicketDetailResource($ticket))->resolve(),
        ]);
    }

    /** @return array<string, mixed> Ringkasan untuk daftar. Sengaja tanpa token QR. */
    private function summary(ParkingTransaction $t, CarbonInterface $now, ParkingFeeService $fees): array
    {
        return [
            'id' => $t->id,
            'ticket_number' => $t->ticket_number,
            'plate_number' => $t->plate_number,
            'vehicle_type' => $t->vehicle_type,
            'vehicle_type_label' => $t->vehicle_type_label,
            'entry_at' => $t->entry_at?->toIso8601String(),
            'duration_minutes' => max(0, intdiv($now->getTimestamp() - $t->entry_at->getTimestamp(), 60)),
            'rate_per_hour' => $t->rate_per_hour,
            'estimated_fee' => $fees->forTransaction($t, $now)['total_fee'],
            'ticket_status' => $t->ticket_status,
            'payment_status' => $t->payment_status,
        ];
    }
}
