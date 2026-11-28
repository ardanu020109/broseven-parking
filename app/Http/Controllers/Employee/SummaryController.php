<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\ParkingTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SummaryController extends Controller
{
    /** Data ringan untuk badge sidebar karyawan (khusus karcis miliknya sendiri). */
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'active_tickets' => ParkingTransaction::query()
                ->active()
                ->where('employee_id', $request->user()->id)
                ->count(),
        ]);
    }
}
