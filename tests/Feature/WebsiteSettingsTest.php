<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingRate;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebsiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_URL = '/api/public/home';

    private const ADMIN_URL = '/api/admin/website-settings';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin Utama']);
    }

    private function requireGd(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('Ekstensi GD tidak aktif.');
        }
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return array_merge([
            'app_name' => 'Parkir Sejahtera',
            'company_name' => 'PT Parkir Sejahtera',
            'address' => 'Jl. Contoh No. 1, Makassar',
            'phone' => '0411-123456',
            'email' => 'halo@parkir.test',
            'contact_note' => 'Hubungi kami kapan saja.',
            'location_name' => 'Lokasi Pusat',
            'location_note' => 'Dekat pusat kota.',
            'maps_url' => 'https://maps.example.test/lokasi',
            'hero_badge' => 'Parkir Modern',
            'hero_title' => 'Parkir Lebih Mudah',
            'hero_description' => 'Layanan parkir modern yang cepat dan transparan.',
            'rates_note' => 'Tarif dapat berubah.',
            'footer_text' => 'Terima kasih.',
            'services' => [['icon' => 'car', 'title' => 'Parkir Mobil', 'description' => 'Area parkir mobil yang luas.']],
            'advantages' => [['icon' => 'zap', 'title' => 'Cepat', 'description' => 'Proses singkat dan efisien.']],
            'steps' => [['title' => 'Masuk', 'description' => 'Ambil karcis di pintu masuk.']],
            'hours' => [['label' => 'Setiap hari', 'hours' => '24 jam']],
            'faqs' => [['question' => 'Apakah aman?', 'answer' => 'Ya, area dijaga petugas setiap saat.']],
        ], $override);
    }

    private function save(array $data): TestResponse
    {
        return $this->actingAs($this->admin)->putJson(self::ADMIN_URL, $data);
    }

    private function upload(string $kind, UploadedFile $file): TestResponse
    {
        return $this->actingAs($this->admin)->post(
            self::ADMIN_URL . '/images/' . $kind,
            ['image' => $file],
            ['Accept' => 'application/json']
        );
    }

    private function rate(string $type, int $perHour, array $override = []): ParkingRate
    {
        return ParkingRate::create(array_merge([
            'vehicle_type' => $type,
            'rate_per_hour' => $perHour,
            'minimum_fee' => $perHour,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ], $override));
    }

    /* ---------- Beranda publik ---------- */

    public function test_guests_receive_the_default_content_when_nothing_is_stored(): void
    {
        $response = $this->getJson(self::PUBLIC_URL)
            ->assertOk()
            ->assertJsonPath('site.app_name', 'BroSeven! Parking')
            ->assertJsonPath('site.company_name', 'BroSeven! Parking')
            ->assertJsonPath('site.logo_url', null)
            ->assertJsonPath('site.favicon_url', null)
            ->assertJsonPath('content.hero_title', 'Smart Parking Management for a Better Experience')
            ->assertJsonPath(
                'content.hero_description',
                'Kelola parkir lebih mudah, cepat, dan transparan dengan sistem manajemen parkir modern dari BroSeven! Parking.'
            )
            ->assertJsonPath('content.phone', null)
            ->assertJsonPath('content.email', null)
            ->assertJsonPath('content.maps_url', null)
            ->assertJsonPath('rates', []);

        $this->assertCount(6, $response->json('content.services'));
        $this->assertCount(4, $response->json('content.advantages'));
        $this->assertCount(4, $response->json('content.steps'));
        $this->assertCount(2, $response->json('content.hours'));
        $this->assertCount(5, $response->json('content.faqs'));
    }

    public function test_the_public_payload_lists_only_the_rates_in_effect(): void
    {
        $this->rate('motor', 5000, ['grace_period_minutes' => 15]);
        $this->rate('mobil', 10000, ['rounding_minutes' => 30]);
        $this->rate('truk', 20000, ['effective_from' => now()->addDay()]);
        $this->rate('lainnya', 3000, ['is_active' => false]);

        $response = $this->getJson(self::PUBLIC_URL)->assertOk();

        $this->assertSame(['motor', 'mobil'], collect($response->json('rates'))->pluck('vehicle_type')->all());

        $motor = $response->json('rates.0');

        $this->assertSame('Motor', $motor['label']);
        $this->assertSame(5000, $motor['rate_per_hour']);
        $this->assertSame(5000, $motor['minimum_fee']);
        $this->assertSame(15, $motor['grace_period_minutes']);
        $this->assertSame(60, $motor['rounding_minutes']);
        $this->assertSame(30, $response->json('rates.1.rounding_minutes'));
    }

    public function test_the_public_payload_never_exposes_internal_fields(): void
    {
        $this->save($this->payload())->assertOk();

        $content = $this->getJson(self::PUBLIC_URL)->assertOk()->getContent();

        foreach (['updated_by', 'logo_path', 'favicon_path', 'password', 'remember_token'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    public function test_the_public_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(self::PUBLIC_URL)->assertOk();
        }

        $this->getJson(self::PUBLIC_URL)->assertStatus(429);
    }

    public function test_the_admin_payload_describes_values_defaults_and_limits(): void
    {
        $this->actingAs($this->admin)->getJson(self::ADMIN_URL)
            ->assertOk()
            ->assertJsonPath('values.hero_title', 'Smart Parking Management for a Better Experience')
            ->assertJsonPath('defaults.hero_title', 'Smart Parking Management for a Better Experience')
            ->assertJsonPath('limits.faqs', 15)
            ->assertJsonPath('limits.services', 8)
            ->assertJsonPath('images.logo_url', null)
            ->assertJsonPath('site.app_name', 'BroSeven! Parking')
            ->assertJsonCount(11, 'icons')
            ->assertJsonPath('icons.0.value', 'car');
    }

    /* ---------- Mengubah ---------- */

    public function test_saved_changes_appear_on_the_public_page_immediately(): void
    {
        $this->save($this->payload())
            ->assertOk()
            ->assertJsonPath('values.app_name', 'Parkir Sejahtera')
            ->assertJsonPath('site.app_name', 'Parkir Sejahtera');

        $this->getJson(self::PUBLIC_URL)->assertOk()
            ->assertJsonPath('site.app_name', 'Parkir Sejahtera')
            ->assertJsonPath('site.company_name', 'PT Parkir Sejahtera')
            ->assertJsonPath('content.hero_title', 'Parkir Lebih Mudah')
            ->assertJsonPath('content.phone', '0411-123456')
            ->assertJsonPath('content.email', 'halo@parkir.test')
            ->assertJsonPath('content.maps_url', 'https://maps.example.test/lokasi')
            ->assertJsonPath('content.services.0.title', 'Parkir Mobil')
            ->assertJsonPath('content.faqs.0.question', 'Apakah aman?');

        // Perubahan berikutnya juga langsung terlihat (cache diperbarui).
        $this->save(['hero_title' => 'Judul Kedua'])->assertOk();

        $this->getJson(self::PUBLIC_URL)->assertJsonPath('content.hero_title', 'Judul Kedua');
    }

    public function test_input_is_cleaned_before_it_is_stored(): void
    {
        $this->save([
            'hero_title' => "  Parkir   Lebih\nMudah  ",
            'hero_description' => "Baris satu\r\n\r\n\r\n\r\nBaris   dua\t",
            'address' => "Jl.  Contoh\n No. 1",
        ])->assertOk();

        $content = $this->getJson(self::PUBLIC_URL)->json('content');

        $this->assertSame('Parkir Lebih Mudah', $content['hero_title']);
        $this->assertSame("Baris satu\n\nBaris dua", $content['hero_description']);
        $this->assertSame('Jl. Contoh No. 1', $content['address']);
    }

    public function test_list_items_follow_the_fixed_schema_and_extra_keys_are_dropped(): void
    {
        $this->save([
            'services' => [[
                'icon' => 'car',
                'title' => 'Parkir Mobil',
                'description' => 'Area parkir mobil yang luas.',
                'evil' => '<script>alert(1)</script>',
            ]],
        ])->assertOk();

        $this->assertSame(
            [['icon' => 'car', 'title' => 'Parkir Mobil', 'description' => 'Area parkir mobil yang luas.']],
            WebsiteSetting::getValue('services')
        );
    }

    public function test_only_the_submitted_fields_are_touched_and_changes_are_logged(): void
    {
        $this->save($this->payload())->assertOk();
        $logs = ActivityLog::query()->where('action', 'website.updated')->count();

        $this->save(['hero_title' => 'Judul Kedua'])->assertOk();

        $this->assertSame('Parkir Sejahtera', WebsiteSetting::getValue('app_name'));
        $this->assertSame('Judul Kedua', WebsiteSetting::getValue('hero_title'));
        $this->assertSame($logs + 1, ActivityLog::query()->where('action', 'website.updated')->count());

        $log = ActivityLog::query()->where('action', 'website.updated')->latest('id')->firstOrFail();

        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame(['hero_title'], $log->properties['changed']);

        // Isi yang sama persis tidak menghasilkan log baru.
        $this->save(['hero_title' => 'Judul Kedua'])->assertOk();

        $this->assertSame($logs + 1, ActivityLog::query()->where('action', 'website.updated')->count());
    }

    public function test_optional_text_can_be_cleared_and_lists_can_be_emptied(): void
    {
        $this->save(['footer_text' => '', 'faqs' => [], 'phone' => null])->assertOk();

        $this->getJson(self::PUBLIC_URL)->assertOk()
            ->assertJsonPath('content.footer_text', null)
            ->assertJsonPath('content.faqs', [])
            ->assertJsonPath('content.phone', null)
            ->assertJsonCount(6, 'content.services');
    }

    public function test_required_text_never_becomes_empty(): void
    {
        foreach (['app_name', 'company_name', 'hero_title', 'hero_description'] as $field) {
            $this->save([$field => ''])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, WebsiteSetting::query()->count());
    }

    public function test_invalid_input_is_rejected_and_nothing_is_stored(): void
    {
        $item = fn (array $override = []) => array_merge(['icon' => 'car', 'title' => 'Judul', 'description' => 'Deskripsi cukup'], $override);

        $cases = [
            'nama aplikasi terlalu pendek' => [['app_name' => 'A'], 'app_name'],
            'nama aplikasi terlalu panjang' => [['app_name' => str_repeat('a', 41)], 'app_name'],
            'nama aplikasi berisi tag' => [['app_name' => '<script>alert(1)</script>'], 'app_name'],
            'nama aplikasi berisi tanda lebih kecil' => [['app_name' => 'Parkir <Kota>'], 'app_name'],
            'nama perusahaan berisi tag' => [['company_name' => '<b>PT</b>'], 'company_name'],
            'alamat terlalu panjang' => [['address' => str_repeat('a', 256)], 'address'],
            'telepon berisi huruf' => [['phone' => 'abc-123456'], 'phone'],
            'telepon terlalu pendek' => [['phone' => '123'], 'phone'],
            'email tidak valid' => [['email' => 'bukan-email'], 'email'],
            'peta bukan https' => [['maps_url' => 'http://maps.example.test/x'], 'maps_url'],
            'peta javascript' => [['maps_url' => 'javascript:alert(1)'], 'maps_url'],
            'peta berisi spasi' => [['maps_url' => 'https://exa mple.test'], 'maps_url'],
            'judul hero terlalu pendek' => [['hero_title' => 'Hai'], 'hero_title'],
            'deskripsi hero terlalu panjang' => [['hero_description' => str_repeat('a', 401)], 'hero_description'],
            'layanan melebihi batas' => [['services' => array_fill(0, 9, $item())], 'services'],
            'layanan tanpa judul' => [['services' => [$item(['title' => ''])]], 'services.0.title'],
            'layanan ikon tidak dikenal' => [['services' => [$item(['icon' => 'tidak-ada'])]], 'services.0.icon'],
            'keunggulan deskripsi terlalu pendek' => [['advantages' => [$item(['description' => 'abc'])]], 'advantages.0.description'],
            'cara kerja bukan daftar' => [['steps' => 'bukan array'], 'steps'],
            'jam tanpa jam' => [['hours' => [['label' => 'Setiap hari', 'hours' => '']]], 'hours.0.hours'],
            'FAQ jawaban terlalu panjang' => [['faqs' => [['question' => 'Apakah aman?', 'answer' => str_repeat('a', 601)]]], 'faqs.0.answer'],
            'FAQ melebihi batas' => [['faqs' => array_fill(0, 16, ['question' => 'Apakah aman?', 'answer' => 'Ya, aman.'])], 'faqs'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->save($override);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, WebsiteSetting::query()->count());
    }

    public function test_brand_characters_that_are_common_in_names_are_accepted(): void
    {
        $this->save(['app_name' => "Parkir Kita & Co. (Pusat) - O'Brien!"])->assertOk();

        $this->getJson(self::PUBLIC_URL)->assertJsonPath('site.app_name', "Parkir Kita & Co. (Pusat) - O'Brien!");
    }

    public function test_the_settings_are_written_to_the_activity_log_category(): void
    {
        $this->save(['hero_title' => 'Judul Baru Lagi'])->assertOk();

        $this->actingAs($this->admin)->getJson('/api/admin/activities?category=website')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.action', 'website.updated')
            ->assertJsonPath('items.0.label', 'Pengaturan website diubah')
            ->assertJsonPath('items.0.category', 'website');
    }

    /* ---------- Halaman HTML pertama ---------- */

    public function test_the_html_shell_embeds_the_current_brand_safely(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk()
            ->assertSee('<title>BroSeven! Parking</title>', false)
            ->assertSee('window.__SITE__', false);

        $this->save(['app_name' => 'Parkir & Co'])->assertOk();

        $this->get('/login')->assertOk()
            ->assertSee('<title>Parkir &amp; Co</title>', false)
            ->assertDontSee('<title>Parkir & Co</title>', false);
    }

    public function test_the_html_shell_still_renders_when_the_settings_cannot_be_read(): void
    {
        $this->withoutVite();

        \Illuminate\Support\Facades\Schema::drop('website_settings');
        \Illuminate\Support\Facades\Cache::flush();

        $this->get('/')->assertOk()->assertSee('<title>BroSeven! Parking</title>', false);
    }

    /* ---------- Gambar ---------- */

    public function test_the_logo_is_re_encoded_as_a_png_that_fits_the_box(): void
    {
        $this->requireGd();

        $response = $this->upload('logo', UploadedFile::fake()->image('logo.jpg', 800, 400))
            ->assertOk()
            ->assertJsonPath('site.app_name', 'BroSeven! Parking');

        $url = $response->json('images.logo_url');

        $this->assertNotNull($url);
        $this->assertStringContainsString('/storage/website/logo-', $url);
        $this->assertSame($url, $this->getJson(self::PUBLIC_URL)->json('site.logo_url'));

        $path = WebsiteSetting::getValue('logo_path');

        Storage::disk('public')->assertExists($path);
        $this->assertStringEndsWith('.png', $path);

        [$width, $height, $type] = getimagesizefromstring(Storage::disk('public')->get($path));

        $this->assertSame(512, $width);
        $this->assertSame(256, $height);
        $this->assertSame(IMAGETYPE_PNG, $type);

        $this->assertDatabaseHas('activity_logs', ['action' => 'website.image_updated', 'user_id' => $this->admin->id]);
    }

    public function test_a_small_logo_is_not_enlarged(): void
    {
        $this->requireGd();

        $this->upload('logo', UploadedFile::fake()->image('kecil.png', 200, 100))->assertOk();

        [$width, $height] = getimagesizefromstring(Storage::disk('public')->get(WebsiteSetting::getValue('logo_path')));

        $this->assertSame(200, $width);
        $this->assertSame(100, $height);
    }

    public function test_the_favicon_is_cropped_to_a_square(): void
    {
        $this->requireGd();

        $this->upload('favicon', UploadedFile::fake()->image('ikon.png', 300, 200))->assertOk();

        [$width, $height, $type] = getimagesizefromstring(Storage::disk('public')->get(WebsiteSetting::getValue('favicon_path')));

        $this->assertSame(64, $width);
        $this->assertSame(64, $height);
        $this->assertSame(IMAGETYPE_PNG, $type);
    }

    public function test_replacing_and_removing_an_image_deletes_the_old_file(): void
    {
        $this->requireGd();

        $this->upload('logo', UploadedFile::fake()->image('a.png', 300, 300))->assertOk();
        $first = WebsiteSetting::getValue('logo_path');

        $this->upload('logo', UploadedFile::fake()->image('b.png', 300, 300))->assertOk();
        $second = WebsiteSetting::getValue('logo_path');

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->actingAs($this->admin)->deleteJson(self::ADMIN_URL . '/images/logo')
            ->assertOk()
            ->assertJsonPath('images.logo_url', null)
            ->assertJsonPath('site.logo_url', null);

        Storage::disk('public')->assertMissing($second);
        $this->assertNull(WebsiteSetting::getValue('logo_path'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'website.image_removed']);

        // Menghapus saat tidak ada gambar tidak menimbulkan error.
        $this->actingAs($this->admin)->deleteJson(self::ADMIN_URL . '/images/logo')->assertOk();
    }

    public function test_invalid_images_are_rejected_including_svg(): void
    {
        $this->requireGd();

        $cases = [
            'svg' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'gif' => UploadedFile::fake()->image('animasi.gif', 200, 200),
            'pdf' => UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'),
            'terlalu besar' => UploadedFile::fake()->image('besar.jpg', 600, 400)->size(3000),
            'terlalu kecil' => UploadedFile::fake()->image('kecil.png', 40, 40),
            'terlalu lebar' => UploadedFile::fake()->image('lebar.png', 3100, 200),
            'skrip berpura-pura gambar' => UploadedFile::fake()->createWithContent('logo.png', '<?php echo "x"; ?>'),
        ];

        foreach ($cases as $label => $file) {
            $response = $this->upload('logo', $file);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors(['image']);
        }

        $this->upload('favicon', UploadedFile::fake()->image('kecil.png', 20, 20))->assertUnprocessable()->assertJsonValidationErrors(['image']);
        $this->actingAs($this->admin)->postJson(self::ADMIN_URL . '/images/logo', [])->assertUnprocessable()->assertJsonValidationErrors(['image']);

        $this->assertNull(WebsiteSetting::getValue('logo_path'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_unknown_image_kinds_are_not_found(): void
    {
        $this->requireGd();

        $this->upload('banner', UploadedFile::fake()->image('a.png', 300, 300))->assertNotFound();
        $this->actingAs($this->admin)->deleteJson(self::ADMIN_URL . '/images/banner')->assertNotFound();
    }

    public function test_a_missing_image_file_is_reported_as_no_image(): void
    {
        WebsiteSetting::setValue('logo_path', 'website/hilang.png', 'identity', 'image');

        $this->getJson(self::PUBLIC_URL)->assertOk()->assertJsonPath('site.logo_url', null);
    }
}
