<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Filament\Concerns\ThrottlesMonitoring;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Services\ExamLifecycle;
use App\Services\IntegrityService;
use App\Services\SessionTimeline;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/** G-09 Detail siswa: log kejadian + aksi pengawasan untuk satu sesi. Polling 5 detik. */
class StudentDetail extends Page
{
    use InteractsWithRecord;
    use ThrottlesMonitoring;

    protected static string $resource = ExamResource::class;

    protected string $view = 'filament.exams.student-detail';

    public int $sessionId;

    public function mount(int|string $record, int|string $session): void
    {
        $this->record = $this->resolveRecord($record);
        // Sesi harus milik ujian di URL (scoped binding, SECURITY §4).
        $this->sessionId = (int) $this->exam()->sessions()->findOrFail($session)->id;
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Exam && Gate::allows('supervise', $record);
    }

    public function getSubNavigation(): array
    {
        return [];
    }

    public function exam(): Exam
    {
        /** @var Exam */
        return $this->getRecord();
    }

    public function examSession(): ExamSession
    {
        return $this->exam()->sessions()->with('student:id,roll_number,name')->findOrFail($this->sessionId);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->examSession()->student->displayName();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->exam()->title.' · Detail siswa';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('← Kembali ke Monitoring')->color('gray')
                ->url(fn () => ExamResource::getUrl('monitor', ['record' => $this->exam()])),
        ];
    }

    public function unlockAction(): Action
    {
        return Action::make('unlock')->label('Buka kunci')->color('primary')->size('lg')
            ->action(fn () => $this->run(fn (ExamSession $s) => app(IntegrityService::class)->unlock($s, auth()->user()), 'Kunci dibuka'));
    }

    public function addFiveAction(): Action
    {
        return Action::make('addFive')->label('+5 menit')->color('gray')
            ->action(fn () => $this->run(fn (ExamSession $s) => app(ExamLifecycle::class)->addExtraMinutes($s, 5), 'Waktu ditambah 5 menit'));
    }

    public function addTenAction(): Action
    {
        return Action::make('addTen')->label('+10 menit')->color('gray')
            ->action(fn () => $this->run(fn (ExamSession $s) => app(ExamLifecycle::class)->addExtraMinutes($s, 10), 'Waktu ditambah 10 menit'));
    }

    public function forceSubmitAction(): Action
    {
        return Action::make('forceSubmit')->label('Paksa kumpul')->color('gray')->extraAttributes(['class' => 'ik-danger-text'])
            ->requiresConfirmation()
            ->modalDescription('Jawaban yang sudah tersimpan langsung dikumpulkan dan dinilai. Tidak bisa dibatalkan.')
            ->action(fn () => $this->run(fn (ExamSession $s) => app(ExamLifecycle::class)->forceSubmit($s), 'Jawaban siswa dikumpulkan'));
    }

    public function resetSessionAction(): Action
    {
        return Action::make('resetSession')->label('Reset sesi')->color('gray')->extraAttributes(['class' => 'ik-danger-text'])
            ->modalHeading('Reset sesi siswa?')
            ->modalDescription('Siswa bisa memilih namanya lagi dari perangkat lain. Jawaban yang sudah tersimpan IKUT TERHAPUS. Tercatat di audit log.')
            ->schema([Textarea::make('reason')->label('Alasan (wajib)')->required()->minLength(5)->maxLength(500)])
            ->action(function (array $data) {
                $this->run(fn (ExamSession $s) => app(ExamLifecycle::class)->resetSession($s, $data['reason']), 'Sesi direset');
                $this->redirect(ExamResource::getUrl('monitor', ['record' => $this->exam()]));
            });
    }

    private function run(callable $callback, string $success): void
    {
        abort_unless(Gate::allows('supervise', $this->exam()), 403);
        $session = $this->examSession();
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
        $session = $this->examSession();
        $session->setRelation('exam', $this->exam());
        app(ExamLifecycle::class)->expireIfOverdue($session);
        $now = CarbonImmutable::now();

        return [
            'session' => $session,
            'timeline' => app(SessionTimeline::class)->for($session),
            'answered' => $session->answers()->whereNotNull('question_option_id')->count(),
            'scored' => $this->exam()->questions()->where('type', '!=', QuestionType::Info)->count(),
            'remaining' => $session->deadline_at && ! $session->status->isFinished()
                ? max(0, (int) $now->diffInSeconds($session->deadline_at, false)) : null,
            'lockedFor' => $session->status === SessionStatus::Locked && $session->locked_at
                ? (int) $session->locked_at->diffInSeconds($now) : null,
        ];
    }
}
