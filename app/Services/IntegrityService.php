<?php

namespace App\Services;

use App\Enums\DeviceRequestStatus;
use App\Enums\LockReason;
use App\Enums\SessionStatus;
use App\Models\DeviceRequest;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\LockEvent;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Fase 2 (GUIDE §5–§6, SECURITY §5): kunci layar, buka kunci, dan pindah perangkat.
 * Server adalah sumber kebenaran; browser hanya melapor pemicu.
 */
class IntegrityService
{
    public function __construct(private readonly ExamLifecycle $lifecycle) {}

    /**
     * Kunci sesi. Idempoten: sesi yang sudah terkunci/selesai tidak berubah.
     *
     * @param  array<string, mixed>  $clientMeta
     */
    public function lock(ExamSession $session, LockReason $reason, array $clientMeta = []): ?LockEvent
    {
        return DB::transaction(function () use ($session, $reason, $clientMeta) {
            $session = ExamSession::query()->lockForUpdate()->with('exam')->findOrFail($session->id);
            if ($this->lifecycle->expireIfOverdue($session) || $session->status !== SessionStatus::Active) {
                return null;
            }
            if (! $session->exam->lock_enabled && in_array($reason->value, LockReason::clientReasons(), true)) {
                return null;
            }

            $now = CarbonImmutable::now();
            $event = new LockEvent;
            $event->exam_session_id = $session->id;
            $event->reason = $reason;
            $event->locked_at = $now;
            $event->client_meta = $this->cleanMeta($clientMeta) ?: null;
            $event->save();

            $session->status = SessionStatus::Locked;
            $session->locked_at = $now;
            $session->lock_count++;
            $session->save();

            Log::info('exam.locked', ['exam_session_id' => $session->id, 'reason' => $reason->value]);

            return $event;
        });
    }

