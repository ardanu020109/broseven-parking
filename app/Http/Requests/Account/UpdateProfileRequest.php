<?php

namespace App\Http\Requests\Account;

use App\Support\AccountInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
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
        $user = $this->user();

        return [
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'regex:' . AccountInput::PHONE_PATTERN],
            // Mengganti email mewajibkan password saat ini.
            'current_password' => [
                Rule::requiredIf(fn () => is_string($this->input('email')) && $this->input('email') !== $user->email),
                'nullable',
                'string',
                'current_password',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Format nomor telepon tidak valid. Contoh: 081234567890.',
            'current_password.required' => 'Password saat ini wajib diisi untuk mengganti email.',
        ];
    }

    public function attributes(): array
    {
        return ['current_password' => 'password saat ini'];
    }
}
