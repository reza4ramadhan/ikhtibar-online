# Ikhtibar Online Sekolah Dai

Aplikasi ujian online untuk Sekolah Dai, terinspirasi exam.net. Tujuannya menyelesaikan masalah nilai ujian manual yang terlambat dibagikan.

## Status

Fase 1 sedang dikerjakan. Sudah ada: Laravel 13 + Pest, migrasi dan model Fase 1, `ExamClock` (rumus waktu), `ExamLifecycle` (masuk dengan kode + pilih nama, lobi, mulai serentak, kumpul/kumpul otomatis), `ScoringService`, dan test-nya. Belum: panel Filament untuk guru, halaman ujian siswa (Blade + Alpine), dan ekspor Excel.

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
