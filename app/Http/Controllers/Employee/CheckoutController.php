<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    /**
     * Memeriksa karcis dari hasil pindai QR. Memakai POST agar token tidak muncul
     * di URL maupun log akses. Hanya karcis milik karyawan yang login.
     */
    public function scan(Request $request, TicketService $tickets, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:200'],
        ]);

        $token = $tickets->extractToken($validated['code']);

        if ($token === null) {
            throw ValidationException::withMessages([
                'code' => 'QR Code tidak dikenali. Pastikan yang dipindai adalah QR Code karcis BroSeven! Parking.',
            ]);
        }

        return response()->json($payments->checkoutByToken($request->user(), $token));
    }

    /** Memeriksa karcis yang dipilih dari daftar (tanpa QR). Hanya milik karyawan yang login. */
    public function ticket(Request $request, string $id, PaymentService $payments): JsonResponse
    {
        return response()->json($payments->checkoutByTicket($request->user(), (int) $id));
    }
}
