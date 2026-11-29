<?php

namespace App\Http\Requests\Employee;

use App\Services\TicketService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateTicketFormatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $prefix = $this->input('prefix');

        if (is_string($prefix)) {
            $this->merge(['prefix' => strtoupper(trim($prefix))]);
        }
    }

    public function rules(): array
    {
        return [
            'prefix' => ['required', 'string', 'regex:' . TicketService::PREFIX_PATTERN],
            'digits' => ['required', 'integer', 'between:' . TicketService::MIN_DIGITS . ',' . TicketService::MAX_DIGITS],
            'next_number' => ['required', 'integer', 'min:1', 'max:9999999999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->hasAny(['digits', 'next_number'])) {
                return;
            }

            $digits = (int) $this->input('digits');
            $capacity = (10 ** $digits) - 1;

            if ((int) $this->input('next_number') > $capacity) {
                $validator->errors()->add(
                    'next_number',
                    "Nomor berikutnya tidak boleh lebih dari {$capacity} untuk {$digits} digit."
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'prefix.regex' => 'Prefix hanya boleh berisi huruf, angka, dan tanda hubung (maksimal 10 karakter, tanpa spasi).',
            'digits.between' => 'Jumlah digit harus antara :min sampai :max.',
        ];
    }

    public function attributes(): array
    {
        return [
            'prefix' => 'prefix',
            'digits' => 'jumlah digit',
            'next_number' => 'nomor berikutnya',
        ];
    }
}
