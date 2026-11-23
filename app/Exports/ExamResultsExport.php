<?php

namespace App\Exports;

use App\Models\Exam;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** "Unduh Excel (rekap, jawaban, analisis)" (G-10, GUIDE §9). Di-stream, tidak disimpan di server. */
class ExamResultsExport implements Export, WithMultipleSheets
{
    public function __construct(private readonly Exam $exam) {}

    public function sheets(): array
    {
        return [
            new Sheets\ExamRecapSheet($this->exam),
            new Sheets\ExamAnswersSheet($this->exam),
            new Sheets\ItemAnalysisSheet($this->exam),
        ];
    }
}
