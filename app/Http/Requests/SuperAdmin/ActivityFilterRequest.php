<?php

namespace App\Http\Requests\SuperAdmin;

use App\Services\ActivityService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ActivityFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:50'],
            'category' => ['nullable', 'string', Rule::in(array_keys(ActivityService::CATEGORIES))],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', Rule::in(ActivityService::PER_PAGE_OPTIONS)],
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
            'category' => 'kategori',
            'user_id' => 'pengguna',
            'date_from' => 'tanggal awal',
            'date_to' => 'tanggal akhir',
            'per_page' => 'jumlah per halaman',
            'page' => 'halaman',
        ];
    }
}
