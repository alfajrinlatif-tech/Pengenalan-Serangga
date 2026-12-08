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
- Set environment variables di panel hosting: `APP_ENV=production`, `APP_SECRET` berupa secret acak minimal 32 karakter, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, dan `GEMINI_API_KEY`. Set `DB_PORT` bila provider database memakai port selain 3306. Gunakan akun database khusus non-root dengan password kuat. `DB_PASS` production tidak boleh kosong.
- Jangan upload `.env` ke hosting atau commit ke Git. `.env.example` hanya template. Konfigurasi lokal `.env` dilindungi oleh `.htaccess`; untuk Nginx, tambahkan aturan server yang menolak akses ke dotfiles, file `.sql`, `api/config.php`, dan `api/env.php`.
- Import `api/schema.sql` untuk database baru. Untuk database lama, jalankan migrasi yang belum diterapkan sesuai urutan tanggal: `20261129_add_gemini_scan_details.sql`, `20261129_add_users_and_owned_scans.sql`, lalu `20261129_add_api_rate_limits.sql`.
- Izinkan koneksi keluar HTTPS dari PHP ke `generativelanguage.googleapis.com`. Setelah upload, uji endpoint `api/gemini_test.php`.
- Foto riwayat disajikan melalui endpoint yang memeriksa pemilik akun. Pertahankan `uploads/identifikasi/.htaccess`; bila server mengabaikan `.htaccess`, konfigurasi server harus menolak akses langsung ke folder tersebut.
- Endpoint identifikasi membatasi tamu hingga 5 permintaan per jam dan akun masuk hingga 30 per jam per IP/akun. Endpoint uji Gemini dibatasi 20/60 permintaan per jam; login/registrasi dibatasi 10 per jam. Rate limit ini bukan pengganti firewall/WAF hosting.
- Foto yang dikirim untuk identifikasi diteruskan ke Gemini. Beri tahu pengguna dan jangan mengunggah foto pribadi tanpa persetujuan.

## Deploy ke Railway

1. Deploy repository ini sebagai **Docker service**. Railway akan menggunakan `Dockerfile` di root untuk menjalankan PHP dan Apache; jangan deploy sebagai static site.
2. Tambahkan MySQL di Railway, lalu atur Variables pada service aplikasi:
   - `APP_ENV=production`
   - `APP_SECRET` = secret acak minimal 32 karakter
   - `DB_HOST`, `DB_NAME`, `DB_USER`, dan `DB_PASS` = detail koneksi MySQL. Bila provider memberi port non-default, set juga `DB_PORT`.
   - `GEMINI_API_KEY` = API key Gemini
   - Opsional: `GEMINI_MODEL=gemini-3.5-flash-lite`
3. Import `api/schema.sql` ke database Railway. Jika database sudah berisi tabel, jalankan migrasi yang belum diterapkan sesuai urutan pada bagian persiapan production di atas.
4. Deploy ulang, lalu buka `/api/account.php` pada domain Railway. Endpoint ini harus membalas JSON dengan status HTTP 200. Jangan menguji `gemini_identify.php` dengan membuka URL langsung di browser; endpoint tersebut hanya menerima POST berisi foto.
5. Setelah endpoint akun membalas JSON, coba pendaftaran dan identifikasi dari halaman aplikasi. Untuk mendiagnosis kegagalan, periksa URL dan status request `api/account.php` atau `api/gemini_identify.php` pada tab Network di Developer Tools.

Jangan memasukkan isi `.env` ke repository. Railway membaca konfigurasi dari Variables; `.dockerignore` juga mencegah file `.env` lokal masuk ke image.

## Endpoint utama

- `GET api/account.php` memeriksa sesi akun.
- `POST api/account.php` menangani login, pendaftaran, dan logout.
- `GET api/history.php` mengembalikan statistik dan riwayat milik pengguna aktif.
- `GET api/photo.php?id=...` menyajikan foto hanya kepada pemilik identifikasi.
- `POST api/gemini_identify.php` menjalankan identifikasi Gemini dan menyimpan hasil hanya untuk pengguna yang masuk.
- `GET api/gemini_test.php` menguji akses ke model Gemini.
