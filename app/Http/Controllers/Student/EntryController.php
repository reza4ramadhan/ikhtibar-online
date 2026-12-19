<?php

namespace App\Http\Controllers\Student;

use App\Enums\DeviceRequestStatus;
use App\Enums\SessionStatus;
use App\Exceptions\ExamEntryException;
use App\Http\Controllers\Controller;
use App\Models\DeviceRequest;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Services\IntegrityService;
use App\Support\ExamDeviceCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** S-01 Masukkan kode, S-02 Pilih nama. */
class EntryController extends Controller
{
    private const SESSION_KEY = 'student_entry_exam_id';

    public function __construct(
        private readonly ExamLifecycle $lifecycle,
        private readonly IntegrityService $integrity,
    ) {}

    /** "Menunggu izin pengawas" setelah memilih nama yang sedang dipakai. */
    public function waiting(Request $request, Exam $exam): View|RedirectResponse
    {
        [$session, $deviceRequest] = $this->pendingFor($request, $exam);
        if ($session === null) {
            return redirect()->route('student.enter');
        }
        if ($session->hasDeviceToken(ExamDeviceCookie::read($request, $exam->id)[1] ?? null)) {
            return redirect()->route('student.exam', $session);
        }

        return view('student.waiting', [
            'exam' => $exam->load('cohort:id,name'),
            'student' => $session->student,
            'statusUrl' => route('student.waiting.status', $exam),
            'examUrl' => route('student.exam', $session),
            'rejected' => $deviceRequest?->status === DeviceRequestStatus::Rejected,
        ]);
    }

    /** Polling halaman menunggu: hanya {status}. */
    public function waitingStatus(Request $request, Exam $exam): JsonResponse
    {
        [$session, $deviceRequest] = $this->pendingFor($request, $exam);
        abort_if($session === null || $deviceRequest === null, 404);

        return response()->json(['status' => $deviceRequest->status->value]);
    }

    /**
     * Permintaan milik perangkat ini, dikenali dari cookie (sesi + token mentah).
     *
     * @return array{0: ExamSession|null, 1: DeviceRequest|null}
     */
    private function pendingFor(Request $request, Exam $exam): array
    {
        $parsed = ExamDeviceCookie::read($request, $exam->id);
        $session = $parsed ? $exam->sessions()->with('student:id,roll_number,name')->find($parsed[0]) : null;
        if ($session === null) {
            return [null, null];
        }
        $deviceRequest = $session->deviceRequests()->latest('id')->get()
            ->first(fn (DeviceRequest $r) => $r->hasDeviceToken($parsed[1]));

        return $deviceRequest || $session->hasDeviceToken($parsed[1]) ? [$session, $deviceRequest] : [null, null];
    }

    public function showCode(): View
    {
        return view('student.enter');
    }

    public function submitCode(Request $request): RedirectResponse
    {
        // Browser yang tidak mengirim balik cookie sesi tetap lolos CSRF (Sec-Fetch-Site: same-origin),
        // tetapi kode yang dicatat di sesi akan hilang di langkah berikutnya dan siswa kembali ke
        // halaman kosong. Token formulir yang tidak cocok dengan sesi berarti cookie sesi hilang
        // (diblokir browser, atau halaman dibiarkan terbuka melewati masa sesi): beri tahu dengan
        // jelas lewat URL, karena pesan di sesi pun tidak akan sampai (DECISIONS #28).
        if ($request->filled('_token') && ! hash_equals((string) $request->session()->token(), (string) $request->input('_token'))) {
            Log::warning('exam.entry_without_session_cookie', ['ip' => $request->ip(), 'user_agent' => $request->userAgent()]);

            return redirect()->route('student.enter', ['cek' => 'cookie']);
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:12']], [
            'code.required' => 'Masukkan kode ujian.',
        ]);

        // Perangkat ini sudah punya sesi di ujian ini (mis. tab tertutup): lanjutkan, juga setelah
        // pintu masuk ditutup atau ujian selesai, supaya siswa bisa melihat skor yang dirilis
        // (DECISIONS #37). Tanpa cookie perangkat yang cocok, kode tetap hanya berlaku saat masuk dibuka.
        // Siswa yang diizinkan remedial justru lanjut ke daftar nama untuk membuat sesi remedial (#41).
        $known = $this->lifecycle->findByAccessTokenForReturn($data['code']);
        if ($known && ($existing = $this->existingSession($request, $known))
            && ! ($known->acceptsEntry() && $this->lifecycle->remedialAvailable($known, $existing->student))) {
            return redirect()->route('student.exam', $existing);
        }

