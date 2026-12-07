<?php

namespace App\Exports;

use App\Enums\ExamStatus;
use App\Exports\Support\SafeStringBinder;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Period;
use App\Services\ScoringService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Rekap per kelas per periode (GUIDE §9): matriks siswa × ujian, plus Total dan Rata-rata.
 * Ujian yang tidak diikuti dikosongkan dan tidak dihitung dalam rata-rata.
 */
class CohortPeriodRecapExport extends SafeStringBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithTitle
{
    /** @var Collection<int, Exam> */
    private $exams;

    public function __construct(private readonly Cohort $cohort, private readonly Period $period)
    {
        $this->exams = Exam::query()
            ->where('cohort_id', $cohort->id)->where('period_id', $period->id)
            ->whereIn('status', [ExamStatus::Closed, ExamStatus::Archived])
            ->with('subject:id,name')->orderBy('title')->get();
    }

    public function title(): string
    {
        return 'Rekap';
    }

    public function headings(): array
    {
        return ['No', 'Nomor Induk', 'Nama', ...$this->exams->map(fn (Exam $e) => $e->title)->all(), 'Total', 'Rata-rata'];
    }

    public function array(): array
    {
        // Nilai akhir per ujian, termasuk remedial (DECISIONS #41).
        $scores = [];
        $scoring = app(ScoringService::class);
        foreach ($this->exams as $exam) {
            $byStudent = $exam->sessions()->whereNotNull('score')->get(['student_id', 'attempt', 'score'])->groupBy('student_id');
            foreach ($byStudent as $studentId => $own) {
                $main = $own->firstWhere('attempt', ExamSession::ATTEMPT_MAIN)?->score;
                $remedial = $own->firstWhere('attempt', ExamSession::ATTEMPT_REMEDIAL)?->score;
                $scores[$studentId][$exam->id] = $scoring->finalScore(
                    $main !== null ? (float) $main : null,
                    $remedial !== null ? (float) $remedial : null,
                );
            }
        }

        return $this->cohort->students()->get()
            ->filter(fn ($st) => $st->is_active || isset($scores[$st->id]))
            ->map(function ($st) use ($scores) {
                $row = [$st->roll_number, (string) ($st->student_number ?? ''), $st->name];
                $taken = [];
                foreach ($this->exams as $exam) {
                    $value = $scores[$st->id][$exam->id] ?? null;
                    $row[] = $value;
                    if ($value !== null) {
                        $taken[] = $value;
                    }
                }
                $row[] = $taken ? round(array_sum($taken), 2) : null;
                $row[] = $taken ? round(array_sum($taken) / count($taken), 2) : null;

                return $row;
            })->values()->all();
    }
}
