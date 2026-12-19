<?php

namespace App\Services;

use App\Enums\DeviceRequestStatus;
use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use App\Models\ExamSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/** "Log kejadian" G-09: digabung dari sesi, lock_events, device_requests, dan audit log. Hanya baca. */
class SessionTimeline
{
    /** @return Collection<int, array{at: CarbonImmutable, title: string, detail: ?string, alert: bool}> */
    public function for(ExamSession $session): Collection
    {
        $items = collect();
        $add = fn (?CarbonImmutable $at, string $title, ?string $detail = null, bool $alert = false) => $at && $items->push(compact('at', 'title', 'detail', 'alert'));

        $add($session->joined_at, 'Masuk dari '.static::device($session->user_agent));
        $add($session->started_at, 'Mulai mengerjakan');

        $locks = $session->lockEvents()->with('unlocker:id,name')->get();
        foreach ($locks as $lock) {
            $add($lock->locked_at, 'Terkunci — '.$lock->reason->label(),
                $lock->student_note ? 'Alasan: “'.$lock->student_note.'”' : null, true);
            if ($lock->unlocked_at) {
                $add($lock->unlocked_at, 'Dibuka oleh '.($lock->unlocker->name ?? 'pengawas')
                    .($lock->extra_minutes_granted ? ' · +'.$lock->extra_minutes_granted.' menit' : ''));
            }
        }

        foreach ($session->deviceRequests()->with('decider:id,name')->get() as $request) {
            $add(CarbonImmutable::parse($request->created_at), 'Minta pindah perangkat ('.static::device($request->user_agent).')', null, true);
            if ($request->decided_by && $request->status !== DeviceRequestStatus::Pending) {
                $add($request->decided_at, ($request->status === DeviceRequestStatus::Approved ? 'Pindah perangkat diizinkan' : 'Pindah perangkat ditolak')
                    .' oleh '.($request->decider->name ?? 'pengawas'));
            }
        }

        // Tambah waktu di luar masa terkunci (yang di dalamnya sudah tampil di baris "Dibuka oleh …").
        $audits = Activity::query()->where('subject_type', $session->getMorphClass())->where('subject_id', $session->id)
            ->whereIn('event', ['session.extra_minutes', 'session.force_submitted'])->with('causer')->get();
        foreach ($audits as $audit) {
            $at = CarbonImmutable::parse($audit->created_at);
            $who = $audit->causer instanceof User ? $audit->causer->name : 'pengawas';
            if ($audit->event === 'session.extra_minutes') {
                $duringLock = $locks->contains(fn ($l) => $at->betweenIncluded($l->locked_at, $l->unlocked_at ?? CarbonImmutable::now()));
                if (! $duringLock) {
                    $add($at, 'Waktu ditambah +'.(($audit->properties['new'] ?? 0) - ($audit->properties['old'] ?? 0)).' menit oleh '.$who);
                }
            }
        }

        $add($session->submitted_at, match (true) {
            $session->status === SessionStatus::Expired => 'Dikumpulkan otomatis (waktu habis)',
            $session->submit_type === SubmitType::Forced => 'Dipaksa kumpul',
            default => 'Mengumpulkan jawaban',
        });

        return $items->sortBy(fn ($i) => $i['at']->getTimestamp())->values();
    }

    /** "HP (Chrome Android)" / "laptop (Firefox)" dari user agent; cukup untuk pengawas. */
    public static function device(?string $ua): string
    {
        $ua = (string) $ua;
        if ($ua === '') {
            return 'perangkat tidak dikenal';
        }
        $kind = preg_match('/Mobile|Android|iPhone|iPad/i', $ua) ? 'HP' : 'laptop';
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'browser lain',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => ' Android',
            (bool) preg_match('/iPhone|iPad/', $ua) => ' iOS',
            default => '',
        };

        return "{$kind} ({$browser}{$os})";
    }
}
