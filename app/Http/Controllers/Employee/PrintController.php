<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Services\PrintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrintController extends Controller
{
    /** Lebar kertas bawaan (dipakai jika perangkat belum pernah memilih). */
    public function settings(PrintService $prints): JsonResponse
    {
        return response()->json([
            'paper_width' => $prints->paperWidth(),
            'paper_options' => PrintService::PAPER_WIDTHS,
        ]);
    }

    /**
     * Mencatat bahwa karcis atau struk dicetak. Hanya data milik karyawan yang
     * login; data milik orang lain dijawab 404.
     */
    public function store(Request $request, PrintService $prints): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(PrintService::TYPES)],
            'id' => ['required', 'integer', 'min:1'],
            'paper' => ['required', 'string', Rule::in(PrintService::PAPER_WIDTHS)],
        ]);

        $owner = $request->user()->id;

        $subject = $data['type'] === PrintService::TYPE_RECEIPT
            ? ParkingPayment::query()->where('employee_id', $owner)->whereKey((int) $data['id'])->first()
            : ParkingTransaction::query()->where('employee_id', $owner)->whereKey((int) $data['id'])->first();

        abort_unless($subject, 404, 'Data yang akan dicetak tidak ditemukan.');

        return response()->json($prints->record($request->user(), $data['type'], $subject, $data['paper']), 201);
    }
}
