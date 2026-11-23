<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/** Header keamanan untuk semua respons web (SECURITY §10). */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Jangan membocorkan versi PHP (expose_php di hosting bersama tidak bisa dimatikan dari aplikasi).
        header_remove('X-Powered-By');
        $response->headers->remove('X-Powered-By');

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if (app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * CSP ketat untuk halaman siswa: tanpa inline script, tanpa eval (Alpine build CSP).
     * Saat `npm run dev`, server Vite lokal ikut diizinkan.
     */
    public static function studentCsp(): string
    {
        $dev = '';
        if (Vite::isRunningHot()) {
            $hot = rtrim(trim((string) file_get_contents(public_path('hot'))), '/');
            $ws = preg_replace('#^http#', 'ws', $hot);
            $dev = " {$hot} {$ws}";
        }

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self'{$dev}",
            "style-src 'self'{$dev}",
            "font-src 'self'{$dev}",
            "img-src 'self' data:",
            "connect-src 'self'{$dev}",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }
}
