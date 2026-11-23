<?php

use Illuminate\Support\Facades\Schedule;

/*
| Hosting tanpa proses permanen (GUIDE §3): semua dijalankan oleh cron
| `* * * * * php artisan schedule:run`.
*/

Schedule::command('exams:expire-overdue')->everyMinute()->withoutOverlapping();

Schedule::command('imports:prune')->daily();

Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
