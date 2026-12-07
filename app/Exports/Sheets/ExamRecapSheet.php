<?php

namespace App\Exports\Sheets;

use App\Exports\Support\SafeStringBinder;
use App\Models\Exam;
use App\Services\ExamResultsQuery;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Kolom sesuai GUIDE §9: No, Nomor Induk, Nama, Nilai, Status, jumlah kunci. */
class ExamRecapSheet extends SafeStringBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithTitle
{
    public function __construct(private readonly Exam $exam) {}

    public function title(): string
    {
        return 'Rekap';
    }

    public function headings(): array
    {
        return ['No', 'Nomor Induk', 'Nama', 'Nilai', 'Status', 'Jumlah kunci', 'Nilai diperbaiki manual', 'Nilai ujian pertama', 'Nilai remedial'];
    }

    public function array(): array
    {
        return app(ExamResultsQuery::class)->recap($this->exam)->map(fn ($r) => [
            $r['roll'],
            (string) ($r['student_number'] ?? ''),
            $r['name'],
            $r['score'],
            $r['present'] ? 'Hadir' : 'Tidak hadir',
            $r['present'] ? $r['lock_count'] : null,
            $r['corrected'] ? 'Ya' : '',
            // Nilai = nilai akhir; dua kolom ini hanya terisi kalau siswa ikut remedial (DECISIONS #41).
            $r['remedial'] ? $r['main_score'] : null,
            $r['remedial'] ? $r['remedial_score'] : null,
        ])->all();
    }
}
