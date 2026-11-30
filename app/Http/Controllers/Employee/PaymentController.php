<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StorePaymentRequest;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /**
     * Membayar dan mengeluarkan kendaraan. Karyawan, waktu, nomor transaksi,
     * dan seluruh perhitungan ditentukan server; klien hanya mengirim pilihan
     * dan total yang dilihat kasir.
     */
    public function store(StorePaymentRequest $request, PaymentService $payments): JsonResponse
    {
        $data = $request->validated();

        $payment = $payments->pay(
            $request->user(),
            (int) $data['ticket_id'],
            $data['method'],
            (int) $data['expected_amount'],
            isset($data['amount_received']) ? (int) $data['amount_received'] : null,
            $data['reference_note'] ?? null
        );

        return response()->json(['payment' => $payments->presentPayment($payment)], 201);
    }

    /** Detail pembayaran. Hanya pembayaran yang dicatat oleh karyawan yang login. */
    public function show(Request $request, string $id, PaymentService $payments): JsonResponse
    {
        $payment = $payments->findOwned($request->user(), (int) $id);

        return response()->json(['payment' => $payments->presentPayment($payment)]);
    }
}
