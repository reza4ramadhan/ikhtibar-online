<?php

namespace App\Http\Middleware;

use App\Models\ExamSession;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Otorisasi siswa tanpa akun: sesi di URL hanya bisa diakses perangkat yang
 * memegang token sesi itu (SECURITY §4–§5). Fase 2 mengganti 403 untuk token
 * yang berbeda menjadi kunci `second_device`.
 */
class EnsureExamDevice
{
    public function __construct(private readonly ExamLifecycle $lifecycle) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var ExamSession $session */
        $session = $request->route('examSession');

        if (ExamDeviceCookie::tokenFor($request, $session) === null) {
            Log::warning('exam.device_mismatch', ['exam_session_id' => $session->id, 'ip' => $request->ip()]);
            abort(403, 'Sesi ujian ini tidak terdaftar di perangkat Anda.');
        }

        // Kumpul otomatis secara lazy (GUIDE §5 aturan 10).
        $session->setRelation('exam', $session->exam);
        $this->lifecycle->expireIfOverdue($session);

        return $next($request);
    }
}
