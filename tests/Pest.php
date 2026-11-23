<?php

use App\Enums\ExamStatus;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** Ujian di lobi (ready) dengan satu siswa aktif di kelasnya. */
function readyExamWithStudent(array $examAttrs = []): array
{
    $exam = Exam::factory()->ready()->create($examAttrs);
    $student = Student::factory()->create(['cohort_id' => $exam->cohort_id]);

    return [$exam, $student];
}

/**
 * Sesi aktif untuk ujian $exam. Soal harus sudah dibuat sebelum dipanggil,
 * karena layout dibuat saat sesi menjadi aktif.
 *
 * @return array{0: ExamSession, 1: string}
 */
function startedSession(Exam $exam): array
{
    $student = Student::factory()->create(['cohort_id' => $exam->cohort_id]);
    $lifecycle = app(ExamLifecycle::class);
    [$session, $token] = $lifecycle->join($exam, $student);
    if ($exam->fresh()->status === ExamStatus::Ready) {
        $lifecycle->start($exam);
    }

    return [$session->fresh(), $token];
}

function answer(ExamSession $session, Question $q, ?int $optionIndex): void
{
    $a = $session->answers()->make([
        'question_option_id' => $optionIndex === null ? null : $q->options[$optionIndex]->id,
    ]);
    $a->question()->associate($q);
    $a->save();
}

/** Request sebagai perangkat pemilik sesi (cookie token perangkat). */
function asDevice(ExamSession $session, string $rawToken): TestCase
{
    return test()->withCredentials()->withCookie(ExamDeviceCookie::name($session->exam_id), $session->id.'|'.$rawToken);
}
