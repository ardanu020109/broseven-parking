<?php

namespace App\Http\Requests;

use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Services\TransactionHistoryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TransactionFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:50'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'ticket_status' => ['nullable', 'string', Rule::in(array_keys(ParkingTransaction::TICKET_STATUSES))],
            'payment_status' => ['nullable', 'string', Rule::in(array_keys(ParkingTransaction::PAYMENT_STATUSES))],
            'vehicle_type' => ['nullable', 'string', Rule::in(array_keys(ParkingRate::VEHICLE_TYPES))],
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in(TransactionHistoryService::PER_PAGE_OPTIONS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->hasAny(['date_from', 'date_to'])) {
                return;
            }

            $from = $this->input('date_from');
            $to = $this->input('date_to');

            // Format yyyy-mm-dd bisa dibandingkan sebagai teks.
            if ($from && $to && $to < $from) {
                $validator->errors()->add('date_to', 'Tanggal akhir tidak boleh sebelum tanggal awal.');
            }
        });
    }

    /** @return array<string, mixed> Filter yang terisi saja. */
    public function filters(): array
    {
        return array_filter($this->validated(), fn ($value) => $value !== null && $value !== '');
    }

    public function messages(): array
    {
        return [
            'date_from.date_format' => 'Format tanggal awal tidak valid. Gunakan yyyy-mm-dd.',
            'date_to.date_format' => 'Format tanggal akhir tidak valid. Gunakan yyyy-mm-dd.',
            'per_page.in' => 'Jumlah per halaman harus 10, 25, atau 50.',
        ];
    }

    public function attributes(): array
    {
        return [
            'search' => 'pencarian',
            'date_from' => 'tanggal awal',
            'date_to' => 'tanggal akhir',
            'ticket_status' => 'status karcis',
            'payment_status' => 'status pembayaran',
            'vehicle_type' => 'jenis kendaraan',
            'employee_id' => 'petugas',
            'per_page' => 'jumlah per halaman',
            'page' => 'halaman',
        ];
    }
}
