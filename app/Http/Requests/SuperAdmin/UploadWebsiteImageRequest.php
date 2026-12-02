<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class UploadWebsiteImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $min = $this->route('kind') === 'favicon' ? 32 : 64;

        return [
            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                "dimensions:min_width={$min},min_height={$min},max_width=3000,max_height=3000",
            ],
        ];
    }

    public function messages(): array
    {
        $min = $this->route('kind') === 'favicon' ? 32 : 64;

        return [
            'image.image' => 'File harus berupa gambar PNG, JPG, atau WebP. SVG tidak diizinkan.',
            'image.mimes' => 'File harus berformat PNG, JPG, atau WebP. SVG tidak diizinkan.',
            'image.max' => 'Ukuran gambar maksimal 2 MB.',
            'image.dimensions' => "Dimensi gambar harus antara {$min}x{$min} dan 3000x3000 piksel.",
        ];
    }

    public function attributes(): array
    {
        return ['image' => 'gambar'];
    }
}
