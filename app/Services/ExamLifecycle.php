<?php

namespace App\Services;

use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use App\Exceptions\ExamEntryException;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Perpindahan status ujian dan sesi. Server adalah sumber kebenaran (GUIDE §5). */
class ExamLifecycle
{
    public function __construct(
        private readonly ExamClock $clock,
        private readonly ScoringService $scoring,
    ) {}

    /** Kode ujian → exam yang sedang menerima siswa, atau null. */
    public function findByAccessToken(string $token): ?Exam
    {
        $exam = Exam::query()->where('access_token', strtoupper(trim($token)))->first();

        return $exam?->acceptsEntry() ? $exam : null;
    }

    /**
     * Siswa memilih namanya (S-02). Mengembalikan sesi dan token perangkat mentah;
     * token mentah hanya dikirim sekali ke browser dan tidak disimpan.
     *
     * @return array{0: ExamSession, 1: string}
     */
    public function join(Exam $exam, Student $student, ?string $ip = null, ?string $userAgent = null): array
    {
        if (! $exam->acceptsEntry()) {
            throw ExamEntryException::closed();
        }

        if ($student->cohort_id !== $exam->cohort_id || ! $student->is_active) {
            throw ExamEntryException::notInCohort();
        }

        $rawToken = bin2hex(random_bytes(32));

        $session = new ExamSession([
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
        ]);
        $session->exam()->associate($exam);
        $session->student()->associate($student);
        $session->status = SessionStatus::Waiting;
        $session->joined_at = CarbonImmutable::now();
        $session->last_seen_at = CarbonImmutable::now();
        $session->device_token_hash = hash('sha256', $rawToken);

        try {
            $session->save();
        } catch (UniqueConstraintViolationException) {
            throw ExamEntryException::nameTaken();
        }

        if ($exam->status === ExamStatus::Open) {
            // Terlambat: langsung mengerjakan dengan sisa waktu yang sama.
            $this->activate($session);
        }

        return [$session, $rawToken];
    }

    /** Pengawas menekan "Mulai ujian" di lobi (G-08 Lobi). */
    public function start(Exam $exam): void
    {
        if ($exam->status !== ExamStatus::Ready) {
            throw new InvalidArgumentException('Ujian hanya bisa dimulai dari status Siap.');
        }

        DB::transaction(function () use ($exam) {
            $exam->status = ExamStatus::Open;
            $exam->started_at = CarbonImmutable::now();
            $exam->save();

            $exam->sessions()
                ->where('status', SessionStatus::Waiting)
                ->get()
                ->each(fn (ExamSession $s) => $this->activate($s->setRelation('exam', $exam)));
        });
    }

    public function activate(ExamSession $session): void
    {
        $exam = $session->exam;

        $session->layout = $this->buildLayout($exam);
        $session->status = SessionStatus::Active;
        $session->started_at = CarbonImmutable::now();
        $session->deadline_at = $this->clock->deadlineFor($exam, $session->extra_minutes);
        $session->save();
    }

    public function addExtraMinutes(ExamSession $session, int $minutes): void
    {
        if ($minutes < 1 || $minutes > 120) {
            throw new InvalidArgumentException('Tambahan waktu harus 1–120 menit.');
        }

        $session->extra_minutes += $minutes;
        $session->deadline_at = $this->clock->deadlineFor($session->exam, $session->extra_minutes);
        $session->save();
    }

    public function submit(ExamSession $session, SubmitType $type): void
    {
        if ($session->status->isFinished()) {
            return;
        }

        $session->status = SessionStatus::Submitted;
        $session->submit_type = $type;
        $session->submitted_at = CarbonImmutable::now();
        $session->save();

        $this->scoring->score($session);
    }

    /**
     * Sesi yang melewati deadline: kumpul otomatis. Dipanggil scheduler tiap menit
     * dan secara lazy saat ada request ke sesi (GUIDE §5 aturan 10).
     */
    public function expireIfOverdue(ExamSession $session): bool
    {
        if (! in_array($session->status, [SessionStatus::Active, SessionStatus::Locked], true)
            || ! $this->clock->isPastDeadline($session)) {
            return false;
        }

        $session->status = SessionStatus::Expired;
        $session->submit_type = SubmitType::Auto;
        $session->submitted_at = $session->deadline_at;
        $session->save();

        $this->scoring->score($session);

        return true;
    }

    public function expireOverdueSessions(): int
    {
        $count = 0;

        ExamSession::query()
            ->whereIn('status', [SessionStatus::Active, SessionStatus::Locked])
            ->where('deadline_at', '<=', CarbonImmutable::now())
            ->with('exam')
            ->each(function (ExamSession $session) use (&$count) {
                $count += (int) $this->expireIfOverdue($session);
            });

        return $count;
    }

    /** "Akhiri ujian": tutup ujian dan kumpulkan semua sesi yang masih berjalan. */
    public function close(Exam $exam): void
    {
        DB::transaction(function () use ($exam) {
            $exam->sessions()
                ->whereIn('status', [SessionStatus::Active, SessionStatus::Locked])
                ->get()
                ->each(fn (ExamSession $s) => $this->submit($s, SubmitType::Forced));

            $exam->status = ExamStatus::Closed;
            $exam->entry_open = false;
            $exam->closed_at = CarbonImmutable::now();
            $exam->save();
        });
    }

    /**
     * Urutan soal/opsi per siswa (GUIDE §7). Blok info tetap di posisinya;
     * opsi benar/salah tidak diacak.
     *
     * @return array{questions: list<int>, options: array<string, list<int>>}
     */
    public function buildLayout(Exam $exam): array
    {
        $questions = $exam->questions()->with('options')->get()->values();

        $order = $questions->all();
        if ($exam->shuffle_questions) {
            $slots = [];
            $movable = [];
            foreach ($order as $i => $q) {
                if ($q->type !== QuestionType::Info) {
                    $slots[] = $i;
                    $movable[] = $q;
                }
            }
            shuffle($movable);
            foreach ($slots as $n => $i) {
                $order[$i] = $movable[$n];
            }
        }

        $options = [];
        foreach ($questions as $q) {
            if ($q->type === QuestionType::Info) {
                continue;
            }
            $ids = $q->options->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($exam->shuffle_options && $q->type === QuestionType::Mcq) {
                shuffle($ids);
            }
            $options[(string) $q->id] = $ids;
        }

        return [
            'questions' => array_map(fn (Question $q) => (int) $q->id, $order),
            'options' => $options,
        ];
    }
}
