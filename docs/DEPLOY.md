# Deploy ke Hostinger — Ikhtibar Online Sekolah Dai

Panduan memasang dan memperbarui aplikasi di **Hostinger Business** (akun yang sama dengan SIMTAD, DECISIONS #9, #21).
Batasan hosting ada di `docs/GUIDE.md` §3; syarat keamanan produksi di `docs/SECURITY.md` §10.

Ringkasnya: aplikasi diletakkan di `~/ikhtibar` (di luar `public_html`), dan document root subdomain diarahkan ke `~/ikhtibar/public` dengan symlink. Deploy dilakukan dari laptop dengan `scripts/deploy.sh`, yang mengirim kode lewat SSH (rsync) lalu menjalankan `composer install` dan migrasi di server.

> Hal yang ditandai **(cek)** adalah detail Hostinger yang bisa berbeda per akun. Pastikan di hPanel sebelum melanjutkan.

---

## A. Pemasangan pertama (sekali saja)

### 1. Subdomain dan HTTPS
1. hPanel → **Domains → Subdomains**: buat subdomain (mis. `ujian.simtad.or.id`; nama final masih pertanyaan terbuka di DECISIONS). Catat foldernya, biasanya `~/domains/simtad.or.id/public_html/<nama>` **(cek)**.
2. hPanel → **Security → SSL**: pasang SSL untuk subdomain, lalu aktifkan **Force HTTPS**.

### 2. PHP 8.4 dan ekstensi
Aplikasi butuh **PHP 8.4.1 ke atas** (Symfony 8 dan spatie/activitylog; `composer.json` mewajibkan `^8.4`).
1. hPanel → **Advanced → PHP Configuration**: pilih PHP 8.4 (atau lebih baru).
2. Tab **PHP Extensions**: pastikan aktif `intl`, `zip`, `gd`, `fileinfo`, `pdo_mysql`, `mbstring`, `openssl`, `curl`, `xml`, `dom`, `iconv`, `zlib`.
3. Tab **PHP Options**: `memory_limit` minimal `256M`, `upload_max_filesize` dan `post_max_size` minimal `25M` (impor PDF 20 MB).

### 3. Database
hPanel → **Databases → MySQL Databases**: buat database dan **user baru khusus Ikhtibar** (jangan memakai user SIMTAD), dengan password panjang dan unik. Nama keduanya diawali `u<angka>_`.

### 4. SSH, folder aplikasi, dan .env
1. hPanel → **Advanced → SSH Access**: aktifkan, catat host, port (biasanya `65002`), dan username **(cek)**. Tambahkan public key SSH laptop Anda supaya tidak perlu mengetik password.
2. Masuk lewat SSH, lalu cek versi PHP dan composer:
   ```bash
   php -v          # harus 8.4.x; kalau tidak, cari path PHP 8.4 (mis. /opt/alt/php84/usr/bin/php) (cek)
   composer -V     # Composer 2 tersedia di Hostinger (cek)
   mkdir -p ~/ikhtibar
   ```
3. Di laptop, dari folder proyek: salin `scripts/deploy.env.example` → `scripts/deploy.env`, isi host, port, path (`/home/u…/ikhtibar`), dan perintah PHP. File ini tidak masuk Git.
4. Jalankan `scripts/deploy.sh` sekali. Karena `.env` belum ada di server, skrip berhenti setelah mengirim file. Ini wajar.
5. Di server, buat `.env` dari template:
   ```bash
   cd ~/ikhtibar
   cp .env.production.example .env
   chmod 600 .env
   nano .env       # isi APP_URL, DB_*, BACKUP_PASSWORD; APP_KEY biarkan kosong
   ```
   `BACKUP_PASSWORD` minimal 16 karakter. **Simpan juga di pengelola password lembaga**: tanpa kata sandi ini backup tidak bisa dibuka.
6. Jalankan lagi `scripts/deploy.sh` dari laptop. Kali ini skrip memasang dependency, membuat `APP_KEY` (sekali saja), menjalankan migrasi, dan mengisi cache.

### 5. Arahkan subdomain ke folder `public/`
Di server, ganti folder subdomain dengan symlink ke `~/ikhtibar/public`:
```bash
SUB=~/domains/simtad.or.id/public_html/<nama>    # folder dari langkah 1 (cek)
ls -la "$SUB"                                     # pastikan isinya hanya file bawaan Hostinger
mv "$SUB" "$SUB.lama" && ln -s ~/ikhtibar/public "$SUB"
```
Hanya isi `public/` yang bisa diakses dari internet. `.env`, `storage/`, dan kode lain tetap di luar jangkauan. Setelah berhasil, hapus `"$SUB.lama"`.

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
Password diketik tersembunyi (minimal 10 karakter). Saat login pertama di `https://<subdomain>/guru`, admin wajib mengatur MFA. Akun pengajar berikutnya dibuat dari menu **Akun guru**.

### 8. Pemeriksaan akhir
```bash
php artisan ikhtibar:check --http
```
Semua baris wajib harus ✓. Baris `!` adalah peringatan, misalnya DeepSeek belum diisi. Opsi `--http` mengecek dari luar:
- `/.env` dan `/composer.json` harus 404/403,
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
