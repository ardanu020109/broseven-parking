<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\UpdateTicketFormatRequest;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;

class TicketFormatController extends Controller
{
    public function show(TicketService $service): JsonResponse
    {
        return response()->json($service->format());
    }

    public function update(UpdateTicketFormatRequest $request, TicketService $service): JsonResponse
    {
        $data = $request->validated();

        $service->updateFormat(
            $request->user(),
            $data['prefix'],
            (int) $data['digits'],
            (int) $data['next_number']
        );

        return response()->json($service->format());
    }
}
