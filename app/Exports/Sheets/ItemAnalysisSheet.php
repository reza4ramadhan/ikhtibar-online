<?php

namespace App\Exports\Sheets;

use App\Exports\Support\SafeStringBinder;
use App\Models\Exam;
use App\Services\ItemAnalysis;
use App\Support\QuestionHtml;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Lembar "Analisis butir" (Fase 4, DECISIONS #20): sama dengan tab di G-10. */
class ItemAnalysisSheet extends SafeStringBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithTitle
{
    public function __construct(private readonly Exam $exam) {}

    public function title(): string
    {
        return 'Analisis butir';
    }

    public function headings(): array
    {
        return ['No', 'Soal', 'Benar (%)', 'Kesulitan', 'Daya beda', 'Kategori daya beda', 'Sebaran jawaban (* = kunci)', 'Saran'];
    }

    public function array(): array
    {
        $analysis = app(ItemAnalysis::class)->analyze($this->exam);

        $rows = array_map(fn (array $item) => [
            $item['number'],
            QuestionHtml::snippet($item['question']->body, 200),
            $item['p'] === null ? null : (int) round($item['p'] * 100),
            $item['difficulty'],
            $item['d'],
            $item['discrimination'],
            collect($item['options'])->map(fn ($o) => $o['label'].($o['is_key'] ? '*' : '').': '.$o['count'])
                ->push('Kosong: '.$item['blank'])->implode(' · '),
            $item['advice']['text'] ?? null,
        ], $analysis['items']);

        return [
            ...$rows,
            [],
            [null, 'Peserta yang mengumpulkan', $analysis['participants']],
            [null, 'Ukuran kelompok atas/bawah (27%)', $analysis['group_size']],
            [null, 'Reliabilitas (KR-20)', $analysis['reliability']],
        ];
    }
}
