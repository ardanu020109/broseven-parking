<?php

namespace App\Http\Requests\Employee;

use App\Services\ParkingFeeService;
use Illuminate\Foundation\Http\FormRequest;

class SimulateFeeRequest extends FormRequest
{
    /** Durasi simulasi maksimal: 1 tahun (dalam menit). */
    public const MAX_MINUTES = 525600;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ParkingFeeService::valueRules() + [
            'durations' => ['required', 'array', 'min:1', 'max:6'],
            'durations.*' => ['required', 'integer', 'min:0', 'max:' . self::MAX_MINUTES],
        ];
    }

    public function messages(): array
    {
        return [
            'rounding_minutes.in' => 'Pembulatan durasi harus salah satu dari: 1, 5, 10, 15, 30, atau 60 menit.',
        ];
    }

    public function attributes(): array
    {
        return [
            'rate_per_hour' => 'tarif per jam',
            'minimum_fee' => 'tarif minimum',
            'grace_period_minutes' => 'toleransi',
            'rounding_minutes' => 'pembulatan durasi',
            'durations' => 'durasi',
            'durations.*' => 'durasi',
        ];
    }
}
