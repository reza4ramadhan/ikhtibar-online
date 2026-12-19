<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit log (SECURITY §7): siapa (causer = user login), kapan, apa, nilai lama/baru,
 * alasan, dan IP. Jangan pernah memasukkan token, password, atau isi jawaban.
 */
class Audit
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public static function log(string $event, Model $subject, array $properties = [], ?string $reason = null): void
    {
        $request = app()->runningInConsole() ? null : request();

        activity('audit')
            ->performedOn($subject)
            ->event($event)
            ->withProperties(array_filter([
                ...$properties,
                'reason' => $reason,
                'ip' => $request?->ip(),
            ], fn ($v) => $v !== null))
            ->log($event);
    }
}
