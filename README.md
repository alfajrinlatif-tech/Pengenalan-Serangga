# InsectID

Identifikasi serangga berbasis HTML, CSS, JavaScript, PHP, MySQL, dan Gemini API.

## Menjalankan lokal dengan XAMPP

1. Letakkan folder di `C:\xampp\htdocs\insect-web`.
2. Jalankan Apache dan MySQL.
3. Import `api/schema.sql` pada phpMyAdmin untuk database baru.
4. Salin `.env.example` sebagai `.env`, ubah `APP_ENV=development`, dan isi `GEMINI_API_KEY`. Pengaturan DB lokal bawaan memakai `127.0.0.1`, database `insectid`, dan user `root` tanpa password; isi `DB_*` di `.env` bila berbeda.
5. Pastikan PHP mengaktifkan ekstensi cURL, fileinfo, dan PDO MySQL.
6. Buka `http://localhost/insect-web/identifikasi.html`. Jangan menggunakan Live Server atau membuka HTML lewat `file://`.

## Persiapan production

- Gunakan PHP 8.2 atau lebih baru, MySQL/MariaDB, HTTPS, dan ekstensi cURL, fileinfo, serta PDO MySQL.
- Set environment variables di panel hosting: `APP_ENV=production`, `APP_SECRET` berupa secret acak minimal 32 karakter, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, dan `GEMINI_API_KEY`. Gunakan akun database khusus non-root dengan password kuat. `DB_PASS` production tidak boleh kosong.
- Jangan upload `.env` ke hosting atau commit ke Git. `.env.example` hanya template. Konfigurasi lokal `.env` dilindungi oleh `.htaccess`; untuk Nginx, tambahkan aturan server yang menolak akses ke dotfiles, file `.sql`, `api/config.php`, dan `api/env.php`.
- Import `api/schema.sql` untuk database baru. Untuk database lama, jalankan migrasi yang belum diterapkan sesuai urutan tanggal: `20261126_add_scan_taxonomy.sql`, `20261129_add_gemini_scan_details.sql`, `20261129_add_taxon_info_cache.sql`, `20261129_add_users_and_owned_scans.sql`, lalu `20261129_add_api_rate_limits.sql`.
- Izinkan koneksi keluar HTTPS dari PHP ke `generativelanguage.googleapis.com`. Setelah upload, uji endpoint `api/gemini_test.php`.
- Foto riwayat disajikan melalui endpoint yang memeriksa pemilik akun. Pertahankan `uploads/identifikasi/.htaccess`; bila server mengabaikan `.htaccess`, konfigurasi server harus menolak akses langsung ke folder tersebut.
- Endpoint identifikasi membatasi tamu hingga 5 permintaan per jam dan akun masuk hingga 30 per jam per IP/akun. Endpoint uji Gemini dibatasi 20/60 permintaan per jam; login/registrasi dibatasi 10 per jam. Rate limit ini bukan pengganti firewall/WAF hosting.
- Foto yang dikirim untuk identifikasi diteruskan ke Gemini. Beri tahu pengguna dan jangan mengunggah foto pribadi tanpa persetujuan.

Folder `assets/models` berukuran besar (sekitar 737 MB). Halaman identifikasi yang aktif menggunakan Gemini, tetapi endpoint model lokal lama `api/identify.php` masih merujuk sebagian file di folder tersebut. Jangan mengecualikan model dari paket hosting sebelum menonaktifkan endpoint/fitur model lokal yang memerlukannya.

## Endpoint utama

- `GET api/account.php` memeriksa sesi akun.
- `POST api/account.php` menangani login, pendaftaran, dan logout.
- `GET api/history.php` mengembalikan statistik dan riwayat milik pengguna aktif.
- `GET api/photo.php?id=...` menyajikan foto hanya kepada pemilik identifikasi.
- `POST api/gemini_identify.php` menjalankan identifikasi Gemini dan menyimpan hasil hanya untuk pengguna yang masuk.
- `GET api/gemini_test.php` menguji akses ke model Gemini.
