<?php

namespace App\Services;

use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use App\Models\Answer;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Data hasil satu ujian untuk halaman G-10 dan ekspor Excel (sumber yang sama).
 *
 * @phpstan-type RecapRow array{
 *     student: Student,
 *     session: ExamSession|null,
 *     remedial: ExamSession|null,
 *     roll: int,
 *     name: string,
 *     student_number: string|null,
 *     present: bool,
 *     main_score: float|null,
 *     remedial_score: float|null,
 *     score: float|null,
 *     remedial_allowed: bool,
 *     corrected: bool,
 *     started_at: CarbonImmutable|null,
 *     submitted_at: CarbonImmutable|null,
 *     lock_count: int,
 *     status: string,
 * }
 * @phpstan-type AttemptRow array{row: RecapRow, session: ExamSession, remedial: bool, score: float|null}
 */
class ExamResultsQuery
{
    public function __construct(private readonly ScoringService $scoring) {}

    /**
     * Satu baris per siswa: peserta kelas yang aktif, plus siswa nonaktif yang ikut ujian.
     * `session` = ujian pertama (termasuk susulan), `remedial` = sesi remedial, `score` = nilai
     * akhir (DECISIONS #41); `main_score` dan `remedial_score` = nilai masing-masing sesi.
     *
     * @return Collection<int, RecapRow>
     */
    public function recap(Exam $exam): Collection
    {
        $byStudent = $exam->sessions()
            ->withCount(['answers as corrected_count' => fn ($q) => $q->whereNotNull('graded_by')])
            ->get()->groupBy('student_id');

        return Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $byStudent->keys()))
            ->orderBy('roll_number')
            ->get()
            ->map(function (Student $student) use ($byStudent) {
                $own = $byStudent->get($student->id, collect());
                /** @var ExamSession|null $s */
                $s = $own->firstWhere('attempt', ExamSession::ATTEMPT_MAIN);
                /** @var ExamSession|null $r */
                $r = $own->firstWhere('attempt', ExamSession::ATTEMPT_REMEDIAL);
                $main = $s?->score !== null ? (float) $s->score : null;
                $remedial = $r?->score !== null ? (float) $r->score : null;

                return [
                    'student' => $student,
                    'session' => $s,
                    'remedial' => $r,
                    'roll' => $student->roll_number,
                    'name' => $student->name,
                    'student_number' => $student->student_number,
                    'present' => $s !== null,
                    'main_score' => $main,
                    'remedial_score' => $remedial,
                    'score' => $this->scoring->finalScore($main, $remedial),
                    'remedial_allowed' => $s?->remedial_allowed_at !== null,
                    'corrected' => $own->sum('corrected_count') > 0,
                    'started_at' => $s?->started_at,
                    'submitted_at' => $s?->submitted_at,
                    'lock_count' => $own->sum(fn (ExamSession $x) => $x->lock_count),
                    'status' => $this->statusLabel($s),
                ];
            });
    }

    /**
     * Semua sesi yang hadir, satu entri per sesi (ujian pertama lalu remedial), untuk tab
     * "Jawaban per siswa", ekspor jawaban, dan lembar jawaban cetak.
     *
     * @return Collection<int, AttemptRow>
     */
    public function attempts(Exam $exam): Collection
    {
        /** @var list<AttemptRow> $attempts */
        $attempts = [];
        foreach ($this->recap($exam) as $r) {
            if ($r['session'] === null) {
                continue; // tidak hadir
            }
            $attempts[] = ['row' => $r, 'session' => $r['session'], 'remedial' => false, 'score' => $r['main_score']];
            if ($r['remedial'] !== null) {
                $attempts[] = ['row' => $r, 'session' => $r['remedial'], 'remedial' => true, 'score' => $r['remedial_score']];
            }
        }

        return collect($attempts);
    }

    public function statusLabel(?ExamSession $s): string
    {
        return match (true) {
            $s === null => 'Tidak hadir',
            $s->status === SessionStatus::Expired => 'Dikumpulkan otomatis',
            $s->submit_type === SubmitType::Forced => 'Dipaksa kumpul',
            $s->status === SessionStatus::Submitted => 'Selesai',
            default => $s->status->label(),
        };
    }

    /** @return Collection<int, Question> soal yang dinilai, urut editor, dengan opsi */
    public function scoredQuestions(Exam $exam): Collection
    {
        return $exam->questions()->with('options')->get()
            ->filter(fn (Question $q) => $q->type !== QuestionType::Info)->values();
    }

    /** Huruf opsi menurut urutan di editor (bukan urutan acak siswa). */
    public function optionLabel(Question $question, ?int $optionId): ?string
    {
        if ($optionId === null) {
            return null;
        }
        $index = $question->options->search(fn ($o) => $o->id === $optionId);
        if ($index === false) {
            return null;
        }
        $body = $question->options[$index]->body;

        return $question->type === QuestionType::TrueFalse ? $body : chr(65 + $index).'. '.$body;
    }

    /** @return Collection<int, Answer> jawaban sesi, kunci = question_id */
    public function answersFor(ExamSession $session): Collection
    {
        return $session->answers()->get()->keyBy('question_id');
    }
}
