<?php

namespace App\Filament\Resources\Exams\Schemas;

use App\Enums\UserRole;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Langkah "1. Info" (G-04), persis prototype: Mata pelajaran, Periode ujian, Pengampu,
 * Kelas peserta, Durasi. Judul dibentuk otomatis "Mapel — Periode ujian" (DECISIONS #14).
 * Pengawas lain ada di langkah 3; periode akademik diisi otomatis (periode aktif).
 */
class ExamForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    Select::make('subject_id')->label('Mata pelajaran')->relationship('subject', 'name')
                        ->searchable()->preload()->required(),
                    TextInput::make('exam_label')->label('Periode ujian')->placeholder('Ex: Ujian Level 1')
                        ->required()->maxLength(100),
                    Select::make('created_by')->label('Pengampu')
                        ->options(fn () => User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => auth()->id())
                        ->required()
                        // Hanya admin yang menetapkan pengampu lain; pengajar/pengawas selalu dirinya sendiri.
                        ->disabled(fn () => ! auth()->user()?->isAdmin())
                        ->dehydrated(fn () => (bool) auth()->user()?->isAdmin()),
                    Select::make('cohort_id')->label('Kelas peserta')->relationship('cohort', 'name')
                        ->getOptionLabelFromRecordUsing(fn (Cohort $record) => $record->name.' · '
                            .$record->students()->where('is_active', true)->count().' siswa')
                        ->searchable()->preload()->required(),
                    TextInput::make('duration_minutes')->label('Durasi (menit)')->integer()->minValue(5)->maxValue(600)
                        ->default(90)->required()->extraFieldWrapperAttributes(['style' => 'max-width: 160px']),
                ]),
            ])->disabled(fn (?Exam $record) => static::locked($record)),
        ]);
    }

    /** Info & soal tidak bisa diubah setelah ujian dimulai (GUIDE §5 aturan 9). */
    public static function locked(?Exam $record): bool
    {
        return $record !== null && ! $record->questionsEditable();
    }

    /**
     * Pengampu hanya boleh diganti admin, dan hanya ke akun guru aktif (termasuk Pengawas Umum).
     *
     * @param  array<string, mixed>  $data
     */
    public static function applyOwner(Exam $exam, array $data): void
    {
        $id = $data['created_by'] ?? null;
        if ($id && auth()->user()?->isAdmin()
            && User::query()->whereKey($id)->where('is_active', true)
                ->whereIn('role', [UserRole::Admin, UserRole::Pengajar, UserRole::Pengawas])->exists()) {
            $exam->created_by = (int) $id;
        }
    }
}
