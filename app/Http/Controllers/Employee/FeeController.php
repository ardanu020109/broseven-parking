<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\SimulateFeeRequest;
use App\Models\ParkingTransaction;
use App\Services\ParkingFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeController extends Controller
{
    /**
     * Simulasi biaya dengan nilai tarif apa pun (termasuk yang belum disimpan).
     * Hanya perhitungan, tidak menyentuh data.
     */
    public function simulate(SimulateFeeRequest $request, ParkingFeeService $fees): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'results' => $fees->previews(
                (int) $data['rate_per_hour'],
                (int) $data['minimum_fee'],
                (int) $data['grace_period_minutes'],
                (int) $data['rounding_minutes'],
                $data['durations']
            ),
        ]);
    }

    /**
     * Perkiraan biaya sampai saat ini untuk karcis AKTIF milik karyawan yang login,
     * dihitung dari snapshot tarif pada karcis. Karcis milik orang lain, atau yang
     * sudah tidak aktif, dijawab 404.
     */
    public function ticket(Request $request, string $id, ParkingFeeService $fees): JsonResponse
    {
        $ticket = ParkingTransaction::query()
            ->where('employee_id', $request->user()->id)
            ->active()
            ->whereKey((int) $id)
            ->first();

        if (! $ticket) {
            abort(404, 'Karcis aktif tidak ditemukan.');
        }

        return response()->json([
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
            ],
            'fee' => $fees->forTransaction($ticket),
        ]);
    }
}
