<?php

namespace App\Http\Requests\SuperAdmin;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:50'],
            'role' => ['nullable', 'string', Rule::in(array_keys(User::ROLES))],
            'status' => ['nullable', 'string', Rule::in(array_keys(User::STATUSES))],
            'per_page' => ['nullable', 'integer', Rule::in(UserManagementService::PER_PAGE_OPTIONS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, mixed> Filter yang terisi saja. */
    public function filters(): array
    {
        return array_filter($this->validated(), fn ($value) => $value !== null && $value !== '');
    }

    public function messages(): array
    {
        return ['per_page.in' => 'Jumlah per halaman harus 10, 25, atau 50.'];
    }

    public function attributes(): array
    {
        return [
            'search' => 'pencarian',
            'role' => 'role',
            'status' => 'status akun',
            'per_page' => 'jumlah per halaman',
            'page' => 'halaman',
        ];
    }
}