    /** S-05 "Minta dibuka": alasan siswa untuk kunci yang sedang aktif. */
    public function submitNote(ExamSession $session, string $note): void
    {
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw new InvalidArgumentException('Alasan minimal 5 karakter.');
        }
        $event = $session->openLock() ?? throw new InvalidArgumentException('Ujian tidak sedang terkunci.');
        $event->student_note = mb_substr($note, 0, 500);
        $event->student_note_at = CarbonImmutable::now();
        $event->save();
    }

    /** "Buka kunci" oleh pengawas (G-08/G-09). Waktu tetap berjalan selama terkunci (DECISIONS #7). */
    public function unlock(ExamSession $session, User $by, ?string $note = null): void
    {
        // Di luar transaksi: kumpul otomatis harus tetap tersimpan walau buka kunci ditolak.
        $fresh = ExamSession::query()->with('exam')->findOrFail($session->id);
        if ($this->lifecycle->expireIfOverdue($fresh)) {
            throw new InvalidArgumentException('Waktu siswa ini sudah habis; jawabannya sudah dikumpulkan otomatis.');
        }

        DB::transaction(function () use ($session, $by, $note) {
            $session = ExamSession::query()->lockForUpdate()->with('exam')->findOrFail($session->id);
            if ($session->status !== SessionStatus::Locked) {
                throw new InvalidArgumentException('Sesi ini tidak sedang terkunci.');
            }

            $now = CarbonImmutable::now();
            foreach ($session->lockEvents()->whereNull('unlocked_at')->get() as $event) {
                $event->unlocked_by = $by->id;
                $event->unlocked_at = $now;
                $event->note = $note !== null ? mb_substr(trim($note), 0, 500) : $event->note;
                $event->save();
            }

            $session->status = SessionStatus::Active;
            $session->locked_at = null;
            $session->save();

            Audit::log('session.unlocked', $session, [], $note);
        });
    }

    /** "Buka semua yang terkunci (n)" (G-08). Mengembalikan jumlah yang dibuka. */
    public function unlockAll(Exam $exam, User $by): int
    {
        $count = 0;
        foreach ($exam->sessions()->where('status', SessionStatus::Locked)->get() as $session) {
            try {
                $this->unlock($session, $by, 'Buka semua');
                $count++;
            } catch (InvalidArgumentException) {
                // waktu habis atau sudah dibuka pengawas lain
            }
        }

        return $count;
    }

    /**
     * S-02: siswa memilih nama yang sedang dipakai. Membuat permintaan untuk pengawas dan,
     * kalau sesi sedang berjalan, mengunci sesi dengan alasan `second_device` (GUIDE §5 aturan 5).
     *
     * @return array{0: DeviceRequest, 1: string} permintaan + token mentah perangkat baru
     */
    public function requestDevice(ExamSession $session, ?string $ip, ?string $userAgent): array
    {
        if ($session->status->isFinished()) {
            throw new InvalidArgumentException('Nama ini sudah mengumpulkan jawaban.');
        }

        return DB::transaction(function () use ($session, $ip, $userAgent) {
            // Permintaan lama yang belum diputuskan digantikan yang baru.
            $session->deviceRequests()->where('status', DeviceRequestStatus::Pending)
                ->update(['status' => DeviceRequestStatus::Rejected, 'decided_at' => CarbonImmutable::now()]);

            $raw = bin2hex(random_bytes(32));
            $request = new DeviceRequest;
            $request->exam_session_id = $session->id;
            $request->device_token_hash = hash('sha256', $raw);
            $request->status = DeviceRequestStatus::Pending;
            $request->ip_address = $ip;
            $request->user_agent = $userAgent !== null ? mb_substr($userAgent, 0, 255) : null;

            $lock = $session->status === SessionStatus::Active
                ? $this->lock($session, LockReason::SecondDevice, ['user_agent' => $userAgent])
                : null;
            $request->lock_event_id = $lock?->id;
            $request->save();

            Log::info('exam.device_requested', ['exam_session_id' => $session->id]);

            return [$request, $raw];
        });
    }

    /** "Izinkan": perangkat baru mengambil alih sesi; perangkat lama tidak bisa mengakses lagi. */
    public function approveDevice(DeviceRequest $request, User $by): void
    {
        DB::transaction(function () use ($request, $by) {
            $request = DeviceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== DeviceRequestStatus::Pending) {
                throw new InvalidArgumentException('Permintaan ini sudah diputuskan.');
            }
            $session = $request->session()->with('exam')->firstOrFail();

            $session->device_token_hash = $request->device_token_hash;
            $session->save();
            $this->decide($request, DeviceRequestStatus::Approved, $by);

            if ($session->status === SessionStatus::Locked && $this->onlyRequestLockOpen($session, $request)) {
                $this->unlock($session, $by, 'Pindah perangkat diizinkan');
            }
            Audit::log('session.device_approved', $session, ['device_request_id' => $request->id]);
        });
    }

    /** "Tolak": perangkat baru ditolak; kunci karena permintaan ini dilepas (pengawas sudah memeriksa). */
    public function rejectDevice(DeviceRequest $request, User $by): void
    {
        DB::transaction(function () use ($request, $by) {
            $request = DeviceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== DeviceRequestStatus::Pending) {
                throw new InvalidArgumentException('Permintaan ini sudah diputuskan.');
            }
            $session = $request->session()->with('exam')->firstOrFail();
            $this->decide($request, DeviceRequestStatus::Rejected, $by);

            if ($session->status === SessionStatus::Locked && $this->onlyRequestLockOpen($session, $request)) {
                $this->unlock($session, $by, 'Permintaan pindah perangkat ditolak');
            }
            Audit::log('session.device_rejected', $session, ['device_request_id' => $request->id]);
        });
    }

    private function decide(DeviceRequest $request, DeviceRequestStatus $status, User $by): void
    {
        $request->status = $status;
        $request->decided_by = $by->id;
        $request->decided_at = CarbonImmutable::now();
        $request->save();
    }

    /** Hanya lepas kunci kalau satu-satunya kunci terbuka adalah kunci dari permintaan ini. */
    private function onlyRequestLockOpen(ExamSession $session, DeviceRequest $request): bool
    {
        $open = $session->lockEvents()->whereNull('unlocked_at')->pluck('id')->all();

        return $request->lock_event_id !== null && $open === [$request->lock_event_id];
    }

    /**
     * Metadata ringan dari browser (GUIDE §6); dibatasi supaya tidak bisa dipakai menimbun data.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, string>
     */
    private function cleanMeta(array $meta): array
    {
        return array_filter([
            'user_agent' => isset($meta['user_agent']) ? mb_substr((string) $meta['user_agent'], 0, 255) : null,
            'client_time' => isset($meta['client_time']) ? mb_substr((string) $meta['client_time'], 0, 40) : null,
        ]);
    }
}
