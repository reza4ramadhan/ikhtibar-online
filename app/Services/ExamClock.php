<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ExamSession;
use Carbon\CarbonImmutable;

/**
 * Satu-satunya tempat rumus waktu ujian (GUIDE §5 aturan 3, DECISIONS #11):
 * deadline_at = min(exam.ends_at, exam.started_at + duration + extra_minutes).
 */
class ExamClock
{
    public function deadlineFor(Exam $exam, int $extraMinutes = 0): ?CarbonImmutable
    {
        if ($exam->started_at === null) {
            return null;
        }

        $deadline = $exam->started_at->addMinutes($exam->duration_minutes + $extraMinutes);

        if ($exam->ends_at !== null && $exam->ends_at->lessThan($deadline)) {
            return $exam->ends_at;
        }

        return $deadline;
    }

    public function isPastDeadline(ExamSession $session, ?CarbonImmutable $now = null): bool
    {
        return $session->deadline_at !== null
            && ($now ?? CarbonImmutable::now())->greaterThanOrEqualTo($session->deadline_at);
    }
}
