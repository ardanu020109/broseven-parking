# Panduan Administrator (Super Admin)

## Pengguna

- **Persetujuan registrasi**: akun baru berstatus *Menunggu* dan selalu tampil di bagian atas daftar. Setujui, atau tolak dengan alasan (opsional, tampil ke pendaftar saat login).
- **Nonaktifkan** akun karyawan yang berhenti bertugas. Data transaksinya tetap utuh untuk audit. Akun tidak dapat dihapus.
- **Reset password**: sistem membuat password sementara 12 karakter yang tampil **satu kali**. Sampaikan lewat jalur aman. Pengguna **wajib menggantinya** saat login berikutnya.
- **Hak akses khusus**: memberi karyawan kemampuan **melihat** riwayat seluruh karyawan. Memproses dan mencetak ulang transaksi orang lain tetap tidak bisa.
- **Role**: hanya akun aktif yang dapat diubah rolenya, dan tidak untuk akun sendiri. Selalu tersisa minimal satu super admin aktif.
- Anda tidak dapat menonaktifkan atau mereset password **akun Anda sendiri** dari daftar pengguna. Ubah password sendiri di Akun Saya.

## Transaksi, laporan, dan ekspor

- **Transaksi Parkir**: seluruh transaksi semua karyawan dengan filter petugas, tanggal, status, dan jenis kendaraan.
- **Laporan**: periode Hari Ini sampai Tahun Ini atau rentang kustom, dengan grafik, tabel, dan rincian per karyawan, jenis kendaraan, dan metode pembayaran.
  Angkanya sama dengan dashboard: pendapatan menurut **tanggal bayar**, kendaraan masuk menurut tanggal masuk, kendaraan keluar menurut tanggal keluar.
- **Ekspor CSV**: Ringkasan dan Rincian Transaksi (pemisah titik koma, cocok untuk Excel regional Indonesia). Setiap ekspor tercatat di Aktivitas.
  Berkas berisi data keuangan: simpan dan bagikan dengan hati-hati.

## Pengaturan website

Nama aplikasi, logo, favicon, kontak, lokasi, hero, layanan, keunggulan, cara kerja, jam operasional, FAQ, dan footer.
Perubahan langsung tampil di beranda. Telepon, email, dan tautan peta kosong secara bawaan dan baru tampil setelah diisi.
Jam operasional bawaan hanyalah contoh, ubah sesuai kenyataan.

## Aktivitas (audit)

Seluruh tindakan penting tercatat: login, karcis, pembayaran, cetak, perubahan tarif, pengelolaan pengguna, pengaturan website, dan ekspor.
Catatan tidak dapat diubah dari aplikasi. Peristiwa **Akses ditolak** menandakan percobaan membuka fitur di luar hak akses.

## Rutinitas yang disarankan

| Kapan | Tindakan |
|---|---|
| Setiap hari | Periksa akun yang menunggu persetujuan dan aktivitas tidak biasa |
| Setiap minggu | Pastikan cadangan otomatis berjalan (berkas baru di `storage\app\private\backups`) dan salinan di lokasi lain ikut terbarui |
| Setiap bulan | Tinjau daftar pengguna aktif, nonaktifkan yang tidak dipakai. Periksa log di `storage\logs` |
| Setiap triwulan | Latih pemulihan cadangan ke database terpisah (lihat `docs/DEPLOYMENT.md`) |
| Saat karyawan berhenti | Nonaktifkan akunnya hari itu juga |
| Saat password admin diduga bocor | Segera ubah di Akun Saya (sesi di perangkat lain otomatis berakhir) |
