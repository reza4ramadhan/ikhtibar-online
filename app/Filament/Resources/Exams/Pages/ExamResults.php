<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Enums\ExamStatus;
use App\Enums\ResultVisibility;
use App\Exports\ExamResultsExport;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Answer;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use App\Services\ExamResultsQuery;
use App\Services\ItemAnalysis;
use App\Services\ResultsService;
use App\Services\ScoringService;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Maatwebsite\Excel\Facades\Excel;

/**
 * G-10 Hasil: Rekap · Jawaban per siswa · Perbaiki kunci · Analisis butir (Fase 4), plus "Perbaiki nilai" dan "Ekspor & rilis".
 * Melihat = policy `view`; mengubah nilai/kunci, rilis, arsip, buka ulang = policy `update`.
 *
 * @phpstan-import-type RecapRow from ExamResultsQuery
 */
class ExamResults extends Page
{
    use InteractsWithRecord;

    protected static string $resource = ExamResource::class;

    protected string $view = 'filament.exams.results';

    #[Url]
    public string $tab = 'rekap';

    // Perbaiki nilai (per sesi: ujian pertama atau remedial, DECISIONS #41)
    public ?int $corrSessionId = null;

    public ?int $corrQuestionId = null;

    public ?string $corrPoints = null;

    public string $corrNote = '';

    // Jawaban per siswa (per sesi)
    #[Url(as: 'sesi')]
    public ?int $viewSessionId = null;

    // Perbaiki kunci
    #[Url(as: 'soal')]
    public ?int $keyQuestionId = null;

    public ?int $keyOptionId = null;

