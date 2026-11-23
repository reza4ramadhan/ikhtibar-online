# Ikhtibar Online Sekolah Dai

Aplikasi ujian online untuk Sekolah Dai, terinspirasi exam.net. Tujuannya menyelesaikan masalah nilai ujian manual yang terlambat dibagikan.

## Status

Fase 1 sedang dikerjakan. Sudah ada: Laravel 13 + Pest, migrasi dan model Fase 1, `ExamClock` (rumus waktu), `ExamLifecycle` (masuk dengan kode + pilih nama, lobi, mulai serentak, kumpul/kumpul otomatis), `ScoringService`, dan test-nya. Halaman siswa S-01–S-06 (Blade + Alpine build CSP) dan panel guru `/guru` (Filament 5 + MFA: daftar & editor ujian, kelas & siswa + impor Excel, lobi/monitoring, master data, akun guru) juga sudah ada. Tampilan panel guru mengikuti prototype dan design system (G-01–G-08). Halaman Hasil (G-10) dengan perbaikan nilai/kunci, rilis hasil, ekspor Excel, dan lembar jawaban siap cetak juga sudah ada. **Fase 1 selesai.** **Fase 2 selesai:** kunci layar (S-05), buka kunci dan buka semua, pindah perangkat dengan izin pengawas, detail siswa dengan log kejadian (G-09). Berikutnya: Fase 3 (impor soal dari PDF dengan AI).

Coba alur siswa di lokal: `php artisan migrate:fresh --seed --seeder=DemoSeeder`, `npm run build`, `php artisan serve`, buka `/masuk` dengan kode `DEMO23`, lalu login guru di `/guru` (`guru@demo.test` / `password-demo-123`; kode MFA dicetak oleh seeder) dan tekan **Mulai ujian** di halaman Lobi.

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
