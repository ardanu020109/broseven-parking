<?php

namespace App\Http\Requests\SuperAdmin;

use App\Services\WebsiteSettingsService;
use App\Support\WebsiteInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWebsiteSettingsRequest extends FormRequest
{
    private const SINGLE_LINE = [
        'app_name', 'company_name', 'address', 'phone', 'email', 'contact_note', 'location_name',
        'maps_url', 'hero_badge', 'hero_title', 'rates_note', 'footer_text',
    ];

    private const MULTI_LINE = ['hero_description', 'location_note'];

    private const ITEM_LINES = ['icon', 'title', 'label', 'hours', 'question'];

    private const ITEM_BLOCKS = ['description', 'answer'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $input = $this->all();
        $clean = [];

        foreach (self::SINGLE_LINE as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = WebsiteInput::line($input[$key]);
            }
        }

        foreach (self::MULTI_LINE as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = WebsiteInput::block($input[$key]);
            }
        }

        foreach (array_keys(WebsiteSettingsService::LIST_FIELDS) as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $items = $input[$key];

            if (is_array($items)) {
                $items = array_values(array_map(
                    fn ($item) => is_array($item) ? $this->cleanItem($item) : $item,
                    $items
                ));
            }

            $clean[$key] = $items;
        }

        $this->merge($clean);
    }

    /** @param  array<string, mixed>  $item */
    private function cleanItem(array $item): array
    {
        foreach (self::ITEM_LINES as $field) {
            if (array_key_exists($field, $item)) {
                $item[$field] = WebsiteInput::line($item[$field]);
            }
        }

        foreach (self::ITEM_BLOCKS as $field) {
            if (array_key_exists($field, $item)) {
                $item[$field] = WebsiteInput::block($item[$field]);
            }
        }

        return $item;
    }

    public function rules(): array
    {
        $icon = ['nullable', 'string', Rule::in(array_keys(WebsiteSettingsService::ICONS))];
        $limits = WebsiteSettingsService::LIST_LIMITS;

        return [
            'app_name' => ['sometimes', 'required', 'string', 'min:2', 'max:40', 'regex:' . WebsiteSettingsService::NAME_PATTERN],
            'company_name' => ['sometimes', 'required', 'string', 'min:2', 'max:100', 'regex:' . WebsiteSettingsService::NAME_PATTERN],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{6,20}$/'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'contact_note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'location_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'location_note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'maps_url' => ['sometimes', 'nullable', 'string', 'max:500', 'regex:/^https:\/\/[^\s<>"]+$/i'],
            'hero_badge' => ['sometimes', 'nullable', 'string', 'max:60'],
            'hero_title' => ['sometimes', 'required', 'string', 'min:5', 'max:120'],
            'hero_description' => ['sometimes', 'required', 'string', 'min:10', 'max:400'],
            'rates_note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'footer_text' => ['sometimes', 'nullable', 'string', 'max:300'],

            'services' => ['sometimes', 'array', 'max:' . $limits['services']],
            'services.*.icon' => $icon,
            'services.*.title' => ['required', 'string', 'min:2', 'max:60'],
            'services.*.description' => ['required', 'string', 'min:5', 'max:200'],

            'advantages' => ['sometimes', 'array', 'max:' . $limits['advantages']],
            'advantages.*.icon' => $icon,
            'advantages.*.title' => ['required', 'string', 'min:2', 'max:60'],
            'advantages.*.description' => ['required', 'string', 'min:5', 'max:200'],

            'steps' => ['sometimes', 'array', 'max:' . $limits['steps']],
            'steps.*.title' => ['required', 'string', 'min:2', 'max:60'],
            'steps.*.description' => ['required', 'string', 'min:5', 'max:200'],

            'hours' => ['sometimes', 'array', 'max:' . $limits['hours']],
            'hours.*.label' => ['required', 'string', 'min:2', 'max:40'],
            'hours.*.hours' => ['required', 'string', 'min:2', 'max:40'],

            'faqs' => ['sometimes', 'array', 'max:' . $limits['faqs']],
            'faqs.*.question' => ['required', 'string', 'min:5', 'max:150'],
            'faqs.*.answer' => ['required', 'string', 'min:5', 'max:600'],
        ];
    }

    public function messages(): array
    {
        return [
            'app_name.regex' => 'Nama aplikasi hanya boleh berisi huruf, angka, spasi, dan tanda baca umum (. , & ! \' ( ) -).',
            'company_name.regex' => 'Nama perusahaan hanya boleh berisi huruf, angka, spasi, dan tanda baca umum (. , & ! \' ( ) -).',
            'phone.regex' => 'Nomor telepon hanya boleh berisi angka, +, -, spasi, dan tanda kurung (6 sampai 20 karakter).',
            'maps_url.regex' => 'Tautan peta harus diawali https:// dan tidak boleh mengandung spasi.',
        ];
    }

    public function attributes(): array
    {
        return [
            'app_name' => 'nama aplikasi',
            'company_name' => 'nama perusahaan',
            'address' => 'alamat',
            'phone' => 'nomor telepon',
            'email' => 'email',
            'contact_note' => 'informasi kontak',
            'location_name' => 'nama lokasi',
            'location_note' => 'keterangan lokasi',
            'maps_url' => 'tautan peta',
            'hero_badge' => 'label hero',
            'hero_title' => 'judul hero',
            'hero_description' => 'deskripsi hero',
            'rates_note' => 'catatan tarif',
            'footer_text' => 'teks footer',
            'services' => 'layanan',
            'services.*.icon' => 'ikon layanan',
            'services.*.title' => 'judul layanan',
            'services.*.description' => 'deskripsi layanan',
            'advantages' => 'keunggulan',
            'advantages.*.icon' => 'ikon keunggulan',
            'advantages.*.title' => 'judul keunggulan',
            'advantages.*.description' => 'deskripsi keunggulan',
            'steps' => 'cara kerja',
            'steps.*.title' => 'judul langkah',
            'steps.*.description' => 'deskripsi langkah',
            'hours' => 'jam operasional',
            'hours.*.label' => 'hari',
            'hours.*.hours' => 'jam',
            'faqs' => 'FAQ',
            'faqs.*.question' => 'pertanyaan',
            'faqs.*.answer' => 'jawaban',
        ];
    }
}
