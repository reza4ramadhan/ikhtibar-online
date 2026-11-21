<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\ResultVisibility;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\Concerns\InteractsWithExamEditor;
use App\Models\User;
use App\Services\ExamReadiness;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Langkah "3. Setelan & cek" (G-06). */
class EditExamSettings extends Page
{
    use InteractsWithExamEditor;
    use InteractsWithRecord;

    protected static string $resource = ExamResource::class;

    protected static ?string $navigationLabel = '3. Setelan & cek';

    protected string $view = 'filament.exams.settings';

    public bool $shuffle_questions = true;

    public bool $shuffle_options = true;

    public bool $lock_answered_questions = false;

    public string $result_visibility = 'none';

    /** @var list<int> Pengawas lain (dipindah dari langkah Info agar Info sama dengan prototype). */
    public array $supervisorIds = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $exam = $this->exam();
        $this->shuffle_questions = $exam->shuffle_questions;
        $this->shuffle_options = $exam->shuffle_options;
        $this->lock_answered_questions = $exam->lock_answered_questions;
        $this->result_visibility = $exam->result_visibility->value;
        $this->supervisorIds = $exam->supervisors()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record !== null && Gate::allows('update', $record);
    }

    public function saveDraft(): void
    {
        abort_if(Gate::denies('update', $this->exam()), 403);
        $this->validate([
            'result_visibility' => ['required', Rule::enum(ResultVisibility::class)],
            'supervisorIds' => ['array'],
            'supervisorIds.*' => ['integer'],
        ]);

        $exam = $this->exam();
        // Pengacakan & penutupan soal hanya bisa diubah sebelum ujian dimulai.
        if ($exam->status->questionsEditable()) {
            $exam->fill([
                'shuffle_questions' => $this->shuffle_questions,
                'shuffle_options' => $this->shuffle_options,
                'lock_answered_questions' => $this->lock_answered_questions,
            ]);
        }
        $exam->result_visibility = ResultVisibility::from($this->result_visibility);

        $changed = array_keys($exam->getDirty());
        $exam->save();

        $allowed = User::query()->where('is_active', true)->whereKey($this->supervisorIds)
            ->where('id', '!=', $exam->created_by)->pluck('id')->all();
        $sync = $exam->supervisors()->sync($allowed);
        if (array_filter($sync)) {
            $changed[] = 'supervisors';
        }
        if ($changed && $exam->status !== ExamStatus::Draft) {
            Audit::log('exam.settings_changed', $exam, ['changed' => $changed]);
        }

        Notification::make()->success()->title('Setelan disimpan')->send();
    }

    public function openLobbyAction(): Action
    {
        return ExamActions::openLobby()->record(fn () => $this->exam())
            ->color('warning')->icon(null)
            ->visible(fn () => $this->exam()->status === ExamStatus::Draft && Gate::allows('update', $this->exam()));
    }

    protected function getViewData(): array
    {
        $exam = $this->exam()->refresh();
        $problems = app(ExamReadiness::class)->problems($exam);
        $scored = $exam->questions()->where('type', '!=', QuestionType::Info)->count();
        $brokenQuestions = collect($problems)
            ->map(fn ($p) => preg_match('/^Soal (\d+) —/', $p, $m) ? (int) $m[1] : null)
            ->filter()->unique()->count();

        return [
            'exam' => $exam,
            'problems' => collect($problems)->map(fn ($p) => [
                'text' => $p,
                'number' => preg_match('/^Soal (\d+) —/', $p, $m) ? (int) $m[1] : null,
            ]),
            'cohortChosen' => $exam->cohort_id !== null,
            'scored' => $scored,
            'complete' => max(0, $scored - $brokenQuestions),
            'editable' => $exam->status->questionsEditable(),
            'teachers' => User::query()->where('is_active', true)->where('id', '!=', $exam->created_by)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    /** URL ke soal ke-N (nomor tampilan, info tidak dihitung) di langkah Soal. */
    public function questionUrl(int $number): string
    {
        $index = 0;
        $n = 0;
        foreach ($this->exam()->questions()->get(['id', 'type']) as $i => $q) {
            if ($q->type !== QuestionType::Info && ++$n === $number) {
                $index = $i + 1;
                break;
            }
        }

        return ExamResource::getUrl('questions', ['record' => $this->exam(), 'soal' => $index]);
    }
}
