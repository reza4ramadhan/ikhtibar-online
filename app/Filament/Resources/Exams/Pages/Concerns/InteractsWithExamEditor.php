<?php

namespace App\Filament\Resources\Exams\Pages\Concerns;

use App\Enums\ExamStatus;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Exam;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Kepala halaman editor ujian (G-04–G-06), sama di ketiga langkah:
 * eyebrow "Editor ujian · [Draf]", judul ujian, tombol Pratinjau, Simpan draf, dan Tutup.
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
        $status = $this->exam()->status;
        $pill = $status === ExamStatus::Draft ? 'ik-pill-bad' : 'ik-pill-ok';

        return new HtmlString('Editor ujian · <span class="ik-pill '.$pill.'">'.e($status->label()).'</span>'
            .($status->questionsEditable() ? '' : ' · terkunci karena ujian sudah dimulai'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label('Pratinjau')->color('gray')
                ->url(fn () => route('filament.guru.exams.preview', $this->exam()), shouldOpenInNewTab: true),
            Action::make('saveDraft')->label('Simpan draf')->color('gray')
                ->visible(fn () => $this->exam()->status->questionsEditable())
                ->action(fn () => $this->saveDraft()),
            Action::make('close')->label('Tutup')->color('gray')
                ->url(fn () => ExamResource::getUrl('index')),
            ActionGroup::make([
                ExamActions::monitor()->record(fn () => $this->exam()),
                ExamActions::backToDraft()->record(fn () => $this->exam()),
                ExamActions::duplicate()->record(fn () => $this->exam()),
                DeleteAction::make()->record(fn () => $this->exam()),
            ])->color('gray')->tooltip('Menu lain'),
        ];
    }
}
