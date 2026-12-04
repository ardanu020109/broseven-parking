# Panduan Operator (Karyawan)

## Masuk dan keluar aplikasi

1. Buka alamat aplikasi, klik **Login Karyawan**, isi email dan password.
2. Akun baru harus **disetujui super admin** dulu. Sebelum itu login menampilkan pesan menunggu persetujuan.
3. Selesai bertugas, buka **Akun Saya** lalu klik **Logout**, terutama di komputer bersama.
4. Jika password baru saja direset admin, Anda **wajib mengganti password** di Akun Saya sebelum menu lain terbuka.

## Kendaraan masuk

1. Menu **Kendaraan Masuk**. Isi nomor polisi dan pilih jenis kendaraan.
2. Klik terbitkan. Karcis dengan QR Code tampil. Nomor karcis berurutan dan unik.
3. Cetak karcis (pilih lebar kertas 58 mm atau 80 mm sesuai printer), lalu serahkan ke pengemudi.
4. Nomor polisi yang masih parkir **tidak bisa** didaftarkan lagi. Aplikasi menolaknya dengan pesan jelas.

## Kendaraan keluar dan pembayaran

1. Menu **Validasi QR Code** atau **Kendaraan Keluar**. Pindai QR di karcis dengan kamera.
   Pemindai USB: klik kolom input manual lalu pindai. QR tidak terbaca: pilih karcis dari daftar karcis aktif.
2. Periksa nomor polisi, durasi, dan biaya. Biaya dihitung otomatis dari tarif yang berlaku **saat kendaraan masuk**.
3. Pilih metode pembayaran. Tunai: isi uang diterima, kembalian tampil otomatis. QRIS, debit, dan lainnya: catat setelah dana diterima, isi keterangan bila diminta.
4. Konfirmasi. Struk tampil dan dapat dicetak. Karcis yang sudah dibayar **tidak bisa dipakai lagi**.

## Pesan yang sering muncul

| Pesan | Arti dan tindakan |
|---|---|
| Karcis sudah digunakan | Karcis sudah dibayar. Lihat detail pembayarannya di Riwayat Parkir. Jangan dibayar dua kali |
| Biaya berubah | Waktu berjalan atau tarif berubah saat Anda menyiapkan pembayaran. Klik **Hitung ulang**, periksa biaya, lalu konfirmasi |
| Kamera tidak mau menyala | Izinkan kamera di browser. Kamera hanya bekerja di `localhost` atau HTTPS. Jika tidak tersedia, pakai pemindai USB atau pilih dari daftar |
| Sesi berakhir | Login ulang. Terjadi bila idle lama, password diganti, atau akun dinonaktifkan |
| Nomor polisi sudah terdaftar | Kendaraan itu masih tercatat parkir. Selesaikan transaksi sebelumnya atau periksa penulisan nopol |

## Riwayat dan cetak ulang

- **Riwayat Parkir**: cari berdasarkan nomor karcis atau nopol, filter tanggal (dd/mm/yyyy), status, dan jenis kendaraan.
- Cetak ulang karcis dan struk hanya untuk transaksi **milik Anda**. Cetakan ulang bertanda CETAK ULANG (ke-N).
- Jika Anda diberi hak akses khusus, Anda dapat **melihat** transaksi karyawan lain, tetapi tidak dapat memproses atau mencetak ulangnya.

## Tarif dan format karcis

- **Tarif Parkir**: perubahan berlaku untuk karcis baru. Karcis yang sudah terbit tetap memakai tarif saat masuk. Tarif dapat dijadwalkan untuk waktu tertentu.
- **Format Karcis**: awalan dan jumlah digit nomor berlaku untuk semua karyawan. Ubah hanya bila perlu.

## Printer thermal

- Pilih lebar kertas sesuai gulungan (58 atau 80 mm) di dialog cetak.
- Di dialog cetak browser pilih printer thermal, ukuran kertas roll, dan margin **None** (tanpa margin).
- Karcis tidak tercetak benar? Coba lebar kertas lain, periksa ukuran kertas di driver printer, dan cetak percobaan.
