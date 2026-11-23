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
use Illuminate\Support\Collection;

/** Data hasil satu ujian untuk halaman G-10 dan ekspor Excel (sumber yang sama). */
class ExamResultsQuery
{
    /**
     * Satu baris per siswa: peserta kelas yang aktif, plus siswa nonaktif yang ikut ujian.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recap(Exam $exam): Collection
    {
        $sessions = $exam->sessions()
            ->withCount(['answers as corrected_count' => fn ($q) => $q->whereNotNull('graded_by')])
            ->get()->keyBy('student_id');

        return Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $sessions->keys()))
            ->orderBy('roll_number')
            ->get()
            ->map(function (Student $student) use ($sessions) {
                /** @var ExamSession|null $s */
                $s = $sessions->get($student->id);

                return [
                    'student' => $student,
                    'session' => $s,
                    'roll' => $student->roll_number,
                    'name' => $student->name,
                    'student_number' => $student->student_number,
                    'present' => $s !== null,
                    'score' => $s?->score !== null ? (float) $s->score : null,
                    'corrected' => ($s?->corrected_count ?? 0) > 0,
                    'started_at' => $s?->started_at,
                    'submitted_at' => $s?->submitted_at,
                    'lock_count' => $s?->lock_count ?? 0,
                    'status' => $this->statusLabel($s),
                ];
            });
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
