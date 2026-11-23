# CLAUDE.md

Semua dokumentasi proyek ada di folder `docs/`. File ini memuat dokumen-dokumen itu supaya terbaca otomatis di setiap sesi Claude Code.

@docs/GUIDE.md
@docs/SECURITY.md
@docs/DECISIONS.md

Skema database: baca `docs/SCHEMA.md` sebelum membuat atau mengubah migrasi, model, atau relasi.

Deploy ke Hostinger: baca `docs/DEPLOY.md` sebelum mengubah skrip deploy, scheduler, atau konfigurasi produksi.

## Aturan dokumentasi

- Kalau keputusan desain berubah, perbarui `docs/DECISIONS.md` dan dokumen yang terdampak **dalam commit yang sama** dengan perubahan kodenya.
- Kalau `docs/SCHEMA.md` berbeda dari migrasi, migrasi yang benar. Perbarui `docs/SCHEMA.md` agar sesuai.
