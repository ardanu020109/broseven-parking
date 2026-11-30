<?php

namespace App\Http\Requests\Employee;

use App\Models\ParkingPayment;
use App\Services\ParkingFeeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];

        $method = $this->input('method');

        if (is_string($method)) {
            $clean['method'] = strtolower(trim($method));
        }

        $note = $this->input('reference_note');

        if (is_string($note)) {
            // Karakter kontrol (baris baru, tab, dll.) diganti spasi.
            $note = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note));
            $clean['reference_note'] = $note === '' ? null : $note;
        }

        $this->merge($clean);
    }

    public function rules(): array
    {
        $max = ParkingFeeService::MAX_FEE;

        return [
            'ticket_id' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'string', Rule::in(array_keys(ParkingPayment::METHODS))],
            // Total yang dilihat kasir; server menolak jika hitungan terbarunya berbeda.
            'expected_amount' => ['required', 'integer', 'min:0', "max:{$max}"],
            'amount_received' => ['nullable', 'integer', 'min:0', "max:{$max}"],
            'reference_note' => ['nullable', 'string', 'max:255', 'required_if:method,other'],
        ];
    }

    public function messages(): array
    {
        return [
            'method.in' => 'Metode pembayaran tidak valid.',
            'reference_note.required_if' => 'Keterangan wajib diisi untuk metode pembayaran lainnya.',
        ];
    }

    public function attributes(): array
    {
        return [
            'ticket_id' => 'karcis',
            'method' => 'metode pembayaran',
            'expected_amount' => 'total tagihan',
            'amount_received' => 'uang yang diterima',
            'reference_note' => 'keterangan',
        ];
    }
}
