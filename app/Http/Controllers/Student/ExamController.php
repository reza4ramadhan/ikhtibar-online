<?php

namespace App\Http\Controllers\Student;

use App\Enums\LockReason;
use App\Enums\QuestionType;
use App\Enums\ResultVisibility;
use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use App\Http\Controllers\Controller;
use App\Http\Resources\StudentQuestionResource;
use App\Models\Answer;
use App\Models\ExamSession;
use App\Models\Question;
use App\Services\ExamLifecycle;
use App\Services\IntegrityService;
use App\Services\ScoringService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Halaman dan endpoint ujian siswa (S-03 lobi, S-04 mengerjakan, S-06 selesai).
 * Akses sudah dicek middleware `exam.device`.
 */
class ExamController extends Controller
{
    public function __construct(
        private readonly ExamLifecycle $lifecycle,
        private readonly IntegrityService $integrity,
        private readonly ScoringService $scoring,
    ) {}

    public function show(ExamSession $examSession): View
    {
        $session = $examSession->load('exam.subject:id,name', 'exam.cohort:id,name', 'student:id,roll_number,name');
        $exam = $session->exam;

        $scoredCount = $exam->questions()->where('type', '!=', QuestionType::Info)->count();

        if ($session->status->isFinished()) {
            return view('student.finished', [
                'session' => $session,
                'exam' => $exam,
                'answeredCount' => $session->answers()->whereNotNull('question_option_id')->count(),
                'scoredCount' => $scoredCount,
                'score' => $this->visibleScore($session),
                // Skor akan tampil tetapi belum dirilis: halaman memuat ulang sendiri (DECISIONS #37).
                'awaitingRelease' => $exam->result_visibility === ResultVisibility::Score && $exam->results_released_at === null,
            ]);
        }

        return view('student.exam', [
            'session' => $session,
            'exam' => $exam,
            'config' => [
                'status' => $session->status->value,
                'deadlineAt' => $session->deadline_at?->toIso8601String(),
                'serverNow' => CarbonImmutable::now()->toIso8601String(),
                'lockAnswered' => $exam->lock_answered_questions,
                'lockEnabled' => $exam->lock_enabled,
                'lockNoteSent' => $session->status === SessionStatus::Locked && filled($session->openLock()?->student_note),
                'storageKey' => 'ikhtibar:session:'.$session->id,
                'urls' => [
                    'status' => route('student.exam.status', $session),
                    'questions' => route('student.exam.questions', $session),
                    'answers' => route('student.exam.answers', $session),
                    'submit' => route('student.exam.submit', $session),
                    'lock' => route('student.exam.lock', $session),
                    'note' => route('student.exam.note', $session),
                ],
            ],
            'scoredCount' => $scoredCount,
        ]);
    }

    /** Polling di lobi / saat terkunci. Hanya status dan waktu (SECURITY §5). */
    public function status(ExamSession $examSession): JsonResponse
    {
        return response()->json([
            'status' => $examSession->status->value,
            'deadline_at' => $examSession->deadline_at?->toIso8601String(),
            'now' => CarbonImmutable::now()->toIso8601String(),
        ]);
    }

    public function questions(ExamSession $examSession): JsonResponse
    {
        if ($error = $this->rejectUnlessActive($examSession)) {
            return $error;
        }

        $layout = $examSession->layout ?? ['questions' => [], 'options' => []];
        $questions = Question::query()
            ->where('exam_id', $examSession->exam_id)
            ->whereIn('id', $examSession->layoutQuestionIds())
            ->with('options:id,question_id,body')
            ->get()
            ->keyBy('id');

        $items = collect($examSession->layoutQuestionIds())
            ->map(fn (int $id) => $questions->get($id))
            ->filter()
            ->map(fn (Question $q) => (new StudentQuestionResource($q, $layout['options'][(string) $q->id] ?? []))->resolve())
            ->values();

        $answers = $examSession->answers()
            ->get(['question_id', 'question_option_id', 'is_flagged', 'closed_at'])
            ->mapWithKeys(fn (Answer $a) => [$a->question_id => [
                'option_id' => $a->question_option_id,
                'flagged' => $a->is_flagged,
                'closed' => $a->closed_at !== null,
            ]]);

        return response()->json([
            'items' => $items,
            'answers' => (object) $answers->all(),
            'deadline_at' => $examSession->deadline_at?->toIso8601String(),
            'now' => CarbonImmutable::now()->toIso8601String(),
        ]);
    }

