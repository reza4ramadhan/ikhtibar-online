<?php

namespace App\Filament\Resources\Exams\Pages\Concerns;

use App\Enums\QuestionType;
use App\Filament\Resources\Exams\ExamActions;
use App\Models\Exam;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Kepala halaman editor ujian (G-04–G-06), sama di ketiga langkah:
 * eyebrow "Editor ujian · Draf · 4 soal", judul ujian, tombol Pratinjau dan Simpan draf.
 */
trait InteractsWithExamEditor
{
    abstract public function saveDraft(): void;

    public function exam(): Exam
    {
        /** @var Exam */
        return $this->getRecord();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->exam()->title;
    }

    public function getSubheading(): string|Htmlable|null
    {
        $exam = $this->exam();
        $count = $exam->questions()->where('type', '!=', QuestionType::Info)->count();

        return implode(' · ', array_filter([
            'Editor ujian',
            $exam->status->label(),
            $count.' soal',
            $exam->status->questionsEditable() ? null : 'terkunci karena ujian sudah dimulai',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label('Pratinjau')->color('gray')
                ->url(fn () => route('filament.guru.exams.preview', $this->exam()), shouldOpenInNewTab: true),
            Action::make('saveDraft')->label('Simpan draf')->color('gray')
                ->visible(fn () => $this->exam()->status->questionsEditable())
                ->action(fn () => $this->saveDraft()),
            ActionGroup::make([
                ExamActions::monitor()->record(fn () => $this->exam()),
                ExamActions::backToDraft()->record(fn () => $this->exam()),
                ExamActions::duplicate()->record(fn () => $this->exam()),
                DeleteAction::make()->record(fn () => $this->exam()),
            ])->color('gray')->tooltip('Menu lain'),
        ];
    }
}
