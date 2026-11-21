<?php

namespace App\Console\Commands;

use App\Services\ExamLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('exams:expire-overdue')]
#[Description('Kumpulkan otomatis sesi ujian yang sudah melewati deadline_at')]
class ExpireOverdueSessions extends Command
{
    public function handle(ExamLifecycle $lifecycle): int
    {
        $count = $lifecycle->expireOverdueSessions();
        if ($count > 0) {
            $this->info("{$count} sesi dikumpulkan otomatis.");
        }

        return self::SUCCESS;
    }
}
