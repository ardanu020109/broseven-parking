<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class SummaryController extends Controller
{
    /** Data ringan untuk badge sidebar super admin. */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'pending_users' => User::query()->employees()->pending()->count(),
        ]);
    }
}
