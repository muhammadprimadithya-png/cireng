# Toko Bakso Aci & Cireng Keju

Website pemesanan berbasis PHP 8.1+ dan SQLite. Produk dan pesanan tersimpan di server; data produk, status pesanan, dan laporan dikelola melalui panel admin.

## Menjalankan di XAMPP

1. Pastikan PHP CLI dan ekstensi `pdo_sqlite` aktif. Jalankan Apache di XAMPP.
2. Buka Command Prompt, lalu jalankan:

   ```text
   cd C:\xampp\htdocs\sara
   C:\xampp\php\php.exe setup.php
   ```

3. Ikuti prompt untuk membuat username dan password admin. Password harus minimal 6 karakter. Setup hanya dapat membuat akun pertama dan hanya berjalan dari CLI.
4. Buka `http://localhost/sara/`, pilih **Admin**, lalu login dan tambahkan produk.

Jika password tidak bisa digunakan, reset dari Command Prompt dengan `C:\xampp\php\php.exe reset-admin.php` di folder website. Masukkan username akun dan password baru minimal 6 karakter saat diminta. Skrip reset hanya bisa dijalankan dari CLI, memakai database yang sama dengan website, dan tidak mengubah produk atau pesanan.

Database SQLite dibuat di `C:\xampp\sara-private\store.sqlite`, di luar document root `htdocs`. Pastikan akun yang menjalankan Apache dapat menulis ke folder database. Untuk instalasi lain, set environment variable `SARA_DB_PATH` ke lokasi database yang dapat ditulis PHP dan tidak dapat diakses melalui web.

## Deploy ke Vercel

Vercel menjalankan API Node.js di `api/index.js`; API PHP dan SQLite hanya digunakan untuk XAMPP. Data Vercel memerlukan PostgreSQL persisten dan tidak diimpor dari database lokal.

1. Buat database PostgreSQL terkelola (misalnya Neon) dan siapkan connection string-nya.
2. Pada **Vercel → Project → Settings → Environment Variables**, tambahkan:
   - `DATABASE_URL`: connection string PostgreSQL.
   - `SESSION_SECRET`: secret acak minimal 32 karakter.
   - `ADMIN_SETUP_KEY`: kunci setup acak minimal 32 karakter.
3. Untuk membuat secret, jalankan `node -e "console.log(require('crypto').randomBytes(32).toString('base64url'))"` di terminal lokal. Buat nilai berbeda untuk kedua variabel rahasia, dan jangan masukkan nilainya ke repositori.
4. Deploy ulang. Buka menu **Admin** di website; bila database belum memiliki admin dan kunci setup tersedia, formulir **Setup Admin Pertama** akan muncul. Masukkan `ADMIN_SETUP_KEY`, username, dan password minimal 6 karakter.
5. Setup hanya dapat berhasil satu kali per database. Simpan kredensial admin dengan aman. Jika formulir tidak muncul, periksa Vercel Function Logs dan pastikan ketiga environment variables tersedia pada environment deployment yang aktif.

`/api.php` diarahkan ke Node.js Function untuk mempertahankan kompatibilitas frontend. File PHP lokal dikecualikan dari deployment Vercel. Tanpa `DATABASE_URL` atau `SESSION_SECRET`, API mengembalikan error konfigurasi JSON yang eksplisit; database serverless lokal tidak digunakan.

## Fitur

- Beranda, katalog produk, pencarian, detail/harga, dan keranjang.
- Admin dapat mengunggah gambar produk JPEG/PNG/WebP hingga 2 MB; server memvalidasi dimensi dan mengonversi gambar menjadi JPEG sebelum disimpan.
- Checkout dengan perhitungan ulang harga di server, riwayat pesanan privat, serta konfirmasi WhatsApp.
- Login admin dengan password hash, sesi HttpOnly/SameSite, perlindungan CSRF, dan pembatasan percobaan login.
- CRUD/status aktif produk, pengelolaan status pesanan, dan ringkasan penjualan.

Pesanan pengunjung hanya bisa dibuka menggunakan token acak yang disimpan di browser pemesan. Produk dan harga pada checkout selalu diverifikasi kembali dari database agar perubahan harga pada browser tidak dapat mengubah total.

## Catatan keamanan sebelum dipublikasikan

- Gunakan PHP yang masih didukung dan batasi izin file database serta folder privat. Apache mengarahkan host non-lokal ke HTTPS; API juga menolak HTTP di luar loopback. `localhost`/`127.0.0.1` tetap dapat dipakai untuk pengembangan lokal.
- Untuk TLS yang berakhir di reverse proxy, konfigurasikan Apache hanya menerima HTTPS status dari proxy tepercaya agar variabel `HTTPS` disetel dengan benar. Jangan mempercayai `X-Forwarded-Proto` dari klien umum.
- Atur `SARA_DB_PATH` ke lokasi di luar web root pada hosting; jangan letakkan database di folder publik.
- `.htaccess` memasang pengalihan HTTPS dan security headers untuk Apache. Pada server lain, atur pengalihan HTTPS, HSTS, headers setara, dan cegah akses web ke `bootstrap.php`/`setup.php`.
- Backup database secara berkala dengan salinan yang terlindungi. Jangan mengunggah database, password, atau token pesanan ke repositori.
- Nomor WhatsApp toko saat ini disetel di `index.html` sebagai `WA_NUMBER`; ubah sebelum digunakan bila nomor toko berbeda.

