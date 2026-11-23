<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\ExamStatus;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\Concerns\InteractsWithExamEditor;
use App\Filament\Resources\Exams\Schemas\ExamForm;
use App\Models\Exam;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** Langkah "1. Info" (G-04). */
class EditExam extends EditRecord
{
    use InteractsWithExamEditor;

    protected static string $resource = ExamResource::class;

    protected static ?string $navigationLabel = '1. Info';

    /** Pil langkah tanpa ikon, seperti prototype. */
    public static function getNavigationIcon(): ?string
    {
        return null;
    }

    public function saveDraft(): void
    {
        $this->save(shouldRedirect: false);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Exam $record */
        $record->fill(collect($data)->except(['supervisors', 'created_by'])->all());
        ExamForm::applyOwner($record, $data);
        $changed = array_keys($record->getDirty());
        $record->save();

        // Perubahan setelah lobi dibuka dicatat (SECURITY §7).
        if ($changed && $record->status !== ExamStatus::Draft) {
            Audit::log('exam.settings_changed', $record, ['changed' => $changed]);
        }

        return $record;
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Lanjut ke Soal →')
            ->visible(fn () => $this->exam()->status->questionsEditable());
    }

    /** Ujian sudah dimulai: tombol simpan disembunyikan, tetapi tetap bisa lanjut ke langkah Soal. */
    protected function getCancelFormAction(): Action
    {
        return Action::make('nextStep')->label('Lanjut ke Soal →')->color('primary')
            ->url(fn () => ExamResource::getUrl('questions', ['record' => $this->exam()]))
            ->visible(fn () => ! $this->exam()->status->questionsEditable());
    }

    protected function getRedirectUrl(): ?string
    {
        return ExamResource::getUrl('questions', ['record' => $this->getRecord()]);
    }
}
