# Ikhtibar Online Sekolah Dai

Aplikasi ujian online untuk Sekolah Dai, terinspirasi exam.net. Tujuannya menyelesaikan masalah nilai ujian manual yang terlambat dibagikan.

## Status

Fase 1 sedang dikerjakan. Sudah ada: Laravel 13 + Pest, migrasi dan model Fase 1, `ExamClock` (rumus waktu), `ExamLifecycle` (masuk dengan kode + pilih nama, lobi, mulai serentak, kumpul/kumpul otomatis), `ScoringService`, dan test-nya. Halaman siswa S-01–S-06 (Blade + Alpine build CSP) beserta endpoint-nya juga sudah ada. Belum: panel Filament untuk guru dan ekspor Excel.

Coba alur siswa di lokal: `php artisan migrate:fresh --seed --seeder=DemoSeeder`, `npm run build`, `php artisan serve`, buka `/masuk` dengan kode `DEMO23`, lalu mulai ujian dari `php artisan tinker`: `app(App\Services\ExamLifecycle::class)->start(App\Models\Exam::first());`.

Desain layar: [canvas](https://claude.ai/artifact/BKSuFgxWoro9LkBo5NJAiv) · Design system: [Ikhtibar](https://claude.ai/artifact/1AFtpbPdvEskRRkbzu4hvq)

## Struktur

```
CLAUDE.md            ← dibaca otomatis oleh Claude Code; memuat dokumen di docs/
README.md
docs/
  GUIDE.md           ← panduan pengembangan: stack, batasan hosting, aturan ujian, fase
  SCHEMA.md          ← skema database
  SECURITY.md        ← panduan keamanan (wajib dipatuhi)
  DECISIONS.md       ← catatan keputusan + pertanyaan terbuka
```

## Menjalankan di lokal

```bash
composer install
cp .env.example .env        # lokal boleh DB_CONNECTION=sqlite
php artisan key:generate
php artisan migrate
./vendor/bin/pest
```

## Prasyarat lokal

- PHP 8.3+ dan Composer
- MySQL 8 (atau MariaDB yang kompatibel)
- Node.js (hanya untuk build aset Vite di lokal)
