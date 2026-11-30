<?php

namespace App\Http\Requests\Employee;

use App\Services\ParkingFeeService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ParkingFeeService::valueRules() + [
            // Format: Y-m-d H:i (zona waktu aplikasi). Kosong berarti berlaku sekarang.
            'effective_from' => ['nullable', 'string', 'date_format:Y-m-d H:i'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->has('effective_from')) {
                return;
            }

            $at = $this->effectiveFrom();

            if ($at === null) {
                return;
            }

            if ($at->lessThan(now()->startOfMinute())) {
                $validator->errors()->add('effective_from', 'Tanggal berlaku tidak boleh di masa lalu.');
            } elseif ($at->greaterThan(now()->addYear())) {
                $validator->errors()->add('effective_from', 'Tanggal berlaku maksimal 1 tahun ke depan.');
            }
        });
    }

    /** Waktu mulai berlaku, atau null jika tidak diisi (berarti sekarang). */
    public function effectiveFrom(): ?Carbon
    {
        $value = $this->input('effective_from');

        if (! is_string($value) || $value === '') {
            return null;
        }

        $at = Carbon::createFromFormat('Y-m-d H:i:s', $value . ':00', config('app.timezone'));

        return $at === false ? null : $at;
    }

    public function messages(): array
    {
        return [
            'effective_from.date_format' => 'Format tanggal berlaku tidak valid. Gunakan dd/mm/yyyy HH:mm.',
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
            'effective_from' => 'tanggal berlaku',
        ];
    }
}
