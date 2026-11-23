<?php

use App\Console\Commands\ProductionCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Hosting tanpa proses permanen (GUIDE §3): semua dijalankan oleh cron
| `* * * * * php artisan schedule:run`.
*/

Schedule::command('exams:expire-overdue')->everyMinute()->withoutOverlapping();

Schedule::command('imports:prune')->daily();

// Tanda cron berjalan, dibaca oleh `php artisan ikhtibar:check`. Angka, bukan objek: cache tidak
// meng-unserialize objek (config cache.serializable_classes).
Schedule::call(fn () => Cache::put(ProductionCheck::HEARTBEAT_KEY, now()->getTimestamp(), now()->addDay()))
    ->name('heartbeat')->everyMinute();

// SECURITY §14: backup terenkripsi mingguan (Minggu 02.00 WITA). Manual: sebelum dan sesudah ujian.
Schedule::command('ikhtibar:backup')->weeklyOn(0, '02:00')->timezone('Asia/Makassar')->withoutOverlapping();

// Terakhir: job impor AI bisa berjalan beberapa menit dan schedule:run menjalankan tugas berurutan.
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
