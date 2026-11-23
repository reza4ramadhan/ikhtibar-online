<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Schemas\ExamForm;
use App\Models\Exam;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** "+ Buat Ujian" → langkah 1. Info untuk ujian baru, lalu lanjut ke Soal. */
class CreateExam extends CreateRecord
{
    protected static string $resource = ExamResource::class;

    protected static bool $canCreateAnother = false;

    public function getSubheading(): ?string
    {
        return 'Editor ujian · Draf baru';
    }

    protected function handleRecordCreation(array $data): Model
    {
        $exam = new Exam(collect($data)->except(['supervisors', 'created_by'])->all());
        $exam->created_by = auth()->id();
        ExamForm::applyOwner($exam, $data);
        $exam->save();

        return $exam;
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Lanjut ke Soal →');
    }

    protected function getRedirectUrl(): string
    {
        return ExamResource::getUrl('questions', ['record' => $this->getRecord()]);
    }
}
