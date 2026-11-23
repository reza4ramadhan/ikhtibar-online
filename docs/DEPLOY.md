# Deploy ke Hostinger — Ikhtibar Online Sekolah Dai

Panduan memasang dan memperbarui aplikasi di **Hostinger Business** (akun yang sama dengan SIMTAD) di **`https://ujian.simtad.or.id`** (DECISIONS #9, #21, #22).
Batasan hosting ada di `docs/GUIDE.md` §3; syarat keamanan produksi di `docs/SECURITY.md` §10.

Ringkasnya: aplikasi diletakkan di `~/ikhtibar` (di luar `public_html`), dan folder subdomain `~/domains/simtad.or.id/public_html/ujian` diganti symlink ke `~/ikhtibar/public`. Deploy dilakukan dari laptop dengan `scripts/deploy.sh`, yang mengirim kode lewat SSH (rsync) lalu menjalankan `composer install` dan migrasi di server.

> Hal yang ditandai **(cek)** adalah detail Hostinger yang bisa berbeda per akun. Pastikan di hPanel sebelum melanjutkan.

---

## A. Pemasangan pertama (sekali saja)

### 1. Subdomain dan HTTPS
1. ✓ Subdomain `ujian.simtad.or.id` sudah dibuat di hPanel, dengan folder `~/domains/simtad.or.id/public_html/ujian`. Folder ini juga terjangkau lewat `simtad.or.id/ujian/`, karena itu kode aplikasi **tidak** ditaruh di sana (DECISIONS #22).
2. hPanel → **Security → SSL**: pasang SSL untuk subdomain, lalu aktifkan **Force HTTPS**.

### 2. PHP 8.4 (tanpa mengubah SIMTAD)
Aplikasi butuh **PHP 8.4.1 ke atas** (Symfony 8 dan spatie/activitylog; `composer.json` mewajibkan `^8.4`). SIMTAD di `simtad.or.id` memakai PHP 7.4, jadi **versi PHP di hPanel → PHP Configuration jangan diubah**.
- **Web:** `public/.htaccess` berisi blok `<IfModule LiteSpeed>` dengan `SetHandler application/x-lsphp84`, sesuai saran support Hostinger. Blok yang sama menaikkan batas upload (25 MB) dan memori (256 MB), karena opsi PHP tingkat paket tidak ikut ke override ini. Semua ikut terpasang saat deploy; tidak ada yang perlu diatur di hPanel.
- **Terminal, composer, dan cron:** pakai path lengkap PHP 8.4, misalnya `/opt/alt/php84/usr/bin/php` (cek dengan `ls /opt/alt/php8*/usr/bin/php`), di `DEPLOY_PHP` dan di perintah cron.
- Ekstensi yang dibutuhkan: `intl`, `zip`, `gd`, `fileinfo`, `pdo_mysql`, `mbstring`, `openssl`, `curl`, `xml`, `dom`, `iconv`, `zlib`. `ikhtibar:check` memeriksanya untuk PHP CLI. Untuk web, halaman `/masuk` yang terbuka tanpa error menandakan PHP 8.4 dan ekstensinya aktif.

### 3. Database
hPanel → **Databases → MySQL Databases**: buat database dan **user baru khusus Ikhtibar** (jangan memakai user SIMTAD), dengan password panjang dan unik. Nama keduanya diawali `u<angka>_`.

### 4. SSH, folder aplikasi, dan .env
1. hPanel → **Advanced → SSH Access**: aktifkan, catat host, port (biasanya `65002`), dan username **(cek)**. Tambahkan public key SSH laptop Anda supaya tidak perlu mengetik password.
2. Masuk lewat SSH, lalu cek versi PHP dan composer:
   ```bash
   php -v                        # `php` bawaan akun mengikuti situs utama (SIMTAD: 7.4)
   ls /opt/alt/php8*/usr/bin/php # cari PHP 8.4 CLI; path ini dipakai di DEPLOY_PHP dan cron (cek)
   composer -V     # Composer 2 tersedia di Hostinger (cek)
   mkdir -p ~/ikhtibar
   ```
3. Di laptop, dari folder proyek: salin `scripts/deploy.env.example` → `scripts/deploy.env`, isi host, port, path (`/home/u…/ikhtibar`), kunci SSH, dan **path lengkap PHP 8.4**. File ini tidak masuk Git.
   - Skrip menolak `DEPLOY_PATH` yang bukan folder bernama `ikhtibar`, atau yang berada di dalam `public_html`/`domains/`. Alasannya: rsync `--delete` menghapus isi folder tujuan, dan akun SSH yang sama juga memegang file SIMTAD.
   - Composer dijalankan dengan `DEPLOY_PHP`, bukan `php` bawaan akun.
4. Jalankan `scripts/deploy.sh` sekali. Karena `.env` belum ada di server, skrip berhenti setelah mengirim file. Ini wajar.
5. Di server, buat `.env` dari template:
   ```bash
   cd ~/ikhtibar
   cp .env.production.example .env
   chmod 600 .env
   nano .env       # isi DB_* dan BACKUP_PASSWORD; APP_URL sudah https://ujian.simtad.or.id; APP_KEY biarkan kosong
   ```
   `BACKUP_PASSWORD` minimal 16 karakter. **Simpan juga di pengelola password lembaga**: tanpa kata sandi ini backup tidak bisa dibuka.
6. Jalankan lagi `scripts/deploy.sh` dari laptop. Kali ini skrip memasang dependency, membuat `APP_KEY` (sekali saja), menjalankan migrasi, dan mengisi cache.

### 5. Arahkan subdomain ke folder `public/`
Di server, ganti folder subdomain dengan symlink ke `~/ikhtibar/public`:
```bash
SUB=~/domains/simtad.or.id/public_html/ujian
ls -la "$SUB"                                     # pastikan isinya hanya file bawaan Hostinger
mv "$SUB" ~/ujian.lama && ln -s ~/ikhtibar/public "$SUB"
```
- Hanya isi `public/` yang bisa diakses dari internet. `.env`, `storage/`, dan kode lain tetap di luar jangkauan.
- Folder lama dipindah ke luar `public_html` supaya tidak bisa diakses. Hapus `~/ujian.lama` setelah situs berjalan.
- `public/.htaccess` mengalihkan `simtad.or.id/ujian/…` ke `https://ujian.simtad.or.id/…`, jadi aplikasi hanya punya satu alamat.
- Kalau setelah symlink halaman tampil 403/404, kemungkinan server tidak mengikuti symlink. Kembalikan folder lama (`rm "$SUB" && mv ~/ujian.lama "$SUB"`) dan beri tahu pengembang: alternatifnya, folder itu diisi salinan `public/` dengan path `index.php` disesuaikan, dan skrip deploy perlu diubah.

### 6. Cron (scheduler)
hPanel → **Advanced → Cron Jobs**: tambah cron **setiap menit** dengan perintah (path PHP sama dengan langkah 4) **(cek)**:
```
/usr/bin/php /home/u…/ikhtibar/artisan schedule:run
```
Scheduler menjalankan:
- kumpul otomatis sesi yang lewat waktu (tiap menit),
- antrean impor AI (tiap menit),
- penghapusan PDF impor lama (harian),
- backup terenkripsi (Minggu 02.00 WITA),
- tanda "cron hidup" yang dibaca `ikhtibar:check`.

### 7. Akun admin pertama
```bash
cd ~/ikhtibar && php artisan ikhtibar:make-admin akademik@… "Bagian Akademik"
```
Password diketik tersembunyi (minimal 10 karakter). Saat login pertama di `https://ujian.simtad.or.id/guru`, admin wajib mengatur MFA. Akun pengajar berikutnya dibuat dari menu **Akun guru**.

### 8. Pemeriksaan akhir
```bash
php artisan ikhtibar:check --http
```
Semua baris wajib harus ✓. Baris `!` adalah peringatan, misalnya DeepSeek belum diisi. Opsi `--http` mengecek dari luar:
- `/.env` dan `/composer.json` harus 404/403 di `ujian.simtad.or.id`,
- `simtad.or.id/ujian/.env` tidak terbuka, dan `simtad.or.id/ujian/masuk` dialihkan ke `ujian.simtad.or.id` (`APP_ALT_URLS`),
- HTTPS dipaksa,
- HSTS dan `X-Frame-Options` aktif.

Lalu jalankan checklist **sebelum dipakai ujian sungguhan** di bagian D.

---

## B. Memperbarui aplikasi (setiap rilis)

Dari laptop, setelah semua perubahan di-commit:
```bash
scripts/deploy.sh
```
Urutan yang dijalankan skrip:
1. Menolak kalau ada perubahan yang belum di-commit.
2. Menjalankan seluruh test.
3. Build aset Vite.
4. **Menolak deploy kalau ada ujian di lobi atau sedang berjalan** (`ikhtibar:check --before-deploy`).
5. Mengirim isi commit lewat rsync. `.env`, `storage/`, dan `vendor/` di server tidak disentuh.
6. Di server: `artisan down` → `composer install --no-dev` → `migrate --force` → `optimize` → `artisan up`.
7. Menjalankan `ikhtibar:check --http`.

Aturan:
- **Jangan deploy saat ada ujian.** `FORCE=1` hanya untuk keadaan darurat, setelah memastikan tidak ada siswa yang sedang mengerjakan.
- Ambil backup manual sebelum rilis yang berisi migrasi: `php artisan ikhtibar:backup --label=sebelum-rilis`.
- Jangan pernah menjalankan `migrate:fresh`, `db:wipe`, atau `key:generate` di produksi.
- Gladi tanpa server: `DRY_RUN=/tmp/rilis scripts/deploy.sh` menyiapkan paket rilis di folder itu.

---

## C. Backup dan pemulihan (SECURITY §14)

Backup otomatis tiap Minggu 02.00 WITA. Backup manual:
```bash
php artisan ikhtibar:backup --label=sebelum-uts     # sebelum ujian
php artisan ikhtibar:backup --label=sesudah-uts     # sesudah ujian
```
- Isinya `mysqldump` → gzip → AES-256 (openssl), disimpan di `~/ikhtibar/storage/app/backups/`. Server menyimpan 8 file terbaru (`BACKUP_KEEP`).
- **Salinan di luar server wajib** (backup Hostinger saja tidak cukup). Setelah setiap ujian, unduh file terbaru ke penyimpanan lembaga:
  ```bash
  scp -P 65002 u…@host:ikhtibar/storage/app/backups/ikhtibar-*-sesudah-uts.sql.gz.enc .
  ```
  File ini terenkripsi, jadi aman disimpan di drive lembaga.

**Memulihkan** (uji minimal sekali sebelum go-live, ke database kosong):
```bash
export BACKUP_PASSWORD='…'
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in FILE.sql.gz.enc -pass env:BACKUP_PASSWORD \
  | gunzip | mysql -u USER -p NAMA_DATABASE
```
Prosedur ini sudah diuji di MySQL lokal: jumlah baris semua tabel dan isi soal (termasuk teks Arab) identik.

---

## D. Sebelum dipakai ujian sungguhan

- [ ] `php artisan ikhtibar:check --http` semua ✓.
- [ ] Uji pemulihan backup ke database kosong (bagian C).
- [ ] Uji beban ±40 siswa simulasi, pantau **Resource Usage** di hPanel (`docs/GUIDE.md` §12).
- [ ] Uji impor PDF dengan DeepSeek sungguhan, kalau fitur ini akan dipakai (`docs/GUIDE.md` §12).
- [ ] Uji coba 1–2 siswa di HP dan laptop nyata: masuk, kunci layar, buka kunci, kumpulkan, ekspor nilai.
- [ ] Paket Hostinger diperpanjang (berakhir **2026-12-05**, DECISIONS #9).
- [ ] Checklist hari ujian di `docs/SECURITY.md` §15.

---

## E. Kalau ada masalah

| Gejala | Periksa |
|---|---|
| Halaman 500 | `storage/logs/laravel-YYYY-MM-DD.log`. Jangan menyalakan `APP_DEBUG` di produksi. |
| Siswa tidak terkumpul otomatis / impor AI tidak jalan | Cron belum aktif: `ikhtibar:check` baris "Cron scheduler berjalan". |
| Impor AI macet | `php artisan queue:failed`; jalankan ulang dengan `php artisan queue:retry all`. |
| Tampilan panel guru polos (CSS hilang) | `php artisan filament:upgrade && php artisan optimize`. |
| Setelah mengubah `.env` tidak berpengaruh | `php artisan optimize` (konfigurasi di-cache). |
| Server tidak bisa diakses saat ujian | Jalankan rencana cadangan kertas (`docs/SECURITY.md` §16). |
