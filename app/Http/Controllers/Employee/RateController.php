<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\UpdateRateRequest;
use App\Models\ParkingRate;
use App\Models\ParkingRateHistory;
use App\Services\ParkingRateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RateController extends Controller
{
    /** Tarif berlaku, perubahan terjadwal, dan contoh biaya untuk semua jenis kendaraan. */
    public function index(ParkingRateService $rates): JsonResponse
    {
        return response()->json($rates->overview());
    }

    /** Membuat versi tarif baru untuk satu jenis kendaraan (berlaku sekarang atau dijadwalkan). */
    public function update(UpdateRateRequest $request, string $vehicleType, ParkingRateService $rates): JsonResponse
    {
        $this->ensureVehicleType($vehicleType);

        $data = $request->validated();

        $card = $rates->change(
            $request->user(),
            $vehicleType,
            [
                'rate_per_hour' => (int) $data['rate_per_hour'],
                'minimum_fee' => (int) $data['minimum_fee'],
                'grace_period_minutes' => (int) $data['grace_period_minutes'],
                'rounding_minutes' => (int) $data['rounding_minutes'],
            ],
            $request->effectiveFrom()
        );

        return response()->json(['rate' => $card]);
    }

    public function cancelPending(Request $request, string $vehicleType, ParkingRateService $rates): JsonResponse
    {
        $this->ensureVehicleType($vehicleType);

        return response()->json(['rate' => $rates->cancelPending($request->user(), $vehicleType)]);
    }

    /** Riwayat perubahan tarif (terbaru di atas). */
    public function history(Request $request, ParkingRateService $rates): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_type' => ['nullable', 'string', Rule::in(array_keys(ParkingRate::VEHICLE_TYPES))],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $rates->history($validated['vehicle_type'] ?? null);

        return response()->json([
            'items' => $paginator->getCollection()
                ->map(fn (ParkingRateHistory $history) => $rates->presentHistory($history))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    private function ensureVehicleType(string $vehicleType): void
    {
        abort_unless(
            array_key_exists($vehicleType, ParkingRate::VEHICLE_TYPES),
            404,
            'Jenis kendaraan tidak ditemukan.'
        );
    }
}
