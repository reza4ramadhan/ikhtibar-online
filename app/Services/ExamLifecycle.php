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
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Random\Randomizer;

/** Perpindahan status ujian dan sesi. Server adalah sumber kebenaran (GUIDE §5). */
class ExamLifecycle
{
    public function __construct(
        private readonly ExamClock $clock,
        private readonly ScoringService $scoring,
        private readonly ExamReadiness $readiness,
    ) {}

    /** Kode ujian → exam yang sedang menerima siswa, atau null. */
    public function findByAccessToken(string $token): ?Exam
    {
        $exam = Exam::query()->where('access_token', strtoupper(trim($token)))->first();

        return $exam?->acceptsEntry() ? $exam : null;
    }

    /**
     * Ujian dengan kode ini yang sudah pernah dibuka untuk siswa (bukan draf), dipakai hanya untuk
     * mengembalikan perangkat yang sudah punya sesi di ujian itu ke sesinya (DECISIONS #37).
     */
    public function findByAccessTokenForReturn(string $token): ?Exam
    {
        $exam = Exam::query()->where('access_token', strtoupper(trim($token)))->first();

        return $exam !== null && $exam->status !== ExamStatus::Draft ? $exam : null;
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

        // Sudah mengerjakan ujian pertama dan diizinkan remedial: sesi remedial (DECISIONS #41).
        $attempt = $this->remedialAvailable($exam, $student) ? ExamSession::ATTEMPT_REMEDIAL : ExamSession::ATTEMPT_MAIN;

        $rawToken = bin2hex(random_bytes(32));

        $session = new ExamSession([
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
        ]);
        $session->exam()->associate($exam);
        $session->student()->associate($student);
        $session->attempt = $attempt;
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

    /** Sesi siswa yang sedang berlaku di ujian ini: remedial kalau ada, selain itu ujian pertama. */
    public function currentSession(Exam $exam, Student $student): ?ExamSession
    {
        return $exam->sessions()->where('student_id', $student->id)->orderByDesc('attempt')->first();
    }

    /**
     * Siswa boleh membuat sesi remedial: ujian pertamanya sudah dikumpulkan, pengajar mengizinkan
     * remedial saat membuka ulang ujian, dan sesi remedial belum ada (DECISIONS #41).
     */
    public function remedialAvailable(Exam $exam, Student $student): bool
    {
        $current = $this->currentSession($exam, $student);

        return $current !== null
            && $current->attempt === ExamSession::ATTEMPT_MAIN
            && $current->remedial_allowed_at !== null
            && $current->status->isFinished();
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

            Audit::log('exam.started', $exam);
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

        $old = $session->extra_minutes;
        $session->extra_minutes += $minutes;
        $session->deadline_at = $this->clock->deadlineFor($session->exam, $session->extra_minutes);
        $session->save();

        // Tambahan waktu saat terkunci tercatat di kunci itu (log G-09: "Dibuka oleh … · +5 menit").
        if ($session->status === SessionStatus::Locked && ($lock = $session->openLock())) {
            $lock->extra_minutes_granted = ($lock->extra_minutes_granted ?? 0) + $minutes;
            $lock->save();
        }

        Audit::log('session.extra_minutes', $session, ['old' => $old, 'new' => $session->extra_minutes]);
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

            Audit::log('exam.closed', $exam);
        });
    }

    /** "Buka lobi" (G-06): hanya kalau cek kelengkapan lolos. */
    public function openLobby(Exam $exam): void
    {
        if ($exam->status !== ExamStatus::Draft) {
            throw new InvalidArgumentException('Lobi hanya bisa dibuka dari status Draf.');
        }
        if ($problems = $this->readiness->problems($exam)) {
            throw new InvalidArgumentException('Ujian belum lengkap: '.implode('; ', $problems));
        }

        $exam->status = ExamStatus::Ready;
        $exam->entry_open = true;
        $exam->save();
        Audit::log('exam.lobby_opened', $exam);
    }

    /** "Kembalikan ke Draf" dari lobi. Siswa yang sudah di lobi tetap menunggu. */
    public function backToDraft(Exam $exam): void
    {
        if ($exam->status !== ExamStatus::Ready) {
            throw new InvalidArgumentException('Hanya ujian berstatus Siap yang bisa dikembalikan ke Draf.');
        }
        if ($exam->isReopenedLobby()) {
            throw new InvalidArgumentException('Ujian yang sudah pernah dimulai tidak bisa kembali ke Draf.');
        }

        $exam->status = ExamStatus::Draft;
        $exam->save();
        Audit::log('exam.back_to_draft', $exam);
    }

    public function setEntryOpen(Exam $exam, bool $open): void
    {
        $exam->entry_open = $open;
        $exam->save();
        Audit::log($open ? 'exam.entry_opened' : 'exam.entry_closed', $exam);
    }

    /** Kode baru (mis. kode lama tersebar ke luar ruangan). */
    public function regenerateAccessToken(Exam $exam): string
    {
        $exam->access_token = Exam::generateAccessToken();
        $exam->save();
        Audit::log('exam.token_regenerated', $exam);

        return $exam->access_token;
    }

    /** "Paksa kumpul" satu siswa (G-09). */
    public function forceSubmit(ExamSession $session): void
    {
        if (! in_array($session->status, [SessionStatus::Active, SessionStatus::Locked], true)) {
            throw new InvalidArgumentException('Sesi ini tidak sedang berjalan.');
        }

        $this->submit($session, SubmitType::Forced);
        Audit::log('session.force_submitted', $session);
    }

    /**
     * "Reset sesi": siswa bisa memilih namanya lagi (mis. HP mati, ganti perangkat).
     * Jawaban ikut terhapus, jadi hanya untuk sesi yang belum dikumpulkan; tercatat di audit.
     */
    public function resetSession(ExamSession $session, string $reason): void
    {
        if ($session->status->isFinished()) {
            throw new InvalidArgumentException('Sesi yang sudah dikumpulkan tidak bisa direset.');
        }

        DB::transaction(function () use ($session, $reason) {
            Audit::log('session.reset', $session, [
                'student_id' => $session->student_id,
                'status' => $session->status->value,
                'answers' => $session->answers()->count(),
            ], $reason);
            $session->answers()->delete();
            $session->delete();
        });
    }

    public function archive(Exam $exam): void
    {
        if ($exam->status !== ExamStatus::Closed) {
            throw new InvalidArgumentException('Hanya ujian yang sudah ditutup yang bisa diarsipkan.');
        }

        $exam->status = ExamStatus::Archived;
        $exam->save();
        Audit::log('exam.archived', $exam);
    }

    /** "Duplikat": ujian baru berstatus Draf dengan setelan dan soal yang sama. */
    public function duplicate(Exam $exam, User $author): Exam
    {
        // Salin dari baris DB yang bersih: model dari tabel G-01 membawa atribut agregat
        // (mis. sessions_count dari withCount) yang ikut tersalin oleh replicate() dan
        // membuat INSERT gagal karena kolomnya tidak ada.
        $exam = $exam->newQuery()->findOrFail($exam->getKey());

        return DB::transaction(function () use ($exam, $author) {
            $copy = $exam->replicate([
                'access_token', 'status', 'entry_open', 'started_at', 'closed_at', 'results_released_at',
            ]);
            $copy->title = $exam->title.' (salinan)';
            $copy->created_by = $author->id;
            $copy->status = ExamStatus::Draft;
            $copy->entry_open = true;
            $copy->access_token = Exam::generateAccessToken();
            $copy->save();

            foreach ($exam->questions()->with('options')->get() as $q) {
                $newQ = $q->replicate(['exam_id', 'approved_by', 'approved_at']);
                $newQ->exam()->associate($copy);
                $newQ->created_by = $author->id;
                $newQ->save();
                foreach ($q->options as $o) {
                    $newO = $o->replicate(['question_id']);
                    $newO->question()->associate($newQ);
                    $newO->save();
                }
            }

            Audit::log('exam.duplicated', $copy, ['from_exam_id' => $exam->id]);

            return $copy;
        });
    }

    /**
     * Urutan soal/opsi per siswa (GUIDE §7). Blok info tetap di posisinya;
     * opsi benar/salah tidak diacak.
     *
     * @return array{questions: list<int>, options: array<int, list<int>>} options: id soal => id opsi
     */
    public function buildLayout(Exam $exam): array
    {
        $questions = $exam->questions()->with('options')->get()->values();

        $order = $questions->all();
        // CSPRNG (Random\Engine\Secure), bukan shuffle(): urutan soal dan opsi siswa lain tidak
        // boleh bisa ditebak dari state Mersenne Twister global.
        $random = new Randomizer;

        if ($exam->shuffle_questions) {
            $slots = [];
            $movable = [];
            foreach ($order as $i => $q) {
                if ($q->type !== QuestionType::Info) {
                    $slots[] = $i;
                    $movable[] = $q;
                }
            }
            $movable = $random->shuffleArray($movable);
            foreach ($slots as $n => $i) {
                $order[$i] = $movable[$n];
            }
        }

        $options = [];
        foreach ($questions as $q) {
            if ($q->type === QuestionType::Info) {
                continue;
            }
            $ids = $q->options->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            if ($exam->shuffle_options && $q->type === QuestionType::Mcq) {
                $ids = $random->shuffleArray($ids);
            }
            $options[(string) $q->id] = $ids;
        }

        return [
            'questions' => array_values(array_map(fn (Question $q) => (int) $q->id, $order)),
            'options' => $options,
        ];
    }
}
