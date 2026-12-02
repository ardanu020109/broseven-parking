<?php

use App\Models\ActivityLog;
use App\Models\ParkingRate;
use App\Models\User;
use App\Models\WebsiteSetting;
use App\Services\WebsiteSettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$check = function (string $name, callable $fn): void {
    try {
        $result = $fn();
        $ok = $result === true;
        $note = is_string($result) ? " -> {$result}" : '';
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . $note . PHP_EOL;
};

$service = app(WebsiteSettingsService::class);

echo 'Pengecekan pengaturan website (database development)' . PHP_EOL . PHP_EOL;

$content = $service->content();
$defaults = WebsiteSettingsService::defaults();

$check('Konten memuat semua kolom teks dan daftar', fn () =>
    count(array_diff(array_merge(array_keys(WebsiteSettingsService::TEXT_FIELDS), array_keys(WebsiteSettingsService::LIST_FIELDS)), array_keys($content))) === 0);
$check('Teks wajib tidak kosong', function () use ($content) {
    foreach (['app_name', 'company_name', 'hero_title', 'hero_description'] as $key) {
        if (! is_string($content[$key]) || trim($content[$key]) === '') {
            return "{$key} kosong";
        }
    }

    return true;
});
$check('Semua daftar berupa array dalam batas jumlah', function () use ($content) {
    foreach (WebsiteSettingsService::LIST_LIMITS as $key => $max) {
        if (! is_array($content[$key]) || count($content[$key]) > $max) {
            return "{$key} tidak valid";
        }
    }

    return true;
});
$check('Ikon yang tersimpan semuanya dikenal', function () use ($content) {
    foreach (['services', 'advantages'] as $key) {
        foreach ($content[$key] as $item) {
            if (($item['icon'] ?? null) !== null && ! array_key_exists($item['icon'], WebsiteSettingsService::ICONS)) {
                return "ikon '{$item['icon']}' pada {$key} tidak dikenal";
            }
        }
    }

    return true;
});
$check('Nama aplikasi dan perusahaan memenuhi aturan karakter', fn () =>
    preg_match(WebsiteSettingsService::NAME_PATTERN, $content['app_name']) === 1
    && preg_match(WebsiteSettingsService::NAME_PATTERN, $content['company_name']) === 1);
$check('Tautan peta (jika ada) berawalan https://', fn () =>
    $content['maps_url'] === null || preg_match('/^https:\/\/\S+$/i', $content['maps_url']) === 1);

// ---------- Gambar ----------
$missing = [];

foreach (WebsiteSettingsService::IMAGES as $kind => $key) {
    $path = WebsiteSetting::query()->where('key', $key)->value('value');

    if ($path && ! Storage::disk('public')->exists($path)) {
        $missing[] = "{$kind}: {$path}";
    }
}

$check('File logo dan favicon yang tersimpan ada di penyimpanan', fn () => $missing === [] ?: 'hilang: ' . implode(', ', $missing));
$check('Tidak ada file yatim di folder website', function () {
    $referenced = WebsiteSetting::query()->whereIn('key', array_values(WebsiteSettingsService::IMAGES))->pluck('value')->all();
    $orphans = array_values(array_diff(Storage::disk('public')->files(WebsiteSettingsService::DIR), $referenced));

    return $orphans === [] ?: count($orphans) . ' file yatim: ' . implode(', ', array_slice($orphans, 0, 3));
});

// ---------- Tarif di beranda ----------
$public = $service->publicHome();

$check('Tarif beranda = tarif yang berlaku sekarang', function () use ($public) {
    $expected = collect(array_keys(ParkingRate::VEHICLE_TYPES))
        ->mapWithKeys(fn ($type) => [$type => ParkingRate::currentFor($type)?->rate_per_hour])
        ->filter()
        ->all();
    $actual = collect($public['rates'])->mapWithKeys(fn ($r) => [$r['vehicle_type'] => $r['rate_per_hour']])->all();

    return $expected === $actual ?: 'selisih: ' . json_encode(['db' => $expected, 'beranda' => $actual]);
});
$check('Respons publik tidak memuat data internal', function () use ($public) {
    $json = json_encode($public);

    foreach (['updated_by', 'logo_path', 'favicon_path'] as $secret) {
        if (str_contains($json, $secret)) {
            return "memuat {$secret}";
        }
    }

    return true;
});

// ---------- Alur perubahan (dibatalkan dengan rollback) ----------
$admin = User::query()->superAdmins()->active()->orderBy('id')->first();
$logsBefore = ActivityLog::query()->count();
$rowsBefore = WebsiteSetting::query()->count();

if (! $admin) {
    echo '[SKIP] Tidak ada super admin aktif, pengujian alur dilewati.' . PHP_EOL;
} else {
    DB::beginTransaction();

    try {
        $changed = $service->update($admin, ['hero_title' => 'Judul Pengujian Tahap 17', 'faqs' => []]);

        $check('Perubahan tercatat sebagai kolom yang berubah', fn () => in_array('hero_title', $changed, true));
        $check('Konten efektif langsung mengikuti perubahan', fn () =>
            $service->content()['hero_title'] === 'Judul Pengujian Tahap 17' && $service->content()['faqs'] === []);
        $check('Perubahan yang sama tidak dihitung dua kali', fn () =>
            $service->update($admin, ['hero_title' => 'Judul Pengujian Tahap 17']) === []);
        $check('Log aktivitas dibuat', fn () => ActivityLog::query()->where('action', 'website.updated')->latest('id')->exists());
    } finally {
        DB::rollBack();
        // Cache berisi nilai uji selama transaksi: bersihkan agar kembali ke data sebenarnya.
        Cache::forget(WebsiteSetting::CACHE_KEY);
    }
}

$check('Setelah rollback, pengaturan dan log kembali seperti semula', fn () =>
    WebsiteSetting::query()->count() === $rowsBefore
    && ActivityLog::query()->count() === $logsBefore
    && $service->content()['hero_title'] === ($content['hero_title']));

echo PHP_EOL . 'Selesai.' . PHP_EOL;
