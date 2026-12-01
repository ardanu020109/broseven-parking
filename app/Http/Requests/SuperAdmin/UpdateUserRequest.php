<?php

namespace App\Http\Requests\SuperAdmin;

use App\Models\User;
use App\Support\AccountInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(AccountInput::clean($this->only(['name', 'email', 'phone'])));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => [
                'required', 'string', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore((int) $this->route('id')),
            ],
            'phone' => ['nullable', 'string', 'regex:' . AccountInput::PHONE_PATTERN],
            'role' => ['sometimes', 'string', Rule::in(array_keys(User::ROLES))],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Format nomor telepon tidak valid. Contoh: 081234567890.',
            'role.in' => 'Role tidak valid.',
        ];
    }
}
