<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\DeviceRequestStatus;
use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Filament\Concerns\ThrottlesMonitoring;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\DeviceRequest;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\LockEvent;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Services\IntegrityService;
use App\Services\SessionTimeline;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Attributes\Url;

/**
 * G-08 Lobi (status Siap) dan Monitoring (Dibuka). Polling 5 detik (GUIDE §4).
 * Membuka kunci dan izin pindah perangkat menyusul di Fase 2.
 */
class MonitorExam extends Page
{
    use InteractsWithRecord;
    use ThrottlesMonitoring;

    protected static string $resource = ExamResource::class;

    protected string $view = 'filament.exams.monitor';

    /** Sesi yang detailnya tampil di panel kanan (klik nama siswa). Disimpan di URL supaya bertahan saat dimuat ulang. */
    #[Url(as: 'siswa', except: null)]
    public ?int $selectedSession = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Exam && Gate::allows('supervise', $record);
    }

    /** Klik nama siswa: tampilkan detailnya di panel kanan tanpa pindah halaman. */
    public function selectSession(int $session): void
    {
        $this->selectedSession = $session;
    }

    public function closeDetail(): void
    {
        $this->selectedSession = null;
    }

    /** Klik nama + polling 5 detik: batasnya dilonggarkan (SECURITY §9, DECISIONS #26). */
    protected function monitoringRateLimit(): int
    {
        return 60;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->exam()->title.' · '.($this->exam()->status === ExamStatus::Ready ? 'Lobi' : 'Monitoring');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $e = $this->exam();
        $parts = array_filter([
            $e->cohort->name,
            $e->duration_minutes.' menit',
            $e->status === ExamStatus::Open ? ($e->entry_open ? 'pintu masuk terbuka' : 'pintu masuk ditutup') : null,
        ]);
        $status = $e->status === ExamStatus::Ready
            ? '<span class="ik-pill ik-pill-ok">'.e($e->status->label()).'</span>'
            : e($e->status->label());

        // Lobi: status sebagai pil (G-08 Lobi); Dibuka: teks biasa (G-08 Monitoring).
        return new HtmlString($status.' · '.e(implode(' · ', $parts)));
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

    /** Tombol kepala persis prototype: Lobi = Edit soal · Kembalikan ke Draf · Mulai ujian; Dibuka = Buka semua yang terkunci · Tutup pintu masuk · Akhiri ujian. */
    protected function getHeaderActions(): array
    {
        $lockedCount = fn () => $this->exam()->sessions()->where('status', SessionStatus::Locked)->count();

        return [
            Action::make('unlockAll')->label(fn () => 'Buka semua yang terkunci ('.$lockedCount().')')->color('gray')
                ->visible(fn () => $this->exam()->status === ExamStatus::Open && $lockedCount() > 0 && Gate::allows('supervise', $this->exam()))
                ->requiresConfirmation()
                ->modalDescription('Semua siswa yang terkunci bisa melanjutkan. Pastikan Anda sudah memeriksa mereka di ruangan.')
                ->action(function () {
                    abort_unless(Gate::allows('supervise', $this->exam()), 403);
                    $n = app(IntegrityService::class)->unlockAll($this->exam(), auth()->user());
                    Notification::make()->success()->title("{$n} siswa dibuka kuncinya")->send();
                }),
            Action::make('edit')->label('Edit soal')->color('gray')
                ->visible(fn () => $this->exam()->questionsEditable() && $this->exam()->status === ExamStatus::Ready && Gate::allows('update', $this->exam()))
                ->url(fn () => ExamResource::getUrl('questions', ['record' => $this->exam()])),
            ExamActions::backToDraft()->record(fn () => $this->exam()),
            ExamActions::toggleEntry()->record(fn () => $this->exam())->icon(null)
                ->visible(fn () => $this->exam()->status === ExamStatus::Open && Gate::allows('supervise', $this->exam())),
            ExamActions::close()->record(fn () => $this->exam())->color('gray')->icon(null)
                ->extraAttributes(['class' => 'ik-danger-text'])
                ->successRedirectUrl(fn () => ExamResource::getUrl('results', ['record' => $this->exam()])),
            ExamActions::start()->record(fn () => $this->exam())->icon(null),
        ];
    }

    /** "Buat kode baru" ada di kartu kode ujian (tidak di kepala halaman). */
    public function regenerateTokenAction(): Action
    {
        return ExamActions::regenerateToken()->record(fn () => $this->exam())->icon(null)->link()->size('sm');
    }

    public function unlockAction(): Action
    {
        return Action::make('unlock')->label('Buka kunci')->size('sm')->color('primary')
            ->action(fn (array $arguments) => $this->onSession($arguments, fn (ExamSession $s) => app(IntegrityService::class)->unlock($s, auth()->user()), 'Kunci dibuka'));
    }

    public function approveDeviceAction(): Action
    {
        return Action::make('approveDevice')->label('Izinkan')->size('sm')->color('primary')
            ->requiresConfirmation()
            ->modalDescription('Perangkat baru mengambil alih sesi ini; perangkat lama tidak bisa dipakai lagi. Pastikan siswanya benar.')
            ->action(fn (array $arguments) => $this->onDeviceRequest($arguments, fn ($r) => app(IntegrityService::class)->approveDevice($r, auth()->user()), 'Pindah perangkat diizinkan'));
    }

    public function rejectDeviceAction(): Action
    {
        return Action::make('rejectDevice')->label('Tolak')->size('sm')->color('gray')
            ->action(fn (array $arguments) => $this->onDeviceRequest($arguments, fn ($r) => app(IntegrityService::class)->rejectDevice($r, auth()->user()), 'Permintaan ditolak'));
    }

    /**
     * Permintaan harus milik sesi di ujian ini (cegah IDOR lewat argumen aksi).
     *
     * @param  array<string, mixed>  $arguments
     */
    private function onDeviceRequest(array $arguments, callable $callback, string $success): void
    {
        abort_unless(Gate::allows('supervise', $this->exam()), 403);
        $request = DeviceRequest::query()->whereKey($arguments['request'] ?? null)
            ->whereIn('exam_session_id', $this->exam()->sessions()->select('id'))->first();
        abort_if($request === null, 404);

        try {
            $callback($request);
            Notification::make()->success()->title($success)->send();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Tidak bisa dilakukan')->body($e->getMessage())->send();
        }
    }

    public function addTenAction(): Action
    {
        return Action::make('addTen')->label('+10 menit')->size('sm')->color('gray')
            ->action(fn (array $arguments) => $this->onSession($arguments, fn (ExamSession $s) => app(ExamLifecycle::class)->addExtraMinutes($s, 10), 'Waktu ditambah 10 menit'));
    }

    public function addFiveAction(): Action
    {
        return Action::make('addFive')->label('+5 menit')->size('sm')->color('gray')
            ->action(fn (array $arguments) => $this->onSession($arguments, fn (ExamSession $s) => app(ExamLifecycle::class)->addExtraMinutes($s, 5), 'Waktu ditambah 5 menit'));
    }

    /** Kode ujian besar untuk proyektor. */
    public function projectorAction(): Action
    {
        return Action::make('projector')->label('Tampilkan besar (proyektor)')->color('gray')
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

    /**
     * Sesi dari argumen aksi harus milik ujian ini (cegah IDOR lewat request Livewire).
     *
     * @param  array<string, mixed>  $arguments
     */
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

    private function duration(float|int $seconds): string
    {
        $seconds = (int) max(0, $seconds);

        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Data panel detail (G-09 ringkas). Sesi dicari lewat ujian ini saja (cegah IDOR lewat properti Livewire).
     *
     * @return array<string, mixed>|null
     */
    private function detailData(Exam $exam, CarbonImmutable $now): ?array
    {
        if ($this->selectedSession === null) {
            return null;
        }
        $session = $exam->sessions()->with('student:id,roll_number,name')->find($this->selectedSession);
        if ($session === null) {
            $this->selectedSession = null; // mis. sesinya baru direset

            return null;
        }
        $session->setRelation('exam', $exam);
        app(ExamLifecycle::class)->expireIfOverdue($session);
        $status = $session->status;

        return [
            'session' => $session,
            'timeline' => app(SessionTimeline::class)->for($session),
            'answered' => $session->answers()->whereNotNull('question_option_id')->count(),
            'locked' => $status === SessionStatus::Locked,
            'running' => in_array($status, [SessionStatus::Active, SessionStatus::Locked], true),
            'pending_request' => DeviceRequest::query()->where('exam_session_id', $session->id)
                ->where('status', DeviceRequestStatus::Pending)->exists(),
            'remaining' => $session->deadline_at && ! $status->isFinished()
                ? max(0, (int) $now->diffInSeconds($session->deadline_at, false)) : null,
            'locked_for' => $status === SessionStatus::Locked && $session->locked_at
                ? $this->duration($session->locked_at->diffInSeconds($now)) : null,
            'url' => ExamResource::getUrl('student', ['record' => $exam, 'session' => $session->id]),
        ];
    }

    protected function getViewData(): array
    {
        $exam = $this->exam()->refresh();
        $now = CarbonImmutable::now();

        // Satu sesi per siswa: remedial kalau ada, selain itu ujian pertama (DECISIONS #41).
        $sessions = $exam->sessions()
            ->withCount(['answers as answered_count' => fn ($q) => $q->whereNotNull('question_option_id')])
            ->orderBy('attempt')->get()->keyBy('student_id');
        $pending = DeviceRequest::query()->where('status', DeviceRequestStatus::Pending)
            ->whereIn('exam_session_id', $sessions->pluck('id'))->get()->keyBy('exam_session_id');

        // Kunci yang masih aktif: jenis kejadian dan pesan siswa (S-05), untuk daftar HP.
        $openLocks = LockEvent::query()
            ->whereIn('exam_session_id', $sessions->where('status', SessionStatus::Locked)->pluck('id'))
            ->whereNull('unlocked_at')->latest('id')
            ->get(['id', 'exam_session_id', 'reason', 'student_note'])
            ->unique('exam_session_id')->keyBy('exam_session_id');

        $students = Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $sessions->keys()))
            ->orderBy('roll_number')
            ->get(['id', 'roll_number', 'name']);

        $rows = $students->map(function (Student $st) use ($sessions, $pending, $openLocks, $now, $exam) {
            /** @var ExamSession|null $s */
            $s = $sessions->get($st->id);
            $status = $s?->status;
            $request = $s ? $pending->get($s->id) : null;

            return [
                'session_id' => $s?->id,
                'roll' => $st->roll_number,
                'name' => $st->name,
                'status' => $status,
                'request_id' => $request?->id,
                'detail_url' => $s ? ExamResource::getUrl('student', ['record' => $exam, 'session' => $s->id]) : null,
                'status_label' => match (true) {
                    $request !== null => 'Minta pindah perangkat',
                    $status === SessionStatus::Locked && $s->locked_at !== null => 'Terkunci · '.$this->duration($s->locked_at->diffInSeconds($now)),
                    default => $status?->label() ?? 'Belum masuk',
                }.($s?->isRemedial() ? ' · remedial' : ''),
                'needs_action' => $status === SessionStatus::Locked || $request !== null,
                'locked' => $status === SessionStatus::Locked,
                'lock_reason' => $s ? $openLocks->get($s->id)?->reason->label() : null,
                'lock_note' => $s ? $openLocks->get($s->id)?->student_note : null,
                'answered' => $s?->answered_count,
                'lock_count' => $s->lock_count ?? 0,
                'joined_at' => $s?->joined_at?->setTimezone(config('app.display_timezone'))->format('H.i'),
                'extra_minutes' => $s->extra_minutes ?? 0,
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
            'detail' => $this->detailData($exam, $now),
            'needsAction' => $rows->where('needs_action', true)->count(),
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
