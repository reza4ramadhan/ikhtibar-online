<?php

namespace App\Exports\Sheets;

use App\Exports\Support\SafeStringBinder;
use App\Models\Exam;
use App\Services\ExamResultsQuery;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Satu baris per siswa per soal (untuk analisis butir soal dan arsip). */
class ExamAnswersSheet extends SafeStringBinder implements FromArray, WithCustomValueBinder, WithHeadings, WithTitle
{
    public function __construct(private readonly Exam $exam) {}

    public function title(): string
    {
        return 'Jawaban';
    }

    public function headings(): array
    {
        return ['No', 'Nama', 'Soal', 'Jawaban', 'Kunci', 'Benar', 'Poin', 'Poin maks', 'Diperbaiki manual'];
    }

    public function array(): array
    {
        $query = app(ExamResultsQuery::class);
        $questions = $query->scoredQuestions($this->exam);
        $rows = [];

        foreach ($query->recap($this->exam)->where('present', true) as $r) {
            $answers = $query->answersFor($r['session']);
            foreach ($questions as $n => $q) {
                $a = $answers->get($q->id);
                $rows[] = [
                    $r['roll'],
                    $r['name'],
                    $n + 1,
                    (string) ($query->optionLabel($q, $a?->question_option_id) ?? ''),
                    (string) ($query->optionLabel($q, $q->correctOption()?->id) ?? ''),
                    $a?->is_correct ? 'Ya' : 'Tidak',
                    $a?->points_awarded !== null ? (float) $a->points_awarded : 0,
                    (float) $q->points,
                    $a?->graded_by ? 'Ya' : '',
                ];
            }
        }

        return $rows;
    }
}
