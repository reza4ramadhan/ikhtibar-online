<?php

namespace App\Http\Controllers\Student;

use App\Exceptions\ExamEntryException;
use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** S-01 Masukkan kode, S-02 Pilih nama. */
class EntryController extends Controller
{
    private const SESSION_KEY = 'student_entry_exam_id';

    public function __construct(private readonly ExamLifecycle $lifecycle) {}

    public function showCode(): View
    {
        return view('student.enter');
    }

    public function submitCode(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']], [
            'code.required' => 'Masukkan kode ujian.',
        ]);

        $exam = $this->lifecycle->findByAccessToken($data['code']);
        if ($exam === null) {
            Log::info('exam.entry_rejected', ['ip' => $request->ip()]);

            return back()->withInput()->withErrors(['code' => ExamEntryException::closed()->getMessage()]);
        }

        // Perangkat ini sudah punya sesi di ujian ini (mis. tab tertutup): lanjutkan.
        if ($existing = $this->existingSession($request, $exam)) {
            return redirect()->route('student.exam', $existing);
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

        // Hanya nomor absen dan nama (SECURITY §5).
        $students = Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->active()
            ->orderBy('roll_number')
            ->get(['id', 'roll_number', 'name'])
            ->map(fn (Student $s) => [
                'id' => $s->id,
                'label' => $s->displayName(),
                'taken' => $takenIds->has($s->id),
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
