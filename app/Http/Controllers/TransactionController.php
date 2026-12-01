<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransactionFilterRequest;
use App\Services\TransactionHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    /** Daftar transaksi sesuai hak akses pengguna yang login. */
    public function index(TransactionFilterRequest $request, TransactionHistoryService $history): JsonResponse
    {
        return response()->json($history->paginate($request->user(), $request->filters()));
    }

    /** Detail transaksi. Transaksi di luar hak akses dijawab 404. */
    public function show(Request $request, string $id, TransactionHistoryService $history): JsonResponse
    {
        $transaction = $history->find($request->user(), (int) $id);

        abort_unless($transaction, 404, 'Transaksi tidak ditemukan.');

        return response()->json([
            'transaction' => $history->presentDetail($transaction, $request->user()),
        ]);
    }
}
