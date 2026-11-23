<?php

namespace App\Support;

use App\Models\ExamSession;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cookie identitas siswa (SECURITY §5): satu cookie per ujian berisi
 * "<session_id>|<token mentah>". HttpOnly + SameSite=Strict, dienkripsi Laravel.
 */
class ExamDeviceCookie
{
    public const LIFETIME_MINUTES = 12 * 60;

    public static function name(int $examId): string
    {
        return 'ikhtibar_exam_'.$examId;
    }

    public static function make(ExamSession $session, string $rawToken): Cookie
    {
        return cookie(
            self::name($session->exam_id),
            $session->id.'|'.$rawToken,
            self::LIFETIME_MINUTES,
            '/',
            null,
            config('session.secure'),
            true,
            false,
            'strict',
        );
    }

    /** @return array{0: int, 1: string}|null */
    public static function read(Request $request, int $examId): ?array
    {
        $value = $request->cookie(self::name($examId));
        if (! is_string($value) || ! str_contains($value, '|')) {
            return null;
        }

        [$id, $token] = explode('|', $value, 2);

        return ctype_digit($id) && $token !== '' ? [(int) $id, $token] : null;
    }

    /** Token mentah yang cocok untuk sesi ini, atau null. */
    public static function tokenFor(Request $request, ExamSession $session): ?string
    {
        $parsed = self::read($request, $session->exam_id);

        return $parsed !== null && $parsed[0] === $session->id && $session->hasDeviceToken($parsed[1])
            ? $parsed[1]
            : null;
    }
}