        $exam = $this->lifecycle->findByAccessToken($data['code']);
        if ($exam === null) {
            Log::info('exam.entry_rejected', ['ip' => $request->ip()]);

            return back()->withInput()->withErrors(['code' => ExamEntryException::closed()->getMessage()]);
        }

        $request->session()->put(self::SESSION_KEY, $exam->id);

        return redirect()->route('student.names');
    }

    public function showNames(Request $request): View|RedirectResponse
    {
        $exam = $this->entryExam($request);
        if ($exam === null) {
            return redirect()->route('student.enter')->withErrors(['code' => ExamEntryException::closed()->getMessage()]);
        }

        $takenIds = $exam->sessions()->pluck('student_id')->flip();
        // Diizinkan remedial dan belum punya sesi remedial: nama bisa dipilih lagi (DECISIONS #41).
        $remedialIds = $exam->sessions()->where('attempt', ExamSession::ATTEMPT_MAIN)->whereNotNull('remedial_allowed_at')
            ->whereIn('status', [SessionStatus::Submitted, SessionStatus::Expired])
            ->whereNotIn('student_id', $exam->sessions()->where('attempt', ExamSession::ATTEMPT_REMEDIAL)->select('student_id'))
            ->pluck('student_id')->flip();

        // Hanya nomor absen dan nama (SECURITY §5).
        $students = Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->active()
            ->orderBy('roll_number')
            ->get(['id', 'roll_number', 'name'])
            ->map(fn (Student $s) => [
                'id' => $s->id,
                'label' => $s->displayName(),
                'taken' => $takenIds->has($s->id) && ! $remedialIds->has($s->id),
                'remedial' => $remedialIds->has($s->id),
            ]);

        return view('student.pick-name', [
            'exam' => $exam->load('subject:id,name', 'cohort:id,name'),
            'students' => $students,
        ]);
    }

    public function pickName(Request $request): RedirectResponse
    {
        $exam = $this->entryExam($request);
        if ($exam === null) {
            return redirect()->route('student.enter')->withErrors(['code' => ExamEntryException::closed()->getMessage()]);
        }

        $data = $request->validate(['student_id' => ['required', 'integer']], [
            'student_id.required' => 'Pilih nama Anda terlebih dahulu.',
        ]);

        $student = Student::query()->where('cohort_id', $exam->cohort_id)->find($data['student_id']);

        // Nama sudah dipakai di perangkat lain: kirim permintaan izin ke pengawas (S-02, Fase 2).
        // Siswa yang diizinkan remedial tidak termasuk: ia mendapat sesi remedial baru (DECISIONS #41).
        $taken = $student ? $this->lifecycle->currentSession($exam, $student) : null;
        if ($taken !== null && ! $this->lifecycle->remedialAvailable($exam, $student)) {
            try {
                [, $token] = $this->integrity->requestDevice($taken, $request->ip(), $request->userAgent());
            } catch (\InvalidArgumentException $e) {
                return back()->withErrors(['student_id' => $e->getMessage()]);
            }
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('student.waiting', $exam)
                ->withCookie(ExamDeviceCookie::make($taken, $token));
        }

        try {
            if ($student === null) {
                throw ExamEntryException::notInCohort();
            }
            [$session, $token] = $this->lifecycle->join($exam, $student, $request->ip(), $request->userAgent());
        } catch (ExamEntryException $e) {
            return back()->withErrors(['student_id' => $e->getMessage()]);
        }

        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('student.exam', $session)
            ->withCookie(ExamDeviceCookie::make($session, $token));
    }

    private function entryExam(Request $request): ?Exam
    {
        $exam = Exam::find($request->session()->get(self::SESSION_KEY));

        return $exam?->acceptsEntry() ? $exam : null;
    }

    private function existingSession(Request $request, Exam $exam): ?ExamSession
    {
        $parsed = ExamDeviceCookie::read($request, $exam->id);
        $session = $parsed ? $exam->sessions()->find($parsed[0]) : null;

        return $session?->hasDeviceToken($parsed[1]) ? $session : null;
    }
}
