<?php

namespace App\Services;

use App\Enums\GradingStatus;
use App\Models\Answer;
use App\Models\ExamSession;
use App\Models\Question;
use Illuminate\Support\Facades\DB;

/**
 * Penilaian otomatis (GUIDE §8): skor = (poin diperoleh / total poin) × 100, dua desimal.
 * Total poin = semua soal yang dinilai di layout sesi, termasuk yang tidak dijawab.
 * Jawaban yang dinilai manual (`graded_by` terisi, "Perbaiki nilai" G-10) dipertahankan
 * poinnya saat skor dihitung ulang, misalnya setelah "Perbaiki kunci".
 */
class ScoringService
{
    /** Nilai remedial paling tinggi yang dipakai di nilai akhir (DECISIONS #41). */
    public const REMEDIAL_MAX_SCORE = 60.0;

    /**
     * Nilai akhir siswa (DECISIONS #41): nilai ujian pertama, kecuali nilai remedial (dibatasi
     * {@see self::REMEDIAL_MAX_SCORE}) lebih tinggi. Remedial tidak pernah menurunkan nilai.
     */
    public function finalScore(?float $main, ?float $remedial): ?float
    {
        if ($remedial === null) {
            return $main;
        }
        $capped = min($remedial, self::REMEDIAL_MAX_SCORE);

        return $main === null ? $capped : max($main, $capped);
    }

    public function score(ExamSession $session): float
    {
        return DB::transaction(function () use ($session) {
            $questionIds = $session->layoutQuestionIds();

            $questions = Question::query()
                ->whereIn('id', $questionIds)
                ->where('exam_id', $session->exam_id)
                ->with('options')
                ->get()
                ->filter(fn (Question $q) => $q->type->isScored());

            $answers = $session->answers()->get()->keyBy('question_id');

            $total = 0.0;
            $earned = 0.0;

            foreach ($questions as $question) {
                $points = (float) $question->points;
                $total += $points;

                /** @var Answer|null $answer */
                $answer = $answers->get($question->id);
                if ($answer === null) {
                    continue;
                }

                if ($answer->graded_by !== null) {
                    $earned += min(max((float) $answer->points_awarded, 0), $points);

                    continue;
                }

                $correct = $answer->question_option_id !== null
                    && $question->correctOption()?->id === $answer->question_option_id;

                $answer->is_correct = $correct;
                $answer->points_awarded = $correct ? $points : 0;
                $answer->save();

                if ($correct) {
                    $earned += $points;
                }
            }

            $score = $total > 0 ? round($earned / $total * 100, 2) : 0.0;

            $session->score = $score;
            if ($session->grading_status !== GradingStatus::Final) {
                $session->grading_status = GradingStatus::AutoGraded;
            }
            $session->save();

            return $score;
        });
    }
}
