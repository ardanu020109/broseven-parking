<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\EmployeeDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, EmployeeDashboardService $service): JsonResponse
    {
        // Pemilik data selalu pengguna yang sedang login, bukan input dari request.
        return response()->json($service->build($request->user()));
    }
}
