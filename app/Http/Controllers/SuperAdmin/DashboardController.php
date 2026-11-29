<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\AdminDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, AdminDashboardService $service): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,14,30'],
        ]);

        return response()->json(
            $service->build((int) ($validated['days'] ?? AdminDashboardService::DEFAULT_RANGE))
        );
    }
}
