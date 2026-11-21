<?php

namespace App\Services;

use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Models\Exam;
use App\Support\QuestionHtml;

/**
 * "Cek kelengkapan" (G-06). "Buka lobi" hanya boleh kalau tidak ada masalah:
 * semua soal punya teks, minimal 2 opsi, tepat 1 kunci, poin > 0, tidak ada draf AI.
 */
class ExamReadiness
{
    /** @return list<string> */
    public function problems(Exam $exam): array
    {
        $problems = [];

        if ($exam->cohort_id === null || ! $exam->cohort()->exists()) {
            $problems[] = 'Kelas peserta belum dipilih';
        } elseif (! $exam->cohort->students()->where('is_active', true)->exists()) {
            $problems[] = 'Kelas peserta belum punya siswa aktif';
        }

        $questions = $exam->questions()->with('options')->get();
        $scored = $questions->filter(fn ($q) => $q->type->isScored());
        if ($scored->isEmpty()) {
            $problems[] = 'Belum ada soal yang dinilai';
        }

        $n = 0;
        foreach ($questions as $q) {
            if ($q->type === QuestionType::Info) {
                if (! QuestionHtml::hasContent($q->body)) {
                    $problems[] = 'Blok info kosong';
                }

                continue;
            }
            $label = 'Soal '.(++$n);
            if (! QuestionHtml::hasContent($q->body)) {
                $problems[] = "{$label} — belum ada teks soal";
            }
            if ($q->options->count() < 2) {
                $problems[] = "{$label} — kurang dari 2 opsi";
            }
            if ($q->options->contains(fn ($o) => trim((string) $o->body) === '')) {
                $problems[] = "{$label} — ada opsi kosong";
            }
            $correct = $q->options->where('is_correct', true)->count();
            if ($correct === 0) {
                $problems[] = "{$label} — belum ada kunci jawaban";
            } elseif ($correct > 1) {
                $problems[] = "{$label} — kunci jawaban lebih dari satu";
            }
            if ((float) $q->points <= 0) {
                $problems[] = "{$label} — poin harus lebih dari 0";
            }
            if ($q->status === QuestionStatus::Draft) {
                $problems[] = "{$label} — draf impor AI belum disetujui";
            }
        }

        return $problems;
    }
}
