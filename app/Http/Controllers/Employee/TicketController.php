<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\ParkingSetting;
use App\Models\ParkingTransaction;
use App\Services\TicketService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    private const PER_PAGE = 10;

    private const DEFAULT_FOOTER = 'Simpan karcis ini. Karcis hilang dapat dikenakan denda sesuai ketentuan.';

    /** Daftar karcis AKTIF milik karyawan yang login (yang paling lama parkir di atas). */
    public function index(Request $request): JsonResponse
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
                ->map(fn (ParkingTransaction $t) => $this->summary($t, $now))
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
    public function show(Request $request, string $id, TicketService $tickets): JsonResponse
    {
        $ticket = ParkingTransaction::query()
            ->with(['location:id,name,address,phone', 'employee:id,name'])
            ->where('employee_id', $request->user()->id)
            ->whereKey((int) $id)
            ->first();

        if (! $ticket) {
            abort(404, 'Karcis tidak ditemukan.');
        }

        return response()->json([
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'qr_payload' => $tickets->qrPayload($ticket->qr_token),
                'plate_number' => $ticket->plate_number,
                'vehicle_type' => $ticket->vehicle_type,
                'vehicle_type_label' => $ticket->vehicle_type_label,
                'vehicle_note' => $ticket->vehicle_note,
                'entry_at' => $ticket->entry_at?->toIso8601String(),
                'exit_at' => $ticket->exit_at?->toIso8601String(),
                'ticket_status' => $ticket->ticket_status,
                'payment_status' => $ticket->payment_status,
                'employee_name' => $ticket->employee?->name,
                'location' => $ticket->location ? [
                    'name' => $ticket->location->name,
                    'address' => $ticket->location->address,
                    'phone' => $ticket->location->phone,
                ] : null,
                'rate' => [
                    'per_hour' => $ticket->rate_per_hour,
                    'minimum_fee' => $ticket->minimum_fee,
                    'grace_period_minutes' => $ticket->grace_period_minutes,
                    'rounding_minutes' => $ticket->rounding_minutes,
                ],
                'footer_note' => (string) ParkingSetting::getValue('receipt_footer_note', self::DEFAULT_FOOTER),
            ],
        ]);
    }

    /** @return array<string, mixed> Ringkasan untuk daftar. Sengaja tanpa token QR. */
    private function summary(ParkingTransaction $t, CarbonInterface $now): array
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
            'ticket_status' => $t->ticket_status,
            'payment_status' => $t->payment_status,
        ];
    }
}