    /**
     * Simpan jawaban (batch, idempoten) sekaligus heartbeat. Validasi SECURITY §5:
     * soal ada di layout sesi, opsi milik soal itu, sesi aktif dan belum lewat waktu.
     */
    public function saveAnswers(Request $request, ExamSession $examSession): JsonResponse
    {
        if ($error = $this->rejectUnlessActive($examSession)) {
            return $error;
        }

        $data = $request->validate([
            'answers' => ['present', 'array', 'max:200'],
            'answers.*.question_id' => ['required', 'integer'],
            'answers.*.option_id' => ['nullable', 'integer'],
            'answers.*.flagged' => ['sometimes', 'boolean'],
            'answers.*.client_saved_at' => ['nullable', 'integer'],
        ]);

        $layout = $examSession->layout ?? ['questions' => [], 'options' => []];
        $allowedQuestions = array_flip($examSession->layoutQuestionIds());
        $infoIds = Question::query()
            ->whereIn('id', $examSession->layoutQuestionIds())
            ->where('type', QuestionType::Info)
            ->pluck('id')->flip();

        foreach ($data['answers'] as $i => $item) {
            $qid = (int) $item['question_id'];
            $oid = $item['option_id'] ?? null;
            $validOptions = array_map('intval', $layout['options'][(string) $qid] ?? []);

            if (! isset($allowedQuestions[$qid]) || $infoIds->has($qid)
                || ($oid !== null && ! in_array((int) $oid, $validOptions, true))) {
                Log::warning('exam.answer_rejected', ['exam_session_id' => $examSession->id, 'index' => $i]);

                return response()->json(['message' => 'Jawaban tidak valid untuk sesi ini.'], 422);
            }
        }

        $lockAnswered = $examSession->exam->lock_answered_questions;

        // "Tutup soal yang sudah dijawab": jawaban yang sudah tertutup tidak boleh diubah.
        if ($lockAnswered) {
            $closed = $examSession->answers()->whereNotNull('closed_at')->get()->keyBy('question_id');
            foreach ($data['answers'] as $item) {
                $existing = $closed->get((int) $item['question_id']);
                if ($existing && (int) $existing->question_option_id !== (int) ($item['option_id'] ?? 0)) {
                    Log::info('exam.answer_closed', ['exam_session_id' => $examSession->id]);

                    return response()->json([
                        'message' => 'Soal ini sudah ditutup karena Anda sudah pindah soal.',
                        'closed_question_id' => (int) $item['question_id'],
                    ], 409);
                }
            }
        }

        DB::transaction(function () use ($request, $data, $examSession, $lockAnswered) {
            foreach ($data['answers'] as $item) {
                $clientAt = $this->clientTime($item['client_saved_at'] ?? null);

                $answer = Answer::query()
                    ->where('exam_session_id', $examSession->id)
                    ->where('question_id', (int) $item['question_id'])
                    ->first();
                if ($answer === null) {
                    $answer = new Answer;
                    $answer->exam_session_id = $examSession->id;
                    $answer->question_id = (int) $item['question_id'];
                }

                // Kiriman lama yang datang terlambat tidak menimpa yang lebih baru.
                if ($answer->exists && $clientAt && $answer->client_saved_at?->greaterThan($clientAt)) {
                    continue;
                }

                $answer->question_option_id = $item['option_id'] ?? null;
                $answer->is_flagged = (bool) ($item['flagged'] ?? false);
                $answer->client_saved_at = $clientAt;
                $answer->save();
            }

            // Siswa menyimpan jawaban soal lain = sudah pindah soal: tutup semua jawaban lain.
            // Dalam satu batch (antrean offline), soal yang terakhir diubah tetap terbuka.
            if ($lockAnswered && $data['answers'] !== []) {
                $latest = $request->collect('answers')->sortBy(fn ($a, $i) => [$a['client_saved_at'] ?? 0, $i])->last();
                $examSession->answers()
                    ->whereNull('closed_at')
                    ->whereNotNull('question_option_id')
                    ->where('question_id', '!=', (int) $latest['question_id'])
                    ->update(['closed_at' => CarbonImmutable::now()]);
            }

            $examSession->last_seen_at = CarbonImmutable::now();
            $examSession->save();
        });

        return response()->json([
            'saved' => count($data['answers']),
            'deadline_at' => $examSession->deadline_at?->toIso8601String(),
            'now' => CarbonImmutable::now()->toIso8601String(),
        ]);
    }

