<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StoreEntryRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Services\ParkingService;
use Illuminate\Http\JsonResponse;

class EntryController extends Controller
{
    /** Jenis kendaraan beserta tarif yang berlaku saat ini (untuk form kendaraan masuk). */
    public function options(): JsonResponse
    {
        $location = ParkingLocation::default();

        $types = collect(ParkingRate::VEHICLE_TYPES)
            ->map(function (string $label, string $value) {
                $rate = ParkingRate::currentFor($value);

                return [
                    'value' => $value,
                    'label' => $label,
                    'available' => $rate !== null,
                    'rate' => $rate ? [
                        'per_hour' => $rate->rate_per_hour,
                        'minimum_fee' => $rate->minimum_fee,
                        'grace_period_minutes' => $rate->grace_period_minutes,
                        'rounding_minutes' => $rate->rounding_minutes,
                    ] : null,
                ];
            })
            ->values();

        return response()->json([
            'location' => $location ? [
                'name' => $location->name,
                'address' => $location->address,
            ] : null,
            'vehicle_types' => $types,
        ]);
    }

    /**
     * Menerbitkan karcis. Hanya plate_number, vehicle_type, dan vehicle_note yang
     * dibaca dari input. Karyawan, waktu masuk, status, tarif, nomor karcis, dan
     * token QR selalu ditentukan oleh server.
     */
    public function store(StoreEntryRequest $request, ParkingService $parking): JsonResponse
    {
        $data = $request->validated();

        $ticket = $parking->checkIn(
            $request->user(),
            $data['plate_number'],
            $data['vehicle_type'],
            $data['vehicle_note'] ?? null
        );

        return response()->json([
            'ticket' => (new TicketDetailResource($ticket))->resolve(),
        ], 201);
    }
}
