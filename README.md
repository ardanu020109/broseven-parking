# BroSeven! Parking

Sistem manajemen parkir berbasis web: karcis QR Code, validasi dan pembayaran saat kendaraan keluar,
tarif yang dapat diatur, cetak karcis dan struk thermal, riwayat, laporan, serta beranda publik.

Stack: Laravel 13 (PHP 8.3+), Vue 3 (Composition API), Vite, MySQL/MariaDB, CSS manual.

## Peran

| Peran | Kemampuan |
|---|---|
| **Karyawan** | Kendaraan masuk dan karcis, validasi QR, pembayaran, cetak, riwayat milik sendiri, tarif, format nomor karcis |
| **Super Admin** | Dashboard, seluruh transaksi, laporan dan ekspor CSV, manajemen pengguna, aktivitas, pengaturan website |

Registrasi karyawan baru menunggu persetujuan super admin.

## Pengembangan (Windows + Laragon)

```powershell
composer install
npm install
Copy-Item .env.example .env
php artisan key:generate
# Buat dua database: broseven_parking dan broseven_parking_test
php artisan migrate --seed
php artisan storage:link
php artisan serve        # terminal 1
npm run dev              # terminal 2
```

Buka http://localhost:8000. Akun pengembangan ada di `.env` (`SUPERADMIN_*`).
Akun ini hanya untuk pengembangan dan **tidak boleh dibawa ke produksi**.

## Perintah penting

| Perintah | Fungsi |
|---|---|
| `php artisan test` | Seluruh test otomatis |
| `php artisan tinker --execute="require base_path('database/checks/all.php');"` | Semua skrip pengecekan data (development atau staging) |
| `php artisan tinker --execute="require base_path('database/checks/health_check.php');"` | Kesehatan sistem |
| `php artisan tinker --execute="require base_path('database/checks/release_check.php');"` | Kesiapan produksi |
| `php artisan broseven:create-admin` | Membuat super admin (prompt password tersembunyi) |
| `php artisan broseven:backup` | Cadangan database (.sql.gz) |

## Dokumentasi

- [Deployment, pembaruan, rollback, backup](docs/DEPLOYMENT.md)
- [Panduan operator (karyawan)](docs/OPERATOR.md)
- [Panduan administrator](docs/ADMIN.md)
- [Catatan progres pembangunan](docs/PROGRESS.md)

## Batasan yang perlu diketahui

- **Kamera hanya bekerja di `localhost` atau HTTPS.** Untuk server LAN tanpa sertifikat, gunakan pemindai USB atau input manual.
- Pembayaran QRIS, debit, dan metode lain **hanya dicatat**. Tidak ada integrasi payment gateway.
- Reset password dilakukan super admin (tidak ada pemulihan lewat email). Password sementara wajib diganti pada login pertama.
- Satu lokasi parkir.
- Logo gambar tidak dicetak pada karcis thermal. Karcis memakai nama aplikasi dan monogram.
