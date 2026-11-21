<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Services\ExamLifecycle;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * G-08 Lobi (status Siap) dan Monitoring (Dibuka). Polling 5 detik (GUIDE §4).
 * Membuka kunci dan izin pindah perangkat menyusul di Fase 2.
 */
class MonitorExam extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ExamResource::class;

    protected string $view = 'filament.exams.monitor';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Exam && Gate::allows('supervise', $record);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->exam()->title.' · '.($this->exam()->status === ExamStatus::Ready ? 'Lobi' : 'Monitoring');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $e = $this->exam();

        return implode(' · ', [
            $e->status->label(),
            $e->cohort->name,
            $e->duration_minutes.' menit',
            $e->status->acceptsEntry() ? ($e->entry_open ? 'pintu masuk terbuka' : 'pintu masuk ditutup') : null,
        ]);
    }

    /** G-08 tidak menampilkan langkah editor. */
    public function getSubNavigation(): array
    {
        return [];
    }

    public function exam(): Exam
    {
        /** @var Exam */
        return $this->getRecord();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('Edit soal')->color('gray')
                ->visible(fn () => $this->exam()->status === ExamStatus::Ready && Gate::allows('update', $this->exam()))
                ->url(fn () => ExamResource::getUrl('edit', ['record' => $this->exam()])),
            ExamActions::backToDraft()->record(fn () => $this->exam()),
            ExamActions::toggleEntry()->record(fn () => $this->exam()),
            ExamActions::regenerateToken()->record(fn () => $this->exam()),
            ExamActions::results()->record(fn () => $this->exam()),
            ExamActions::close()->record(fn () => $this->exam()),
            ExamActions::start()->record(fn () => $this->exam()),
        ];
    }

    /** Kode ujian besar untuk proyektor. */
    public function projectorAction(): Action
    {
        return Action::make('projector')->label('Tampilkan besar (proyektor)')->icon(Heroicon::OutlinedTv)->color('gray')
            ->modalHeading('Kode ujian')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn () => view('filament.exams.projector', ['exam' => $this->exam()->refresh()]))
            ->modalSubmitAction(false)->modalCancelActionLabel('Tutup');
    }

    public function addTimeAction(): Action
    {
        return Action::make('addTime')->label('+5')->tooltip('Tambah 5 menit')->size('sm')->color('gray')
            ->action(fn (array $arguments) => $this->onSession($arguments, fn (ExamSession $s) => app(ExamLifecycle::class)->addExtraMinutes($s, 5), 'Waktu ditambah 5 menit'));
    }

    public function forceSubmitAction(): Action
    {
        return Action::make('forceSubmit')->label('Paksa kumpul')->size('sm')->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Jawaban siswa yang sudah tersimpan langsung dikumpulkan dan dinilai. Tidak bisa dibatalkan.')
            ->action(fn (array $arguments) => $this->onSession($arguments, fn (ExamSession $s) => app(ExamLifecycle::class)->forceSubmit($s), 'Jawaban siswa dikumpulkan'));
    }

    public function resetSessionAction(): Action
    {
        return Action::make('resetSession')->label('Reset sesi')->size('sm')->color('gray')
            ->modalHeading('Reset sesi siswa?')
            ->modalDescription('Siswa bisa memilih namanya lagi dari perangkat lain. Jawaban yang sudah tersimpan IKUT TERHAPUS. Tercatat di audit log.')
            ->schema([Textarea::make('reason')->label('Alasan (wajib)')->required()->minLength(5)->maxLength(500)])
            ->action(fn (array $arguments, array $data) => $this->onSession($arguments, fn (ExamSession $s) => app(ExamLifecycle::class)->resetSession($s, $data['reason']), 'Sesi direset'));
    }

    /** Sesi dari argumen aksi harus milik ujian ini (cegah IDOR lewat request Livewire). */
    private function onSession(array $arguments, callable $callback, string $success): void
    {
        abort_unless(Gate::allows('supervise', $this->exam()), 403);
        $session = $this->exam()->sessions()->find($arguments['session'] ?? null);
        abort_if($session === null, 404);
        $session->setRelation('exam', $this->exam());

        try {
            $callback($session);
            Notification::make()->success()->title($success)->send();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Tidak bisa dilakukan')->body($e->getMessage())->send();
        }
    }

    protected function getViewData(): array
    {
        $exam = $this->exam()->refresh();
        $now = CarbonImmutable::now();

        $sessions = $exam->sessions()
            ->withCount(['answers as answered_count' => fn ($q) => $q->whereNotNull('question_option_id')])
            ->get()->keyBy('student_id');

        $students = Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $sessions->keys()))
            ->orderBy('roll_number')
            ->get(['id', 'roll_number', 'name']);

        $rows = $students->map(function (Student $st) use ($sessions, $now) {
            /** @var ExamSession|null $s */
            $s = $sessions->get($st->id);
            $status = $s?->status;

            return [
                'session_id' => $s?->id,
                'roll' => $st->roll_number,
                'name' => $st->name,
                'status' => $status,
                'status_label' => $status?->label() ?? 'Belum masuk',
                'needs_action' => $status === SessionStatus::Locked,
                'answered' => $s?->answered_count,
                'lock_count' => $s?->lock_count ?? 0,
                'joined_at' => $s?->joined_at?->setTimezone(config('app.display_timezone'))->format('H.i'),
                'extra_minutes' => $s?->extra_minutes ?? 0,
                'remaining' => $s?->deadline_at && ! $status?->isFinished()
                    ? max(0, $now->diffInSeconds($s->deadline_at, false)) : null,
                'running' => in_array($status, [SessionStatus::Active, SessionStatus::Locked], true),
                'resettable' => $s !== null && ! $status->isFinished(),
            ];
        })->sortBy([['needs_action', 'desc'], ['roll', 'asc']])->values();

        $count = fn (?SessionStatus ...$st) => $rows->filter(fn ($r) => in_array($r['status'], $st, true))->count();

        return [
            'exam' => $exam,
            'rows' => $rows,
            'scoredCount' => $exam->questions()->where('type', '!=', QuestionType::Info)->count(),
            'stats' => [
                'Belum masuk' => $count(null),
                $exam->status === ExamStatus::Ready ? 'Di lobi' : 'Mengerjakan' => $count(SessionStatus::Waiting, SessionStatus::Active),
                'Terkunci' => $count(SessionStatus::Locked),
                'Selesai' => $count(SessionStatus::Submitted, SessionStatus::Expired),
            ],
        ];
    }
}
