<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\ExamStatus;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Exam;
use App\Services\ExamQuestionWriter;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** G-04–G-06. Tombol simpan bawaan = "Simpan draf". */
class EditExam extends EditRecord
{
    protected static string $resource = ExamResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        /** @var Exam $exam */
        $exam = $this->getRecord();

        return "Editor ujian · {$exam->status->label()} · kode {$exam->access_token}"
            .($exam->status->questionsEditable() ? '' : ' · soal terkunci karena ujian sudah dimulai');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['questions'] = app(ExamQuestionWriter::class)->toState($this->getRecord());

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Exam $record */
        return DB::transaction(function () use ($record, $data) {
            $record->fill(collect($data)->except(['questions', 'supervisors'])->all());
            $changed = $record->getDirty();
            $record->save();

            // Perubahan setelah lobi dibuka dicatat (SECURITY §7).
            if ($changed && $record->status !== ExamStatus::Draft) {
                Audit::log('exam.settings_changed', $record, ['changed' => array_keys($changed)]);
            }

            // Soal yang dinonaktifkan (ujian sudah dimulai) tidak ikut terkirim.
            if (array_key_exists('questions', $data) && $record->status->questionsEditable()) {
                app(ExamQuestionWriter::class)->sync($record, $data['questions'] ?? [], auth()->user());
            }

            return $record;
        });
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Simpan');
    }

    protected function getHeaderActions(): array
    {
        return [
            ExamActions::openLobby(),
            ExamActions::monitor(),
            ExamActions::backToDraft(),
            ExamActions::duplicate(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        // Muat ulang state soal (id baru) supaya simpan berikutnya tidak menggandakan soal.
        $this->fillForm();
    }
}
