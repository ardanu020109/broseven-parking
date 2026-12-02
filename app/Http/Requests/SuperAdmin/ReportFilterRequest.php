<?php

namespace App\Http\Requests\SuperAdmin;

use App\Services\ReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'preset' => ['nullable', 'string', Rule::in(ReportService::PRESETS)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'group' => ['nullable', 'string', Rule::in(['auto', ...ReportService::GROUPS])],
            'type' => ['nullable', 'string', Rule::in(ReportService::EXPORT_TYPES)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $input = array_filter(
                $this->only(['preset', 'date_from', 'date_to', 'group']),
                fn ($value) => $value !== null && $value !== ''
            );

            $preset = $input['preset'] ?? 'month';

            if ($preset === 'custom') {
                foreach (['date_from' => 'tanggal awal', 'date_to' => 'tanggal akhir'] as $field => $label) {
                    if (! isset($input[$field])) {
                        $validator->errors()->add($field, "Rentang kustom memerlukan {$label}.");
                    }
                }

                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
            }

            $period = app(ReportService::class)->period($input);

            if ($period['to'] < $period['from']) {
                $validator->errors()->add('date_to', 'Tanggal akhir tidak boleh sebelum tanggal awal.');

                return;
            }

            if ($preset === 'custom' && $period['to'] > now()->toDateString()) {
                $validator->errors()->add('date_to', 'Tanggal akhir tidak boleh setelah hari ini.');

                return;
            }

            if ($period['days'] > ReportService::MAX_DAYS) {
                $validator->errors()->add('date_to', sprintf('Rentang laporan maksimal %d hari (sekitar 5 tahun).', ReportService::MAX_DAYS));

                return;
            }

            if (($input['group'] ?? null) === 'day' && $period['days'] > ReportService::DAY_GROUP_MAX_DAYS) {
                $validator->errors()->add('group', sprintf('Pengelompokan per hari hanya untuk rentang maksimal %d hari.', ReportService::DAY_GROUP_MAX_DAYS));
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
            'preset.in' => 'Pilihan periode tidak valid.',
            'group.in' => 'Pengelompokan harus auto, day, month, atau year.',
            'type.in' => 'Jenis ekspor harus summary atau transactions.',
        ];
    }

    public function attributes(): array
    {
        return [
            'preset' => 'periode',
            'date_from' => 'tanggal awal',
            'date_to' => 'tanggal akhir',
            'group' => 'pengelompokan',
            'type' => 'jenis ekspor',
        ];
    }
}