    public function submit(ExamSession $examSession): JsonResponse
    {
        if ($error = $this->rejectUnlessActive($examSession)) {
            return $error;
        }

        $this->lifecycle->submit($examSession, SubmitType::Manual);

        return response()->json(['status' => $examSession->status->value]);
    }

    /**
     * Browser melapor pemicu kunci (GUIDE §6). Bisa dari fetch atau navigator.sendBeacon (pagehide).
     * Server yang memutuskan; jawaban hanya {status}.
     */
    public function lock(Request $request, ExamSession $examSession): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', Rule::in(LockReason::clientReasons())],
            'client_time' => ['nullable', 'string', 'max:40'],
        ]);

        $this->integrity->lock($examSession, LockReason::from($data['reason']), [
            'user_agent' => $request->userAgent(),
            'client_time' => $data['client_time'] ?? null,
        ]);

        return response()->json(['status' => $examSession->fresh()->status->value]);
    }

    /** S-05 "Minta dibuka": alasan siswa (wajib, min. 5 karakter). */
    public function note(Request $request, ExamSession $examSession): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], [
            'note.min' => 'Alasan minimal 5 karakter.',
            'note.required' => 'Tulis alasan Anda keluar dari layar.',
        ]);

        try {
            $this->integrity->submitNote($examSession, $data['note']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => $examSession->status->value, 'message' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $examSession->status->value]);
    }

    /**
     * Jam perangkat siswa hanya untuk debugging dan urutan kiriman (SECURITY §5). Nilai yang tidak
     * masuk akal (jam HP reset ke 1970, atau jauh di masa depan) diabaikan, bukan menolak jawaban.
     */
    private function clientTime(mixed $ms): ?CarbonImmutable
    {
        if (! is_numeric($ms)) {
            return null;
        }
        $ms = (int) $ms;

        // 2000-01-01 s/d 2100-01-01 (UTC), dalam milidetik.
        return $ms >= 946_684_800_000 && $ms < 4_102_444_800_000 ? CarbonImmutable::createFromTimestampMs($ms) : null;
    }

    /** 423 terkunci, 409 belum mulai/sudah dikumpulkan, 410 waktu habis (GUIDE §5 aturan 2). */
    private function rejectUnlessActive(ExamSession $session): ?JsonResponse
    {
        $code = match ($session->status) {
            SessionStatus::Active => null,
            SessionStatus::Locked => 423,
            SessionStatus::Expired => 410,
            SessionStatus::Waiting, SessionStatus::Submitted => 409,
        };

        if ($code === null) {
            return null;
        }

        if ($code === 423) {
            Log::info('exam.rejected_locked', ['exam_session_id' => $session->id]);
        }

        return response()->json(['status' => $session->status->value, 'message' => match ($code) {
            423 => 'Ujian terkunci. Tunggu pengawas.',
            410 => 'Waktu ujian sudah habis.',
            default => $session->status === SessionStatus::Waiting
                ? 'Ujian belum dimulai.'
                : 'Jawaban sudah dikumpulkan.',
        }], $code);
    }

    /** Nilai akhir siswa di ujian ini, termasuk remedial (DECISIONS #41), hanya setelah dirilis. */
    private function visibleScore(ExamSession $session): ?string
    {
        $exam = $session->exam;
        if ($exam->result_visibility !== ResultVisibility::Score || $exam->results_released_at === null || $session->score === null) {
            return null;
        }

        $own = $exam->sessions()->where('student_id', $session->student_id)->whereNotNull('score')->pluck('score', 'attempt');
        $final = $this->scoring->finalScore(
            isset($own[ExamSession::ATTEMPT_MAIN]) ? (float) $own[ExamSession::ATTEMPT_MAIN] : null,
            isset($own[ExamSession::ATTEMPT_REMEDIAL]) ? (float) $own[ExamSession::ATTEMPT_REMEDIAL] : null,
        );

        return $final === null ? null : number_format($final, 2, ',', '.');
    }
}
