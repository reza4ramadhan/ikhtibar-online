{{-- G-09 Detail siswa, mengikuti frame canvas. --}}
@php
    $tz = config('app.display_timezone');
    $mmss = fn ($s) => intdiv($s, 60).':'.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);
    $locked = $session->status === \App\Enums\SessionStatus::Locked;
    $running = in_array($session->status, [\App\Enums\SessionStatus::Active, \App\Enums\SessionStatus::Locked], true);
@endphp
<x-filament-panels::page>
    <section wire:poll.5s class="grid gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] items-start">
        <div class="ik-card">
            <h2>Log kejadian</h2>
            <ol class="flex flex-col">
                @foreach ($timeline as $item)
                    <li class="grid grid-cols-[72px_1fr] gap-4 py-3 border-t" style="border-color: var(--ik-line)">
                        <span class="font-semibold ik-muted tabular-nums">{{ $item['at']->setTimezone($tz)->format('H.i') }}</span>
                        <span>
                            <strong>{{ $item['title'] }}</strong>
                            @if ($item['detail'])<br><span class="ik-muted">{{ $item['detail'] }}</span>@endif
                        </span>
                    </li>
                @endforeach
            </ol>
            <div class="ik-muted">Log tidak bisa diubah guru.</div>
        </div>

        <div class="ik-card">
            <div class="flex items-center justify-between gap-3 flex-wrap">
                <span @class(['ik-pill', 'ik-pill-bad' => $locked, 'ik-pill-ok' => $session->status === \App\Enums\SessionStatus::Active, 'ik-pill-info' => ! $running])>
                    {{ $locked && $lockedFor !== null ? 'Terkunci · '.$mmss($lockedFor) : $session->status->label() }}
                </span>
                <span class="text-[13px] ik-muted">{{ $session->lock_count }}× terkunci</span>
            </div>
            <div class="ik-notice ik-inset">
                <div class="text-xs font-semibold ik-muted">Progres</div>
                <div class="text-2xl font-extrabold">{{ $answered }} / {{ $scored }} dijawab</div>
                <div class="text-[13px] ik-muted">
                    @if ($remaining !== null)
                        Sisa waktu <span class="tabular-nums" wire:key="cd-{{ $session->id }}-{{ $remaining }}" x-data="ikCountdown({{ (int) $remaining }})" x-text="text">{{ sprintf('%02d:%02d', intdiv($remaining, 60), $remaining % 60) }}</span>@if ($session->extra_minutes) (termasuk +{{ $session->extra_minutes }} menit)@endif
                    @elseif ($session->submitted_at)
                        Dikumpulkan {{ $session->submitted_at->setTimezone($tz)->format('H.i') }}@if ($session->score !== null) · skor {{ \App\Filament\Resources\Exams\Pages\ExamResults::fmt((float) $session->score) }}@endif
                    @else
                        Belum mulai (di lobi)
                    @endif
                </div>
            </div>
            @if ($locked)
                <div class="ik-stack">{{ $this->unlockAction }}</div>
            @endif
            @if ($running)
                <div class="flex gap-3">{{ $this->addFiveAction }} {{ $this->addTenAction }}</div>
            @endif
            @if (! $session->status->isFinished())
                <div class="ik-eyebrow">Aksi tidak bisa dibatalkan</div>
                <div class="flex gap-3">
                    @if ($running){{ $this->forceSubmitAction }}@endif
                    {{ $this->resetSessionAction }}
                </div>
            @endif
        </div>
    </section>

    <x-filament-actions::modals />
</x-filament-panels::page>
