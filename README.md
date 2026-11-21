# Ikhtibar Online Sekolah Dai

Aplikasi ujian online untuk Sekolah Dai, terinspirasi exam.net. Tujuannya menyelesaikan masalah nilai ujian manual yang terlambat dibagikan.

## Status

Tahap dokumentasi. Kode aplikasi (Laravel) belum dibuat.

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

## Memulai dengan Claude Code

Folder ini **sudah tidak kosong**, sehingga `composer create-project laravel/laravel .` akan gagal. Pasang Laravel di folder sementara lalu pindahkan isinya. Perintah pertama yang disarankan untuk Claude Code:

> Baca CLAUDE.md dan docs/SCHEMA.md. Pasang Laravel 13 di folder sementara `_laravel`, pindahkan seluruh isinya (termasuk file tersembunyi) ke root repo tanpa menimpa CLAUDE.md, README.md, dan docs/, gabungkan .gitignore, lalu hapus `_laravel`. Setelah itu kerjakan Fase 1 saja, mulai dari migrasi dan model. Jangan lanjut ke Fase 2.

## Prasyarat lokal

- PHP 8.3+ dan Composer
- MySQL 8 (atau MariaDB yang kompatibel)
- Node.js (hanya untuk build aset Vite di lokal)
