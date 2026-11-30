<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StorePaymentRequest;
use App\Models\ParkingPayment;
use App\Services\PaymentService;
use App\Services\PrintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /**
     * Membayar dan mengeluarkan kendaraan. Karyawan, waktu, nomor transaksi,
     * dan seluruh perhitungan ditentukan server; klien hanya mengirim pilihan
     * dan total yang dilihat kasir.
     */
    public function store(StorePaymentRequest $request, PaymentService $payments, PrintService $prints): JsonResponse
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

        return response()->json(['payment' => $this->detail($payments, $prints, $payment)], 201);
    }

    /** Detail pembayaran. Hanya pembayaran yang dicatat oleh karyawan yang login. */
    public function show(Request $request, string $id, PaymentService $payments, PrintService $prints): JsonResponse
    {
        $payment = $payments->findOwned($request->user(), (int) $id);

        return response()->json(['payment' => $this->detail($payments, $prints, $payment)]);
    }

    /** @return array<string, mixed> */
    private function detail(PaymentService $payments, PrintService $prints, ParkingPayment $payment): array
    {
        return $payments->presentPayment($payment) + [
            'print_count' => $prints->count(PrintService::TYPE_RECEIPT, $payment),
        ];
    }
}
