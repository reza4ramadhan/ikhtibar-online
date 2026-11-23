<?php

/*
| Backup database terenkripsi (SECURITY §14, docs/DEPLOY.md). Dibuat oleh
| `php artisan ikhtibar:backup`: mingguan lewat scheduler, dan manual sebelum/sesudah ujian.
| File disimpan di storage/app/backups (privat); salinan ke tempat lain diunduh manual.
*/
return [
    // Kata sandi enkripsi (AES-256, openssl). Simpan juga di tempat lain: tanpa ini backup tidak bisa dibuka.
    'password' => env('BACKUP_PASSWORD'),

    // Jumlah file backup terbaru yang disimpan di server.
    'keep' => (int) env('BACKUP_KEEP', 8),

    // Path biner di server (kosong = cari di PATH).
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    'openssl' => env('BACKUP_OPENSSL', 'openssl'),
];