    public string $keyNote = '';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        if (! in_array($this->tab, ['rekap', 'jawaban', 'kunci', 'analisis'], true)) {
            $this->tab = 'rekap';
        }
        if ($this->keyQuestionId !== null) {
            $exists = $this->exam()->questions()->whereKey($this->keyQuestionId)->exists();
            $exists ? $this->pickKeyQuestion($this->keyQuestionId) : $this->keyQuestionId = null;
        }
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Exam && Gate::allows('view', $record);
    }

    /** G-10 tidak menampilkan langkah editor. */
    public function getSubNavigation(): array
    {
        return [];
    }

    public function exam(): Exam
    {
        /** @var Exam */
        return $this->getRecord();
    }

    public function canEdit(): bool
    {
        return Gate::allows('update', $this->exam());
    }

    public function isFinished(): bool
    {
        return in_array($this->exam()->status, [ExamStatus::Closed, ExamStatus::Archived], true);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->exam()->title.' · Hasil';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $exam = $this->exam();
        $recap = app(ExamResultsQuery::class)->recap($exam);

        return implode(' · ', array_filter([
            $exam->status->label(),
            $recap->count().' siswa',
            $recap->where('present', true)->count().' hadir',
            $exam->results_released_at ? 'hasil dirilis '.$exam->results_released_at->setTimezone(config('app.display_timezone'))->format('d/m H.i') : null,
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reopen')->label('Buka ulang ujian')->color('gray')
                ->visible(fn () => $this->exam()->status === ExamStatus::Closed && $this->canEdit())
                ->modalHeading('Buka ulang ujian?')->modalSubmitActionLabel('Buka ulang')
                ->modalDescription('Ujian kembali ke lobi dengan kode ujian baru. Siswa yang belum mengerjakan, dan siswa yang Anda pilih untuk remedial, masuk dengan kode itu dan mendapat durasi penuh saat Anda menekan "Mulai ujian". Jawaban yang sudah dikumpulkan tetap. Rilis hasil dibatalkan. Tercatat di audit log.')
                ->schema([
                    Textarea::make('reason')->label('Alasan (wajib)')->required()->minLength(5)->maxLength(500),
                    CheckboxList::make('remedial')->label('Izinkan remedial (soal sama)')
                        ->helperText(fn () => 'Nilai akhir = nilai remedial, paling tinggi '.self::fmt(ScoringService::REMEDIAL_MAX_SCORE).'; kalau lebih rendah dari nilai ujian pertama, yang dipakai nilai ujian pertama. Remedial hanya sekali per siswa. Yang tercentang otomatis: nilai di bawah '.self::fmt(ScoringService::REMEDIAL_MAX_SCORE).'.')
                        ->options(fn () => $this->remedialCandidates()->mapWithKeys(fn ($r) => [
                            $r['student']->id => $r['roll'].' – '.$r['name'].' · '.self::fmt($r['main_score']),
                        ])->all())
                        ->default(fn () => $this->remedialCandidates()
                            ->filter(fn ($r) => $r['main_score'] !== null && $r['main_score'] < ScoringService::REMEDIAL_MAX_SCORE)
                            ->map(fn ($r) => $r['student']->id)->values()->all())
                        ->columns(1)->bulkToggleable()
                        ->visible(fn () => $this->remedialCandidates()->isNotEmpty()),
                ])
                ->action(function (array $data) {
                    $this->run(fn () => app(ResultsService::class)->reopen($this->exam(), $data['reason'], array_map('intval', $data['remedial'] ?? [])), 'Ujian dibuka ulang');
                    $this->redirect(ExamResource::getUrl('monitor', ['record' => $this->exam()]));
                }),
        ];
    }

    /**
     * Siswa yang sudah mengumpulkan ujian pertama dan belum pernah remedial (DECISIONS #41).
     *
     * @return Collection<int, RecapRow>
     */
    private function remedialCandidates(): Collection
    {
        return app(ExamResultsQuery::class)->recap($this->exam())
            ->filter(fn (array $r) => self::isRemedialCandidate($r))
            ->values();
    }

    /** @param  RecapRow  $row */
    private static function isRemedialCandidate(array $row): bool
    {
        return $row['session'] !== null && $row['session']->status->isFinished() && $row['remedial'] === null;
    }

    // ---------- Perbaiki nilai ----------

    public function pickForCorrection(int $sessionId, ?int $questionId = null): void
    {
        $this->corrSessionId = $sessionId;
        $this->corrQuestionId = $questionId;
        $this->corrPoints = null;
        $this->tab = 'rekap';
    }

    public function updatedCorrQuestionId(): void
    {
        $this->corrPoints = null;
    }

    public function saveCorrection(): void
    {
        abort_unless($this->canEdit(), 403);
        $this->validate([
            'corrSessionId' => ['required', 'integer'],
            'corrQuestionId' => ['required', 'integer'],
            'corrPoints' => ['required', 'numeric', 'min:0', 'max:999'],
            'corrNote' => ['required', 'string', 'min:5', 'max:500'],
        ], [], [
            'corrSessionId' => 'siswa', 'corrQuestionId' => 'soal', 'corrPoints' => 'poin baru', 'corrNote' => 'catatan',
        ]);

        $session = $this->ownSession($this->corrSessionId);
        $question = $this->exam()->questions()->findOrFail($this->corrQuestionId);

        $this->run(function () use ($session, $question) {
            app(ResultsService::class)->correctPoints($session, $question, (float) $this->corrPoints, $this->corrNote, auth()->user());
            $this->corrNote = '';
            $this->corrPoints = null;
        }, 'Nilai diperbaiki');
    }

    // ---------- Perbaiki kunci ----------

    public function pickKeyQuestion(int $questionId): void
    {
        $question = $this->exam()->questions()->with('options')->findOrFail($questionId);
        $this->keyQuestionId = $question->id;
        $this->keyOptionId = $question->correctOption()?->id;
        $this->keyNote = '';
    }

    /** Dari tab Analisis butir: langsung ke Perbaiki kunci untuk soal itu. */
    public function openKey(int $questionId): void
    {
        $this->tab = 'kunci';
        $this->pickKeyQuestion($questionId);
    }

    public function chooseKeyOption(int $optionId): void
    {
        $this->keyOptionId = $optionId;
    }

    public function saveKey(): void
    {
        abort_unless($this->canEdit(), 403);
        $this->validate([
            'keyQuestionId' => ['required', 'integer'],
            'keyOptionId' => ['required', 'integer'],
            'keyNote' => ['required', 'string', 'min:5', 'max:500'],
        ], [], ['keyOptionId' => 'kunci baru', 'keyNote' => 'catatan']);

        $question = $this->exam()->questions()->findOrFail($this->keyQuestionId);
        $this->run(function () use ($question) {
            $count = app(ResultsService::class)->correctKey($question, (int) $this->keyOptionId, $this->keyNote);
            $this->keyNote = '';
            Notification::make()->success()->title("Kunci diperbaiki, {$count} siswa dinilai ulang")->send();
        }, null);
    }

    // ---------- Ekspor & rilis ----------

    public function exportAction(): Action
    {
        return Action::make('export')->label('Unduh Excel (rekap, jawaban, analisis)')->color('gray')
            ->action(function () {
                $exam = $this->exam();
                Audit::log('exam.results_exported', $exam, ['format' => 'xlsx']);

                return Excel::download(new ExamResultsExport($exam), 'hasil-'.Str::slug($exam->title).'.xlsx');
            });
    }

    public function printAction(): Action
    {
        return Action::make('print')->label('Unduh PDF jawaban per siswa')->color('gray')
            ->tooltip('Membuka halaman siap cetak; pilih "Simpan sebagai PDF".')
            ->url(fn () => route('filament.guru.exams.answer-sheets', $this->exam()), shouldOpenInNewTab: true);
    }

    /** Tab Analisis butir (DECISIONS #42). */
    public function printAnalysisAction(): Action
    {
        return Action::make('printAnalysis')->label('Cetak analisis')->color('gray')
            ->tooltip('Membuka halaman siap cetak; bisa juga "Simpan sebagai PDF".')
            ->url(fn () => route('filament.guru.exams.item-analysis', $this->exam()), shouldOpenInNewTab: true);
    }

    public function releaseAction(): Action
    {
        return Action::make('release')->label('Rilis hasil ke siswa')->color('primary')
            ->visible(fn () => $this->exam()->results_released_at === null && $this->canEdit())
            ->disabled(fn () => ! $this->isFinished())
            ->requiresConfirmation()
            ->modalDescription(fn () => $this->exam()->result_visibility === ResultVisibility::Score
                ? 'Siswa bisa melihat skornya di perangkat yang dipakai saat ujian. Nilai menjadi final; perubahan berikutnya wajib beralasan.'
                : 'Setelan ujian: hasil tidak ditampilkan ke siswa. Nilai menjadi final; perubahan berikutnya wajib beralasan.')
            ->action(fn () => $this->run(fn () => app(ResultsService::class)->release($this->exam()), 'Hasil dirilis'));
    }

    public function archiveAction(): Action
    {
        return ExamActions::archive()->record(fn () => $this->exam())->label('Arsipkan ujian')->icon(null);
    }

    /** Sesi selalu dicari lewat ujian ini (cegah IDOR). */
    private function ownSession(?int $sessionId): ExamSession
    {
        return $this->exam()->sessions()->findOrFail($sessionId);
    }

    private function run(callable $callback, ?string $success): void
    {
        try {
            $callback();
            if ($success) {
                Notification::make()->success()->title($success)->send();
            }
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Tidak bisa disimpan')->body($e->getMessage())->send();
        }
    }

    protected function getViewData(): array
    {
        $exam = $this->exam()->refresh();
        $query = app(ExamResultsQuery::class);
        $recap = $query->recap($exam);
        $questions = $query->scoredQuestions($exam);

        $attempts = $query->attempts($exam);
        $data = [
            'exam' => $exam,
            'recap' => $recap,
            'attempts' => $attempts,
            'questions' => $questions,
            'query' => $query,
        ];

        // Perbaiki nilai: konteks siswa + soal yang dipilih
        $corrSession = $this->corrSessionId ? $attempts->firstWhere('session.id', $this->corrSessionId)['session'] ?? null : null;
        $corrQuestion = $this->corrQuestionId ? $questions->firstWhere('id', $this->corrQuestionId) : null;
        $corrAnswer = $corrSession && $corrQuestion ? $query->answersFor($corrSession)->get($corrQuestion->id) : null;
        $data += compact('corrSession', 'corrQuestion', 'corrAnswer');

        if ($this->tab === 'jawaban') {
            $this->viewSessionId ??= $attempts->first()['session']->id ?? null;
            $view = $attempts->firstWhere('session.id', $this->viewSessionId);
            $data['viewAttempt'] = $view;
            $data['viewAnswers'] = $view ? $query->answersFor($view['session']) : collect();
        }

        if ($this->tab === 'kunci') {
            $finished = $recap->where('present', true)->pluck('session')->filter(fn ($s) => $s->status->isFinished());
            $data['correctRates'] = $questions->mapWithKeys(function (Question $q) use ($finished) {
                $total = $finished->count();
                $right = $total ? Answer::query()
                    ->whereIn('exam_session_id', $finished->pluck('id'))
                    ->where('question_id', $q->id)->where('is_correct', true)->count() : 0;

                return [$q->id => $total ? round($right / $total * 100) : null];
            });
            $data['keyQuestion'] = $this->keyQuestionId ? $questions->firstWhere('id', $this->keyQuestionId) : null;
        }

        if ($this->tab === 'analisis') {
            $data['analysis'] = app(ItemAnalysis::class)->analyze($exam);
        }

        return $data;
    }

    /** 0,65 → "65%" (analisis butir). */
    public static function pct(?float $v): string
    {
        return $v === null ? '—' : round($v * 100).'%';
    }

    /** 0,4 → "0,40" (analisis butir). */
    public static function dec(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 2, ',', '');
    }

    public static function fmt(?float $n): string
    {
        return $n === null ? '—' : rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
