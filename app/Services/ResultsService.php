<?php

namespace App\Services;

use App\Enums\ExamStatus;
use App\Enums\GradingStatus;
use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Models\Answer;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Aksi halaman Hasil (G-10). Setiap perubahan nilai wajib beralasan dan tercatat
 * di audit log dengan nilai lama → baru (SECURITY §7). "Perbaiki nilai" adalah aksi
 * "Koreksi Nilai" yang diwajibkan setelah grading_status = final.
 */
class ResultsService
{
    public function __construct(private readonly ScoringService $scoring) {}

    /** "Perbaiki nilai": poin baru untuk satu soal milik satu siswa. */
    public function correctPoints(ExamSession $session, Question $question, float $points, string $reason, User $by): void
    {
        $this->assertResultsOpen(Exam::findOrFail($session->exam_id));
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('Catatan wajib diisi (minimal 5 karakter).');
        }
        if ($question->exam_id !== $session->exam_id || ! in_array($question->id, $session->layoutQuestionIds(), true)
            || ! $question->type->isScored()) {
            throw new InvalidArgumentException('Soal ini bukan bagian dari sesi siswa tersebut.');
        }
        if ($points < 0 || $points > (float) $question->points) {
            throw new InvalidArgumentException('Poin baru harus antara 0 dan '.$this->fmt((float) $question->points).'.');
        }

        DB::transaction(function () use ($session, $question, $points, $reason, $by) {
            $answer = $session->answers()->where('question_id', $question->id)->first();
            if ($answer === null) {
                $answer = new Answer;
                $answer->exam_session_id = $session->id;
                $answer->question_id = $question->id;
            }
            $oldPoints = $answer->points_awarded !== null ? (float) $answer->points_awarded : null;
            $oldScore = $session->score !== null ? (float) $session->score : null;

            $answer->points_awarded = $points;
            $answer->is_correct = $points >= (float) $question->points;
            $answer->graded_by = $by->id;
            $answer->save();

            $newScore = $this->scoring->score($session->fresh());

            Audit::log('result.points_corrected', $session, [
                'question_id' => $question->id,
                'points' => ['old' => $oldPoints, 'new' => $points],
                'score' => ['old' => $oldScore, 'new' => $newScore],
            ], $reason);
        });
    }

    /** "Perbaiki kunci": ganti opsi benar satu soal, lalu hitung ulang semua siswa. */
    public function correctKey(Question $question, int $optionId, string $reason): int
    {
        $exam = Exam::findOrFail($question->exam_id);
        $this->assertResultsOpen($exam);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('Catatan wajib diisi (minimal 5 karakter).');
        }
        if ($question->type === QuestionType::Info) {
            throw new InvalidArgumentException('Blok info tidak punya kunci.');
        }
        $question->load('options');
        $newOption = $question->options->firstWhere('id', $optionId)
            ?? throw new InvalidArgumentException('Opsi bukan milik soal ini.');
        $oldOption = $question->correctOption();

        return DB::transaction(function () use ($question, $exam, $newOption, $oldOption, $reason) {
            Question::withoutEditGuard(function () use ($question, $newOption) {
                foreach ($question->options as $option) {
                    $option->is_correct = $option->id === $newOption->id;
                    $option->setRelation('question', $question);
                    $option->save();
                }
            });

            $sessions = $exam->sessions()->whereIn('status', [SessionStatus::Submitted, SessionStatus::Expired])->get();
            $sessions->each(fn (ExamSession $s) => $this->scoring->score($s));

            Audit::log('result.key_corrected', $question, [
                'exam_id' => $exam->id,
                'key' => ['old' => $oldOption?->body, 'new' => $newOption->body],
                'rescored_sessions' => $sessions->count(),
            ], $reason);

            return $sessions->count();
        });
    }

    /** "Rilis hasil ke siswa": nilai menjadi final; siswa melihat sesuai setelan. */
    public function release(Exam $exam): void
    {
        if (! in_array($exam->status, [ExamStatus::Closed, ExamStatus::Archived], true)) {
            throw new InvalidArgumentException('Hasil hanya bisa dirilis setelah ujian ditutup.');
        }

        DB::transaction(function () use ($exam) {
            $exam->sessions()->whereIn('status', [SessionStatus::Submitted, SessionStatus::Expired])
                ->update(['grading_status' => GradingStatus::Final]);
            $exam->results_released_at = CarbonImmutable::now();
            $exam->save();
            Audit::log('exam.results_released', $exam, ['visibility' => $exam->result_visibility->value]);
        });
    }

    /**
     * "Buka ulang ujian": ujian kembali Dibuka untuk siswa yang belum masuk (sisa waktu dihitung
     * dari waktu mulai semula). Sesi yang sudah dikumpulkan tetap; rilis hasil dibatalkan.
     */
    public function reopen(Exam $exam, string $reason): void
    {
        if ($exam->status !== ExamStatus::Closed) {
            throw new InvalidArgumentException('Hanya ujian berstatus Ditutup yang bisa dibuka ulang.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('Alasan wajib diisi (minimal 5 karakter).');
        }

        $exam->status = ExamStatus::Open;
        $exam->entry_open = true;
        $exam->closed_at = null;
        $exam->results_released_at = null;
        $exam->save();
        Audit::log('exam.reopened', $exam, [], trim($reason));
    }

    private function assertResultsOpen(Exam $exam): void
    {
        if (! in_array($exam->status, [ExamStatus::Closed, ExamStatus::Archived], true)) {
            throw new InvalidArgumentException('Perbaikan nilai dan kunci hanya setelah ujian ditutup.');
        }
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
