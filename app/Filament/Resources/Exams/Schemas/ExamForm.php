<?php

namespace App\Filament\Resources\Exams\Schemas;

use App\Models\Cohort;
use App\Models\Exam;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Langkah "1. Info" (G-04). Langkah "2. Soal" dan "3. Setelan & cek" adalah halaman
 * kustom (EditExamQuestions, EditExamSettings) supaya tata letaknya sama dengan prototype.
 */
class ExamForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('title')->label('Judul ujian')->placeholder('Aqidah I — UTS')
                        ->required()->maxLength(255)->columnSpanFull(),
                    Select::make('subject_id')->label('Mata pelajaran')->relationship('subject', 'name')
                        ->searchable()->preload()->required(),
                    Select::make('period_id')->label('Periode ujian')->relationship('period', 'name')
                        ->getOptionLabelFromRecordUsing(fn ($record) => "{$record->name} ({$record->academic_year})")
                        ->preload(),
                    Select::make('cohort_id')->label('Kelas peserta')->relationship('cohort', 'name')
                        ->getOptionLabelFromRecordUsing(fn (Cohort $record) => $record->name.' · '
                            .$record->students()->where('is_active', true)->count().' siswa')
                        ->searchable()->preload()->required(),
                    TextInput::make('duration_minutes')->label('Durasi (menit)')->integer()->minValue(5)->maxValue(600)
                        ->default(90)->required(),
                    Select::make('supervisors')->label('Pengawas lain')->multiple()
                        ->relationship('supervisors', 'name', fn ($query) => $query->where('is_active', true))
                        ->preload()
                        ->helperText('Pengampu (pembuat ujian) selalu bisa mengawasi.'),
                    DateTimePicker::make('ends_at')->label('Batas akhir mutlak (opsional)')
                        ->timezone(config('app.display_timezone'))->seconds(false)
                        ->helperText('Waktu siswa tidak akan melewati jam ini, walau ada tambahan waktu.'),
                ]),
            ])->maxWidth('4xl')->disabled(fn (?Exam $record) => static::locked($record)),
        ]);
    }

    /** Info & soal tidak bisa diubah setelah ujian dimulai (GUIDE §5 aturan 9). */
    public static function locked(?Exam $record): bool
    {
        return $record !== null && ! $record->status->questionsEditable();
    }
}
