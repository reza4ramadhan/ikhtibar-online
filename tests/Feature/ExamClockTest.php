<?php

use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Services\ExamClock;
use App\Services\ExamLifecycle;
use Carbon\CarbonImmutable;

beforeEach(fn () => CarbonImmutable::setTestNow('2026-11-21 00:00:00'));

it('menghitung deadline dari waktu mulai serentak ujian', function () {
    $exam = Exam::factory()->open(CarbonImmutable::now())->make(['duration_minutes' => 90]);

    expect(app(ExamClock::class)->deadlineFor($exam)->toDateTimeString())->toBe('2026-11-21 01:30:00');
});

it('menambahkan extra_minutes', function () {
    $exam = Exam::factory()->open(CarbonImmutable::now())->make(['duration_minutes' => 90]);

    expect(app(ExamClock::class)->deadlineFor($exam, 10)->toDateTimeString())->toBe('2026-11-21 01:40:00');
});

it('tidak melewati batas mutlak ends_at', function () {
    $exam = Exam::factory()->open(CarbonImmutable::now())->make([
        'duration_minutes' => 90,
        'ends_at' => CarbonImmutable::parse('2026-11-21 01:00:00'),
    ]);

    expect(app(ExamClock::class)->deadlineFor($exam, 30)->toDateTimeString())->toBe('2026-11-21 01:00:00');
});

it('tidak punya deadline sebelum ujian dimulai', function () {
    $exam = Exam::factory()->ready()->make();

    expect(app(ExamClock::class)->deadlineFor($exam))->toBeNull();
});

it('memulai semua siswa di lobi dengan deadline yang sama', function () {
    [$exam] = readyExamWithStudent(['duration_minutes' => 45]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id]);
    $lifecycle = app(ExamLifecycle::class);
    [$a] = $lifecycle->join($exam, Student::factory()->create(['cohort_id' => $exam->cohort_id]));
    [$b] = $lifecycle->join($exam, Student::factory()->create(['cohort_id' => $exam->cohort_id]));

    expect($a->status)->toBe(SessionStatus::Waiting);

    CarbonImmutable::setTestNow('2026-11-21 00:05:00');
    $lifecycle->start($exam);

    foreach ([$a, $b] as $s) {
        $s->refresh();
        expect($s->status)->toBe(SessionStatus::Active)
            ->and($s->deadline_at->toDateTimeString())->toBe('2026-11-21 00:50:00')
            ->and($s->layoutQuestionIds())->toHaveCount(1);
    }
});

it('memberi siswa yang terlambat sisa waktu yang sama', function () {
    [$exam, $student] = readyExamWithStudent(['duration_minutes' => 45]);
    app(ExamLifecycle::class)->start($exam);

    CarbonImmutable::setTestNow('2026-11-21 00:20:00');
    [$late] = app(ExamLifecycle::class)->join($exam->fresh(), $student);

    expect($late->status)->toBe(SessionStatus::Active)
        ->and($late->deadline_at->toDateTimeString())->toBe('2026-11-21 00:45:00');
});

it('menghitung ulang deadline saat pengawas menambah waktu', function () {
    $exam = Exam::factory()->ready()->create(['duration_minutes' => 45]);
    [$session] = startedSession($exam);

    app(ExamLifecycle::class)->addExtraMinutes($session, 5);

    expect($session->fresh()->deadline_at->toDateTimeString())->toBe('2026-11-21 00:50:00');
});

it('mengumpulkan otomatis sesi yang lewat deadline lewat scheduler', function () {
    $exam = Exam::factory()->ready()->create(['duration_minutes' => 30]);
    $q = Question::factory()->mcq()->create(['exam_id' => $exam->id])->load('options');
    [$session] = startedSession($exam);
    answer($session, $q, 0);

    CarbonImmutable::setTestNow('2026-11-21 00:29:59');
    expect(app(ExamLifecycle::class)->expireOverdueSessions())->toBe(0);

    CarbonImmutable::setTestNow('2026-11-21 00:30:00');
    $this->artisan('exams:expire-overdue')->assertSuccessful();

    $session->refresh();
    expect($session->status)->toBe(SessionStatus::Expired)
        ->and($session->submit_type)->toBe(SubmitType::Auto)
        ->and($session->submitted_at->toDateTimeString())->toBe('2026-11-21 00:30:00')
        ->and((float) $session->score)->toBe(100.0);
});

it('mengumpulkan paksa semua sesi saat ujian diakhiri', function () {
    $exam = Exam::factory()->ready()->create();
    [$session] = startedSession($exam);

    app(ExamLifecycle::class)->close($exam->fresh());

    expect($session->fresh()->status)->toBe(SessionStatus::Submitted)
        ->and($session->fresh()->submit_type)->toBe(SubmitType::Forced)
        ->and($exam->fresh()->entry_open)->toBeFalse();
});
