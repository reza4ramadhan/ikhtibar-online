<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Models\Exam;
use App\Support\ExamDeviceCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gambar di dalam soal (G-05 "Gambar"). Soal sebelum ujian adalah aset tingkat tinggi
 * (SECURITY §1), jadi file disimpan di disk privat dan hanya diberikan kepada:
 * - guru yang login + sudah MFA dan boleh melihat ujian itu, atau
 * - perangkat siswa yang memegang sesi AKTIF untuk ujian itu.
 * Selain itu 404 (tidak membocorkan keberadaan file).
 */
class QuestionMediaController extends Controller
{
    public function __invoke(Request $request, int $exam, string $file): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}\.(png|jpe?g|webp)$/', $file) === 1, 404);
        $model = Exam::find($exam);
        abort_if($model === null || ! $this->allowed($request, $model), 404);

        $path = "soal/{$exam}/{$file}";
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function allowed(Request $request, Exam $exam): bool
    {
        $user = $request->user();
        if ($user !== null) {
            // Akun wajib MFA harus sudah mengaturnya; akun yang MFA-nya tidak diwajibkan admin
            // (DECISIONS #24, #32) cukup aktif dan berhak melihat ujian.
            $mfaOk = ! $user->requiresMfa() || filled($user->app_authentication_secret);

            return $mfaOk && $user->is_active && Gate::forUser($user)->allows('view', $exam);
        }

        $parsed = ExamDeviceCookie::read($request, $exam->id);
        if ($parsed === null) {
            return false;
        }
        $session = $exam->sessions()->find($parsed[0]);

        return $session !== null
            && $session->hasDeviceToken($parsed[1])
            && $session->status === SessionStatus::Active;
    }
}
