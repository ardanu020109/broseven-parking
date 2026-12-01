<?php

namespace App\Http\Requests\SuperAdmin;

use App\Services\UserManagementService;
use Illuminate\Foundation\Http\FormRequest;

class RejectUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $reason = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $reason));

            $this->merge(['reason' => $reason === '' ? null : $reason]);
        }
    }

    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:' . UserManagementService::REASON_MAX],
        ];
    }

    public function attributes(): array
    {
        return ['reason' => 'alasan penolakan'];
    }
}
