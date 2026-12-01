<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\ActivityFilterRequest;
use App\Services\ActivityService;
use Illuminate\Http\JsonResponse;

class ActivityController extends Controller
{
    public function index(ActivityFilterRequest $request, ActivityService $activities): JsonResponse
    {
        return response()->json($activities->paginate($request->filters()));
    }
}
