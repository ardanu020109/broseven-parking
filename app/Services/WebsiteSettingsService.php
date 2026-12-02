<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingRate;
use App\Models\User;
use App\Models\WebsiteSetting;
use App\Support\ImageProcessor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class WebsiteSettingsService
{
    public const DISK = 'public';

    public const DIR = 'website';

    public const LOGO_MAX = 512;

    public const FAVICON_SIZE = 64;

    /** Nama aplikasi dan perusahaan: huruf, angka, spasi, dan tanda baca umum (aman untuk HTML dari server). */
    public const NAME_PATTERN = '/^[\p{L}\p{N} .,&!\'()\-]+$/u';

    /** Ikon yang boleh dipilih untuk layanan dan keunggulan (kunci => nama tampilan). */
    public const ICONS = [
        'car' => 'Mobil',
        'ticket' => 'Karcis',
        'qr' => 'QR Code',
        'clock' => 'Jam',
        'wallet' => 'Dompet',
        'receipt' => 'Struk',
        'shield' => 'Perisai',
        'users' => 'Pengguna',
        'zap' => 'Kilat',
        'trend' => 'Grafik naik',
        'map' => 'Lokasi',
    ];

    /** Kolom teks => grup penyimpanan. */
    public const TEXT_FIELDS = [
        'app_name' => 'identity',
        'company_name' => 'identity',
        'address' => 'contact',
        'phone' => 'contact',
        'email' => 'contact',
        'contact_note' => 'contact',
        'location_name' => 'contact',
        'location_note' => 'contact',
        'maps_url' => 'contact',
        'hero_badge' => 'hero',
        'hero_title' => 'hero',
        'hero_description' => 'hero',
        'rates_note' => 'operations',
        'footer_text' => 'faq',
    ];

    /** Kolom daftar => grup penyimpanan. */
    public const LIST_FIELDS = [
        'services' => 'services',
        'advantages' => 'services',
        'steps' => 'operations',
        'hours' => 'operations',
        'faqs' => 'faq',
    ];

    public const LIST_LIMITS = ['services' => 8, 'advantages' => 8, 'steps' => 8, 'hours' => 10, 'faqs' => 15];

    /** Teks yang tidak boleh kosong (kosong berarti memakai konten bawaan). */
    private const REQUIRED = ['app_name', 'company_name', 'hero_title', 'hero_description'];

    /** Skema tetap tiap item daftar. */
    private const ITEM_KEYS = [
        'services' => ['icon', 'title', 'description'],
        'advantages' => ['icon', 'title', 'description'],
        'steps' => ['title', 'description'],
        'hours' => ['label', 'hours'],
        'faqs' => ['question', 'answer'],
    ];

    /** Jenis gambar => kunci penyimpanan. */
    public const IMAGES = ['logo' => 'logo_path', 'favicon' => 'favicon_path'];

    /* ----------------------------------------------------------------
     | Konten bawaan
     | ---------------------------------------------------------------- */

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'app_name' => 'BroSeven! Parking',
            'company_name' => 'BroSeven! Parking',
            'address' => 'Makassar, Sulawesi Selatan',
            'phone' => null,
            'email' => null,
            'contact_note' => 'Ada pertanyaan seputar layanan parkir? Hubungi kami pada jam operasional.',
            'location_name' => 'Lokasi Parkir Utama',
            'location_note' => 'Pintu masuk dan keluar dijaga petugas selama jam operasional.',
            'maps_url' => null,
            'hero_badge' => 'Sistem manajemen parkir modern',
            'hero_title' => 'Smart Parking Management for a Better Experience',
            'hero_description' => 'Kelola parkir lebih mudah, cepat, dan transparan dengan sistem manajemen parkir modern dari BroSeven! Parking.',
            'rates_note' => 'Tarif dapat berubah sewaktu-waktu. Karcis yang sudah terbit tetap memakai tarif saat kendaraan masuk.',
            'footer_text' => 'Sistem manajemen parkir modern yang cepat, aman, dan transparan.',
            'services' => [
                ['icon' => 'ticket', 'title' => 'Karcis Digital', 'description' => 'Setiap kendaraan mendapat karcis dengan QR Code unik yang aman dan sulit dipalsukan.'],
                ['icon' => 'qr', 'title' => 'Validasi QR Code', 'description' => 'Pindai karcis dengan kamera atau pemindai USB untuk memeriksa status dan biaya dalam hitungan detik.'],
                ['icon' => 'clock', 'title' => 'Biaya Otomatis', 'description' => 'Biaya dihitung dari durasi parkir aktual sesuai tarif yang berlaku saat kendaraan masuk.'],
                ['icon' => 'wallet', 'title' => 'Pembayaran Fleksibel', 'description' => 'Tunai, QRIS, debit, atau metode lainnya dicatat lengkap dengan kembalian.'],
                ['icon' => 'receipt', 'title' => 'Cetak Karcis dan Struk', 'description' => 'Cetak ke printer thermal 58mm dan 80mm dengan tampilan rapi dan mudah dibaca.'],
                ['icon' => 'trend', 'title' => 'Laporan Transparan', 'description' => 'Pantau pendapatan, kendaraan masuk dan keluar, serta aktivitas petugas kapan saja.'],
            ],
            'advantages' => [
                ['icon' => 'zap', 'title' => 'Cepat dan Efisien', 'description' => 'Proses kendaraan masuk dan keluar selesai dalam hitungan detik, antrean pun lebih singkat.'],
                ['icon' => 'shield', 'title' => 'Aman dan Terpercaya', 'description' => 'Karcis berbasis token acak, akses berdasarkan peran, dan jejak audit untuk setiap aktivitas penting.'],
                ['icon' => 'wallet', 'title' => 'Transparan', 'description' => 'Tarif, pembulatan, dan toleransi ditampilkan terbuka sehingga pelanggan tahu biaya yang berlaku.'],
                ['icon' => 'users', 'title' => 'Mudah Digunakan', 'description' => 'Antarmuka bersih dan ringkas, nyaman dipakai petugas tanpa pelatihan panjang.'],
            ],
            'steps' => [
                ['title' => 'Kendaraan Masuk', 'description' => 'Petugas mencatat nomor polisi dan jenis kendaraan, lalu karcis QR diterbitkan.'],
                ['title' => 'Parkir dengan Karcis', 'description' => 'Pengemudi menyimpan karcis. Tarif yang berlaku saat masuk tercatat pada karcis.'],
                ['title' => 'Validasi dan Pembayaran', 'description' => 'Saat keluar, karcis dipindai, biaya dihitung otomatis, lalu pembayaran dicatat.'],
                ['title' => 'Kendaraan Keluar', 'description' => 'Setelah pembayaran, kendaraan dinyatakan keluar dan karcis tidak dapat dipakai lagi.'],
            ],
            'hours' => [
                ['label' => 'Senin - Jumat', 'hours' => '06.00 - 22.00 WITA'],
                ['label' => 'Sabtu - Minggu', 'hours' => '06.00 - 23.00 WITA'],
            ],
            'faqs' => [
                ['question' => 'Bagaimana cara kerja karcis QR?', 'answer' => 'Setiap kendaraan yang masuk menerima karcis dengan QR Code unik. Saat keluar, petugas memindai QR Code tersebut untuk memeriksa durasi dan biaya parkir.'],
                ['question' => 'Bagaimana biaya parkir dihitung?', 'answer' => 'Biaya dihitung dari durasi parkir aktual dan dibulatkan ke atas sesuai aturan pada bagian Tarif Parkir. Ada biaya minimum, dan sebagian tarif memiliki masa toleransi gratis.'],
                ['question' => 'Apakah tarif bisa berubah saat kendaraan masih parkir?', 'answer' => 'Tarif pada karcis tidak berubah. Karcis selalu memakai tarif yang berlaku ketika kendaraan masuk, meskipun tarif baru diberlakukan kemudian.'],
                ['question' => 'Metode pembayaran apa yang tersedia?', 'answer' => 'Tunai, QRIS, debit, dan metode lainnya. Untuk QRIS, petugas mencatat pembayaran setelah dana diterima.'],
                ['question' => 'Apa yang harus dilakukan jika karcis hilang?', 'answer' => 'Segera hubungi petugas parkir. Ketentuan karcis hilang mengikuti kebijakan lokasi parkir.'],
            ],
        ];
    }

    /* ----------------------------------------------------------------
     | Membaca
     | ---------------------------------------------------------------- */

    /**
     * Konten efektif: nilai tersimpan, atau konten bawaan jika belum pernah disimpan.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $stored = $this->stored();
        $defaults = self::defaults();
        $content = [];

        foreach (array_keys(self::TEXT_FIELDS) as $key) {
            if (! array_key_exists($key, $stored)) {
                $content[$key] = $defaults[$key];

                continue;
            }

            $value = is_string($stored[$key]) ? trim($stored[$key]) : null;
            $value = ($value === '') ? null : $value;

            // Teks wajib tidak pernah kosong.
            $content[$key] = ($value === null && in_array($key, self::REQUIRED, true)) ? $defaults[$key] : $value;
        }

        foreach (array_keys(self::LIST_FIELDS) as $key) {
            $content[$key] = (array_key_exists($key, $stored) && is_array($stored[$key]))
                ? array_values($stored[$key])
                : $defaults[$key];
        }

        return $content;
    }

    /**
     * Data merek yang dipakai seluruh aplikasi. Selalu berhasil: jika database
     * tidak dapat dibaca, konten bawaan dipakai agar halaman utama tetap tampil.
     *
     * @return array{app_name: string, company_name: string, logo_url: ?string, favicon_url: ?string}
     */
    public function site(): array
    {
        $content = $this->content();
        $stored = $this->stored();

        return [
            'app_name' => $content['app_name'],
            'company_name' => $content['company_name'],
            'logo_url' => $this->imageUrl($stored['logo_path'] ?? null),
            'favicon_url' => $this->imageUrl($stored['favicon_path'] ?? null),
        ];
    }

    /** @return array<string, mixed> Data beranda publik (tanpa data internal). */
    public function publicHome(): array
    {
        return [
            'site' => $this->site(),
            'content' => $this->content(),
            'rates' => $this->rates(),
        ];
    }

    /** @return array<string, mixed> Data untuk halaman Pengaturan Website. */
    public function adminPayload(): array
    {
        $site = $this->site();

        return [
            'values' => $this->content(),
            'defaults' => self::defaults(),
            'images' => ['logo_url' => $site['logo_url'], 'favicon_url' => $site['favicon_url']],
            'limits' => self::LIST_LIMITS,
            'icons' => collect(self::ICONS)
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'site' => $site,
        ];
    }

    /** Tarif yang sedang berlaku untuk setiap jenis kendaraan yang sudah diatur. */
    public function rates(): array
    {
        return collect(ParkingRate::VEHICLE_TYPES)
            ->map(function (string $label, string $type) {
                $rate = ParkingRate::currentFor($type);

                return $rate ? [
                    'vehicle_type' => $type,
                    'label' => $label,
                    'rate_per_hour' => $rate->rate_per_hour,
                    'minimum_fee' => $rate->minimum_fee,
                    'grace_period_minutes' => $rate->grace_period_minutes,
                    'rounding_minutes' => $rate->rounding_minutes,
                ] : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    public function imageUrl(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            return Storage::disk(self::DISK)->exists($path) ? asset('storage/' . $path) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /* ----------------------------------------------------------------
     | Mengubah
     | ---------------------------------------------------------------- */

    /**
     * Menyimpan kolom yang dikirim (kolom lain tidak disentuh).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string> nama kolom yang benar-benar berubah
     */
    public function update(User $actor, array $data): array
    {
        $current = $this->content();
        $changed = [];

        DB::transaction(function () use ($actor, $data, $current, &$changed) {
            foreach ($data as $key => $value) {
                if (isset(self::TEXT_FIELDS[$key])) {
                    $new = $this->normalizeText($value);

                    if ($new === $current[$key]) {
                        continue;
                    }

                    WebsiteSetting::setValue($key, $new, self::TEXT_FIELDS[$key], WebsiteSetting::TYPE_TEXT, $actor->id);
                } elseif (isset(self::LIST_FIELDS[$key])) {
                    $new = $this->normalizeList($key, $value);

                    if ($new === $current[$key]) {
                        continue;
                    }

                    WebsiteSetting::setValue($key, $new, self::LIST_FIELDS[$key], WebsiteSetting::TYPE_JSON, $actor->id);
                } else {
                    continue;
                }

                $changed[] = $key;
            }

            if ($changed !== []) {
                ActivityLog::record(
                    'website.updated',
                    'Pengaturan website diubah (' . implode(', ', $changed) . ')',
                    null,
                    ['changed' => $changed],
                    $actor
                );
            }
        });

        return $changed;
    }

    /** Mengolah ulang dan menyimpan logo atau favicon. File lama dihapus. */
    public function storeImage(User $actor, string $kind, UploadedFile $file): void
    {
        $key = self::IMAGES[$kind] ?? throw new InvalidArgumentException("Jenis gambar tidak dikenal: {$kind}");

        $png = $kind === 'logo'
            ? ImageProcessor::fitPng($file, self::LOGO_MAX)
            : ImageProcessor::squarePng($file, self::FAVICON_SIZE);

        $path = self::DIR . '/' . $kind . '-' . Str::random(32) . '.png';
        $previous = $this->stored()[$key] ?? null;

        Storage::disk(self::DISK)->put($path, $png);

        try {
            WebsiteSetting::setValue($key, $path, 'identity', WebsiteSetting::TYPE_IMAGE, $actor->id);

            ActivityLog::record(
                'website.image_updated',
                $kind === 'logo' ? 'Logo website diperbarui' : 'Favicon website diperbarui',
                null,
                ['kind' => $kind],
                $actor
            );
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }

        $this->deleteOldFile($previous, $path);
    }

    public function removeImage(User $actor, string $kind): void
    {
        $key = self::IMAGES[$kind] ?? throw new InvalidArgumentException("Jenis gambar tidak dikenal: {$kind}");

        $setting = WebsiteSetting::query()->where('key', $key)->first();

        if (! $setting) {
            return;
        }

        $previous = $setting->value;

        $setting->delete();

        ActivityLog::record(
            'website.image_removed',
            $kind === 'logo' ? 'Logo website dihapus' : 'Favicon website dihapus',
            null,
            ['kind' => $kind],
            $actor
        );

        $this->deleteOldFile($previous, null);
    }

    /* ----------------------------------------------------------------
     | Internal
     | ---------------------------------------------------------------- */

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            return WebsiteSetting::allAsArray();
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    private function normalizeText(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @return array<int, array<string, ?string>> */
    private function normalizeList(string $key, mixed $items): array
    {
        $rows = [];

        foreach ((array) $items as $item) {
            $row = [];

            foreach (self::ITEM_KEYS[$key] as $field) {
                $row[$field] = $this->normalizeText(is_array($item) ? ($item[$field] ?? null) : null);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function deleteOldFile(mixed $previous, ?string $keep): void
    {
        if (is_string($previous) && $previous !== $keep && str_starts_with($previous, self::DIR . '/')) {
            Storage::disk(self::DISK)->delete($previous);
        }
    }
}
