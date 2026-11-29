<?php

namespace App\Http\Requests\Employee;

use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEntryRequest extends FormRequest
{
    /** Panjang nomor polisi setelah spasi dan tanda hubung dibuang. */
    public const PLATE_MIN = 3;

    public const PLATE_MAX = 12;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];

        $plate = $this->input('plate_number');

        if (is_string($plate)) {
            $clean['plate_number'] = strtoupper(trim((string) preg_replace('/\s+/', ' ', $plate)));
        }

        $type = $this->input('vehicle_type');

        if (is_string($type)) {
            $clean['vehicle_type'] = strtolower(trim($type));
        }

        $note = $this->input('vehicle_note');

        if (is_string($note)) {
            // Karakter kontrol (baris baru, tab, dll.) diganti spasi.
            $note = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note));
            $clean['vehicle_note'] = $note === '' ? null : $note;
        }

        $this->merge($clean);
    }

    public function rules(): array
    {
        return [
            'plate_number' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9 \-]*$/'],
            'vehicle_type' => ['required', 'string', Rule::in(array_keys(ParkingRate::VEHICLE_TYPES))],
            'vehicle_note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->has('plate_number')) {
                return;
            }

            $normalized = ParkingTransaction::normalizePlate((string) $this->input('plate_number'));
            $length = strlen($normalized);

            if ($length < self::PLATE_MIN || $length > self::PLATE_MAX) {
                $validator->errors()->add(
                    'plate_number',
                    sprintf(
                        'Nomor polisi harus terdiri dari %d sampai %d huruf dan angka (tanpa spasi dan tanda hubung).',
                        self::PLATE_MIN,
                        self::PLATE_MAX
                    )
                );

                return;
            }

            if (! preg_match('/[A-Z]/', $normalized) || ! preg_match('/[0-9]/', $normalized)) {
                $validator->errors()->add('plate_number', 'Nomor polisi harus memuat huruf dan angka, contoh: DD 1234 AB.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'plate_number.regex' => 'Nomor polisi hanya boleh berisi huruf, angka, spasi, dan tanda hubung.',
            'vehicle_type.in' => 'Jenis kendaraan tidak valid.',
        ];
    }

    public function attributes(): array
    {
        return [
            'plate_number' => 'nomor polisi',
            'vehicle_type' => 'jenis kendaraan',
            'vehicle_note' => 'keterangan kendaraan',
        ];
    }
}
