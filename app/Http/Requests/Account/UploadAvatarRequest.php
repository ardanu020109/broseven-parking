<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;

class UploadAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'avatar' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                'dimensions:min_width=64,min_height=64,max_width=3000,max_height=3000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'avatar.image' => 'Foto harus berupa gambar JPG, PNG, atau WebP.',
            'avatar.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
            'avatar.max' => 'Ukuran foto maksimal 2 MB.',
            'avatar.dimensions' => 'Dimensi foto harus antara 64x64 dan 3000x3000 piksel.',
        ];
    }

    public function attributes(): array
    {
        return ['avatar' => 'foto profil'];
    }
}
