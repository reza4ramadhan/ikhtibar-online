<?php

namespace App\Filament\Concerns;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Rate limit halaman monitoring (SECURITY §9: 30/menit per user). Halaman ini memakai polling
 * Livewire (/livewire/update) yang dipakai bersama semua halaman panel, jadi batasnya dipasang
 * di komponen, bukan di rute. Polling 5 detik = 12 request/menit per tab.
 */
trait ThrottlesMonitoring
{
    public function hydrateThrottlesMonitoring(): void
    {
        $key = 'monitor:'.auth()->id().':'.static::class;
        abort_if(RateLimiter::tooManyAttempts($key, $this->monitoringRateLimit()), 429, 'Terlalu banyak permintaan. Tunggu sebentar.');
        RateLimiter::hit($key, 60);
    }

    /** Request per menit per user per halaman. */
    protected function monitoringRateLimit(): int
    {
        return 30;
    }
}
