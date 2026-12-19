<?php

namespace App\Services;

use App\Enums\QuestionType;
use App\Models\Answer;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Analisis butir soal (Fase 4, DECISIONS #20) dari jawaban siswa yang sudah mengumpulkan.
 *
 * - Tingkat kesulitan p = proporsi siswa yang menjawab benar (tidak dijawab = salah).
 *   p < 0,30 sukar · 0,30–0,70 sedang · > 0,70 mudah.
 * - Daya beda D = p kelompok atas − p kelompok bawah (27% skor tertinggi vs terendah).
 *   ≥ 0,40 sangat baik · 0,30–0,39 baik · 0,20–0,29 cukup · < 0,20 jelek · negatif = periksa kunci.
 * - Sebaran jawaban per opsi; pengecoh (opsi salah) berfungsi kalau dipilih ≥ 5% peserta.
 * - Reliabilitas KR-20 dari skor benar/salah per soal (tanpa bobot).
 *
 * @phpstan-type ItemOption array{label: string, body: string, is_key: bool, count: int, share: float|null, functioning: bool|null}
 * @phpstan-type Advice array{level: 'bad'|'warn'|'ok', text: string, check_key: bool}
 * @phpstan-type ItemRow array{number: int, question: Question, p: float|null, difficulty: string|null, d: float|null, discrimination: string|null, options: array<int, ItemOption>, blank: int, weak_distractors: array<int, string>, advice: Advice|null}
 */
class ItemAnalysis
{
    public const GROUP_SHARE = 0.27;

    public const DISTRACTOR_MIN = 0.05;

    /** Di bawah jumlah ini hasil ditandai kurang stabil. */
    public const MIN_RELIABLE_PARTICIPANTS = 20;

    /**
     * @return array{participants: int, reliability: ?float, group_size: int, items: array<int, ItemRow>}
     */
    public function analyze(Exam $exam): array
    {
        $questions = $exam->questions()->with('options')->get()
            ->filter(fn (Question $q) => $q->type->isScored())->values();

        /** @var Collection<int, ExamSession> $sessions */
        // Hanya ujian pertama: peserta remedial sudah pernah melihat soalnya (DECISIONS #41).
        $sessions = $exam->sessions()->where('attempt', ExamSession::ATTEMPT_MAIN)->get()
            ->filter(fn (ExamSession $s) => $s->status->isFinished())
            // Skor tertinggi dulu; seri diurutkan id supaya hasilnya selalu sama.
            ->sort(fn (ExamSession $a, ExamSession $b) => [(float) $b->score, $a->id] <=> [(float) $a->score, $b->id])
            ->values();

        $n = $sessions->count();
        $answers = Answer::query()
            ->whereIn('exam_session_id', $sessions->pluck('id'))
            ->whereIn('question_id', $questions->pluck('id'))
            ->get(['exam_session_id', 'question_id', 'question_option_id', 'is_correct'])
            ->groupBy('question_id')
            ->map(fn (Collection $rows) => $rows->keyBy('exam_session_id'));

        $groupSize = $n >= 2 ? max(1, (int) round($n * self::GROUP_SHARE)) : 0;
        $upper = $sessions->take($groupSize)->pluck('id');
        $lower = $sessions->reverse()->take($groupSize)->pluck('id');

        $items = $questions->map(function (Question $q, int $index) use ($answers, $n, $groupSize, $upper, $lower) {
            $rows = $answers->get($q->id, collect());
            $correctIds = $rows->filter(fn (Answer $a) => $a->is_correct)->keys();

            $p = $n > 0 ? $correctIds->count() / $n : null;
            $d = $groupSize > 0
                ? ($upper->intersect($correctIds)->count() - $lower->intersect($correctIds)->count()) / $groupSize
                : null;

            $options = $q->options->values()->map(function ($option, int $i) use ($q, $rows, $n) {
                $count = $rows->where('question_option_id', $option->id)->count();

                return [
                    'label' => $q->type === QuestionType::TrueFalse ? $option->body : chr(65 + $i),
                    'body' => $option->body,
                    'is_key' => (bool) $option->is_correct,
                    'count' => $count,
                    'share' => $n > 0 ? $count / $n : null,
                    'functioning' => $option->is_correct || $n === 0 ? null : $count / $n >= self::DISTRACTOR_MIN,
                ];
            })->all();

            $blank = $n - $rows->whereNotNull('question_option_id')->count();

            return [
                'number' => $index + 1,
                'question' => $q,
                'p' => $p === null ? null : round($p, 2),
                'difficulty' => self::difficultyLabel($p),
                'd' => $d === null ? null : round($d, 2),
                'discrimination' => self::discriminationLabel($d),
                'options' => $options,
                'blank' => $blank,
                'weak_distractors' => collect($options)->filter(fn ($o) => $o['functioning'] === false)->pluck('label')->values()->all(),
                'advice' => self::advice($p, $d, $q->type === QuestionType::Mcq ? collect($options)->filter(fn ($o) => $o['functioning'] === false)->count() : 0),
            ];
        })->all();

        return [
            'participants' => $n,
            'reliability' => $this->kr20($questions, $answers, $sessions),
            'group_size' => $groupSize,
            'items' => $items,
        ];
    }

    public static function difficultyLabel(?float $p): ?string
    {
        return match (true) {
            $p === null => null,
            $p < 0.30 => 'Sukar',
            $p <= 0.70 => 'Sedang',
            default => 'Mudah',
        };
    }

    public static function discriminationLabel(?float $d): ?string
    {
        return match (true) {
            $d === null => null,
            $d < 0 => 'Negatif',
            $d < 0.20 => 'Jelek',
            $d < 0.30 => 'Cukup',
            $d < 0.40 => 'Baik',
            default => 'Sangat baik',
        };
    }

    /**
     * Saran singkat untuk pengajar, urut dari yang paling mendesak.
     *
     * `check_key` = penyebab yang paling mungkin adalah kunci jawaban (tombol "Ubah kunci").
     *
     * @return array{level: 'bad'|'warn'|'ok', text: string, check_key: bool}|null
     */
    public static function advice(?float $p, ?float $d, int $weakDistractors): ?array
    {
        if ($p === null) {
            return null;
        }

        return match (true) {
            $d !== null && $d < 0 => ['level' => 'bad', 'text' => 'Periksa kunci: siswa berskor rendah lebih banyak yang benar', 'check_key' => true],
            // Soal yang hampir semua benar/salah pasti daya bedanya kecil; sebutkan penyebabnya.
            $p > 0.90 => ['level' => 'warn', 'text' => 'Hampir semua benar: terlalu mudah', 'check_key' => false],
            $p < 0.10 => ['level' => 'bad', 'text' => 'Hampir semua salah: periksa kunci atau materi', 'check_key' => true],
            $d !== null && $d < 0.20 => ['level' => 'bad', 'text' => 'Revisi soal: tidak membedakan siswa yang paham dan yang belum', 'check_key' => false],
            $weakDistractors > 0 => ['level' => 'warn', 'text' => 'Ada pengecoh yang hampir tidak dipilih', 'check_key' => false],
            default => ['level' => 'ok', 'text' => 'Baik', 'check_key' => false],
        };
    }

    /**
     * KR-20; null kalau peserta < 2, soal < 2, atau skor total tidak bervariasi.
     *
     * @param  Collection<int, Question>  $questions
     * @param  Collection<int|string, EloquentCollection<int|string, Answer>>  $answers  per soal, lalu per sesi
     * @param  Collection<int, ExamSession>  $sessions
     */
    private function kr20(Collection $questions, Collection $answers, Collection $sessions): ?float
    {
        $k = $questions->count();
        $n = $sessions->count();
        if ($k < 2 || $n < 2) {
            return null;
        }

        $totals = $sessions->map(fn (ExamSession $s) => $questions->sum(
            fn (Question $q) => $answers->get($q->id)?->get($s->id)?->is_correct ? 1 : 0,
        ));
        $mean = $totals->avg();
        $variance = $totals->sum(fn ($t) => ($t - $mean) ** 2) / $n;
        if ($variance <= 0) {
            return null;
        }

        $sumPq = $questions->sum(function (Question $q) use ($answers, $n) {
            $p = ($answers->get($q->id)?->filter(fn (Answer $a) => $a->is_correct)->count() ?? 0) / $n;

            return $p * (1 - $p);
        });

        return round(($k / ($k - 1)) * (1 - $sumPq / $variance), 2);
    }
}