# Toko Bakso Aci & Cireng Keju

Website pemesanan berbasis PHP 8.1+ dan SQLite. Produk dan pesanan tersimpan di server; data produk, status pesanan, dan laporan dikelola melalui panel admin.

## Menjalankan di XAMPP

1. Pastikan PHP CLI dan ekstensi `pdo_sqlite` aktif. Jalankan Apache di XAMPP.
2. Buka Command Prompt, lalu jalankan:

   ```text
   cd C:\xampp\htdocs\sara
   C:\xampp\php\php.exe setup.php
   ```

3. Ikuti prompt untuk membuat username dan password admin. Password harus minimal 6 karakter. Setup hanya dapat membuat akun pertama dan hanya berjalan dari CLI.
4. Buka `http://localhost/sara/`, pilih **Admin**, lalu login dan tambahkan produk.

Jika password tidak bisa digunakan, reset dari Command Prompt dengan `C:\xampp\php\php.exe reset-admin.php` di folder website. Masukkan username akun dan password baru minimal 6 karakter saat diminta. Skrip reset hanya bisa dijalankan dari CLI, memakai database yang sama dengan website, dan tidak mengubah produk atau pesanan.

Database SQLite dibuat di `C:\xampp\sara-private\store.sqlite`, di luar document root `htdocs`. Pastikan akun yang menjalankan Apache dapat menulis ke folder database. Untuk instalasi lain, set environment variable `SARA_DB_PATH` ke lokasi database yang dapat ditulis PHP dan tidak dapat diakses melalui web.

## Deploy ke Vercel

Vercel menjalankan API Node.js di `api/index.js`; API PHP dan SQLite hanya digunakan untuk XAMPP. Data Vercel memerlukan PostgreSQL persisten dan tidak diimpor dari database lokal.

1. Buat database PostgreSQL terkelola (misalnya Neon) dan siapkan connection string-nya.
2. Pada **Vercel → Project → Settings → Environment Variables**, tambahkan:
   - `DATABASE_URL`: connection string PostgreSQL.
   - `SESSION_SECRET`: secret acak minimal 32 karakter.
   - `ADMIN_SETUP_KEY`: kunci setup acak minimal 32 karakter.
3. Untuk membuat secret, jalankan `node -e "console.log(require('crypto').randomBytes(32).toString('base64url'))"` di terminal lokal. Buat nilai berbeda untuk kedua variabel rahasia, dan jangan masukkan nilainya ke repositori.
4. Deploy ulang. Buka menu **Admin** di website; bila database belum memiliki admin dan kunci setup tersedia, formulir **Setup Admin Pertama** akan muncul. Masukkan `ADMIN_SETUP_KEY`, username, dan password minimal 6 karakter.
5. Setup hanya dapat berhasil satu kali per database. Simpan kredensial admin dengan aman. Jika formulir tidak muncul, periksa Vercel Function Logs dan pastikan ketiga environment variables tersedia pada environment deployment yang aktif.

`/api.php` diarahkan ke Node.js Function untuk mempertahankan kompatibilitas frontend. File PHP lokal dikecualikan dari deployment Vercel. Tanpa `DATABASE_URL` atau `SESSION_SECRET`, API mengembalikan error konfigurasi JSON yang eksplisit; database serverless lokal tidak digunakan.

## Fitur

- Beranda, katalog produk, pencarian, detail/harga, dan keranjang.
- Admin dapat mengunggah gambar produk JPEG/PNG/WebP hingga 2 MB; server memvalidasi dimensi dan mengonversi gambar menjadi JPEG sebelum disimpan.
- Checkout dengan perhitungan ulang harga di server, riwayat pesanan privat, serta konfirmasi WhatsApp.
- Login admin dengan password hash, sesi HttpOnly/SameSite, perlindungan CSRF, dan pembatasan percobaan login.
- CRUD/status aktif produk, pengelolaan status pesanan, dan ringkasan penjualan.

Pesanan pengunjung hanya bisa dibuka menggunakan token acak yang disimpan di browser pemesan. Produk dan harga pada checkout selalu diverifikasi kembali dari database agar perubahan harga pada browser tidak dapat mengubah total.

## Catatan keamanan sebelum dipublikasikan

- Gunakan PHP yang masih didukung dan batasi izin file database serta folder privat. Apache mengarahkan host non-lokal ke HTTPS; API juga menolak HTTP di luar loopback. `localhost`/`127.0.0.1` tetap dapat dipakai untuk pengembangan lokal.
- Untuk TLS yang berakhir di reverse proxy, konfigurasikan Apache hanya menerima HTTPS status dari proxy tepercaya agar variabel `HTTPS` disetel dengan benar. Jangan mempercayai `X-Forwarded-Proto` dari klien umum.
- Atur `SARA_DB_PATH` ke lokasi di luar web root pada hosting; jangan letakkan database di folder publik.
- `.htaccess` memasang pengalihan HTTPS dan security headers untuk Apache. Pada server lain, atur pengalihan HTTPS, HSTS, headers setara, dan cegah akses web ke `bootstrap.php`/`setup.php`.
- Backup database secara berkala dengan salinan yang terlindungi. Jangan mengunggah database, password, atau token pesanan ke repositori.
- Nomor WhatsApp toko saat ini disetel di `index.html` sebagai `WA_NUMBER`; ubah sebelum digunakan bila nomor toko berbeda.
