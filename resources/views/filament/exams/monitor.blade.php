{{-- G-08 Lobi (Siap) dan Monitoring (Dibuka), mengikuti frame canvas. --}}
@php
    $isLobby = $exam->status === \App\Enums\ExamStatus::Ready;
    $pill = fn ($row) => $row['request_id'] ? 'ik-pill-bad' : match ($row['status']) {
        \App\Enums\SessionStatus::Locked => 'ik-pill-bad',
        \App\Enums\SessionStatus::Active => 'ik-pill-ok',
        default => 'ik-pill-info',
    };
@endphp
<x-filament-panels::page>
    <div wire:poll.5s class="flex flex-col gap-6">
        @if ($isLobby)
            <div class="ik-notice ik-inset">
                Siswa yang memasukkan kode <code class="ik-code font-bold">{{ $exam->access_token }}</code> menunggu di lobi.
                @if ($exam->isReopenedLobby())
                    Ujian ini dibuka ulang: siswa yang sudah mengumpulkan tetap tercatat selesai, dan soal tetap terkunci.
                @else
                    Soal masih bisa diedit.
                @endif
                Tekan <strong>Mulai ujian</strong> saat semua siap; waktu {{ $exam->duration_minutes }} menit
                berjalan serentak, siswa yang terlambat mendapat sisa waktu.
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px] items-start">
            <div class="flex flex-col gap-6 min-w-0">
                <div class="grid grid-cols-2 gap-3 md:grid-cols-4 md:gap-6">
                    @foreach ($stats as $label => $value)
                        <div class="ik-card ik-stat">
                            <div class="text-[15px] ik-muted ik-stat-label">{{ $label }}</div>
                            <div @class([
                                'ik-stat-value',
                                'ik-stat-sage' => in_array($label, ['Mengerjakan', 'Di lobi'], true),
                                'ik-stat-alert' => $label === 'Terkunci' && $value > 0,
                            ])>{{ $value }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="ik-card">
                    <div class="flex items-center justify-between gap-3 flex-wrap">
                        <h2>Siswa</h2>
                        @if ($needsAction > 0)
                            <span class="ik-alert-chip" role="status">🔔 {{ $needsAction }} perlu tindakan</span>
                        @endif
                    </div>
                    {{-- HP (< 768px): daftar khusus; tabel di bawah hanya untuk md ke atas. --}}
                    @include('filament.exams.partials.monitor-mobile')
                    <div class="hidden md:flex md:flex-col md:gap-4">
                    @unless ($isLobby)
                        <div class="text-[13px] ik-muted">Baris yang perlu tindakan selalu di atas. Klik nama untuk melihat detail di panel kanan. Menu ⋯: +10 menit, Paksa kumpul, Reset sesi, Detail.</div>
                    @endunless
                    <div class="overflow-x-auto">
                        <table class="ik-table">
                            <thead>
                                <tr>
                                    <th>No.</th><th>Nama</th><th>Status</th>
                                    @if ($isLobby)
                                        <th>Waktu masuk</th>
                                    @else
                                        <th>Progres</th><th>Sisa waktu</th><th>Kunci</th>
                                    @endif
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr wire:key="row-{{ $row['roll'] }}-{{ $row['session_id'] }}" @class(['ik-row-selected' => $detail && $row['session_id'] && $detail['session']->id === $row['session_id']])>
                                        <td>{{ $row['roll'] }}</td>
                                        <td>
                                            @if ($row['session_id'])
                                                <button type="button" class="ik-name-link" wire:click="selectSession({{ $row['session_id'] }})"
                                                    title="Lihat detail {{ $row['name'] }}" @if ($detail && $detail['session']->id === $row['session_id']) aria-current="true" @endif><strong>{{ $row['name'] }}</strong></button>
                                            @else
                                                <strong>{{ $row['name'] }}</strong>
                                            @endif
                                        </td>
                                        <td><span class="ik-pill {{ $pill($row) }}">{{ $row['status_label'] }}</span></td>
                                        @if ($isLobby)
                                            <td>{{ $row['joined_at'] ? 'masuk '.$row['joined_at'] : '—' }}</td>
                                        @else
                                            <td>{{ $row['answered'] !== null ? $row['answered'].'/'.$scoredCount : '—' }}</td>
                                            <td class="tabular-nums whitespace-nowrap">
                                                @if ($row['remaining'] !== null)
                                                    <span wire:key="cd-{{ $row['session_id'] }}-{{ $row['remaining'] }}" x-data="ikCountdown({{ (int) $row['remaining'] }})" x-text="text">{{ sprintf('%02d:%02d', intdiv($row['remaining'], 60), $row['remaining'] % 60) }}</span>
                                                @else
                                                    —
                                                @endif
                                                @if ($row['extra_minutes'])<span class="text-xs ik-muted">(+{{ $row['extra_minutes'] }})</span>@endif
                                            </td>
                                            <td>{{ $row['session_id'] ? $row['lock_count'] : '—' }}</td>
                                        @endif
                                        <td>
                                            <div class="flex justify-end items-center gap-2">
                                                @if ($row['request_id'])
                                                    {{ ($this->approveDeviceAction)(['request' => $row['request_id']]) }}
                                                    {{ ($this->rejectDeviceAction)(['request' => $row['request_id']]) }}
                                                @elseif ($row['locked'])
                                                    {{ ($this->unlockAction)(['session' => $row['session_id']]) }}
                                                    {{ ($this->addTimeAction)(['session' => $row['session_id']]) }}
                                                @endif
                                                @if ($row['session_id'] && ! $row['request_id'])
                                                    <x-filament::dropdown placement="bottom-end">
                                                        <x-slot name="trigger">
                                                            <button type="button" class="ik-btn" aria-label="Menu {{ $row['name'] }}">⋯</button>
                                                        </x-slot>
                                                        <x-filament::dropdown.list>
                                                            @if ($row['running'])
                                                                <x-filament::dropdown.list.item wire:click="mountAction('addTen', { session: {{ $row['session_id'] }} })">+10 menit</x-filament::dropdown.list.item>
                                                                <x-filament::dropdown.list.item wire:click="mountAction('forceSubmit', { session: {{ $row['session_id'] }} })" color="danger">Paksa kumpul</x-filament::dropdown.list.item>
                                                            @endif
                                                            @if ($row['resettable'])
                                                                <x-filament::dropdown.list.item wire:click="mountAction('resetSession', { session: {{ $row['session_id'] }} })" color="danger">Reset sesi</x-filament::dropdown.list.item>
                                                            @endif
                                                            <x-filament::dropdown.list.item wire:click="selectSession({{ $row['session_id'] }})">Detail</x-filament::dropdown.list.item>
                                                        </x-filament::dropdown.list>
                                                    </x-filament::dropdown>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    </div>
                </div>
            </div>

            <div class="flex flex-col gap-6 lg:sticky lg:top-3 lg:max-h-[calc(100vh-1.5rem)] lg:overflow-y-auto lg:p-3 lg:-m-3">
            <div class="ik-card ik-stack items-center text-center">
                <div class="ik-eyebrow">Kode ujian</div>
                <div class="ik-code text-5xl font-extrabold" style="letter-spacing: 8px">{{ $exam->access_token }}</div>
                {{ $this->projectorAction }}
                @if ($exam->status->acceptsEntry())
                    <div>{{ $this->regenerateTokenAction }}</div>
                @endif
            </div>

            @if ($detail)
                @php($ds = $detail['session'])
                {{-- Detail siswa (ringkasan G-09) tanpa pindah halaman. Di layar sempit panel ada di bawah tabel, jadi digulir ke sana. --}}
                <div class="ik-card ik-stack ik-detail-panel" wire:key="detail-{{ $ds->id }}"
                    x-init="if (window.innerWidth < 1024) $el.scrollIntoView({ behavior: 'smooth', block: 'start' })">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="ik-eyebrow">Detail siswa · No. {{ $ds->student->roll_number }}</div>
                            <h2 class="ik-detail-name">{{ $ds->student->name }}</h2>
                        </div>
                        <button type="button" class="ik-btn ik-detail-close" wire:click="closeDetail" aria-label="Tutup detail"
                            x-on:click="if (window.innerWidth < 768) document.querySelector('.ik-mlist')?.scrollIntoView({ behavior: 'smooth', block: 'start' })">✕</button>
                    </div>

                    <div class="flex items-center justify-between gap-3 flex-wrap">
                        <span @class(['ik-pill', 'ik-pill-bad' => $detail['locked'] || $detail['pending_request'], 'ik-pill-ok' => $ds->status === \App\Enums\SessionStatus::Active && ! $detail['pending_request'], 'ik-pill-info' => ! $detail['running']])>
                            {{ $detail['pending_request'] ? 'Minta pindah perangkat' : ($detail['locked_for'] !== null ? 'Terkunci · '.$detail['locked_for'] : $ds->status->label()) }}
                        </span>
                        <span class="text-[13px] ik-muted">{{ $ds->lock_count }}× terkunci</span>
                    </div>

                    <div class="ik-notice ik-inset">
                        <div class="text-xs font-semibold ik-muted">Progres</div>
                        <div class="text-xl font-extrabold">{{ $detail['answered'] }} / {{ $scoredCount }} dijawab</div>
                        <div class="text-[13px] ik-muted">
                            @if ($detail['remaining'] !== null && $ds->status !== \App\Enums\SessionStatus::Waiting)
                                Sisa waktu <span class="tabular-nums" wire:key="dcd-{{ $ds->id }}-{{ $detail['remaining'] }}" x-data="ikCountdown({{ (int) $detail['remaining'] }})" x-text="text">{{ sprintf('%02d:%02d', intdiv($detail['remaining'], 60), $detail['remaining'] % 60) }}</span>@if ($ds->extra_minutes) (termasuk +{{ $ds->extra_minutes }} menit)@endif
                            @elseif ($ds->submitted_at)
                                Dikumpulkan {{ $ds->submitted_at->setTimezone(config('app.display_timezone'))->format('H.i') }}@if ($ds->score !== null) · skor {{ \App\Filament\Resources\Exams\Pages\ExamResults::fmt((float) $ds->score) }}@endif
                            @else
                                Belum mulai (di lobi)
                            @endif
                        </div>
                    </div>

                    @unless ($detail['pending_request'])
                        @if ($detail['locked'])
                            <div>{{ ($this->unlockAction)(['session' => $ds->id]) }}</div>
                        @endif
                        @if ($detail['running'])
                            <div class="flex gap-2 flex-wrap">{{ ($this->addFiveAction)(['session' => $ds->id]) }} {{ ($this->addTenAction)(['session' => $ds->id]) }}</div>
                        @endif
                        @if (! $ds->status->isFinished())
                            <div class="flex gap-2 flex-wrap">
                                @if ($detail['running']){{ ($this->forceSubmitAction)(['session' => $ds->id]) }}@endif
                                {{ ($this->resetSessionAction)(['session' => $ds->id]) }}
                            </div>
                        @endif
                    @endunless

                    <div class="ik-eyebrow">Log kejadian</div>
                    <ol class="ik-detail-log">
                        @foreach ($detail['timeline'] as $item)
                            <li>
                                <span class="font-semibold ik-muted tabular-nums">{{ $item['at']->setTimezone(config('app.display_timezone'))->format('H.i') }}</span>
                                <span>
                                    <strong>{{ $item['title'] }}</strong>
                                    @if ($item['detail'])<br><span class="ik-muted">{{ $item['detail'] }}</span>@endif
                                </span>
                            </li>
                        @endforeach
                    </ol>
                    <div class="text-[13px] ik-muted">Log tidak bisa diubah guru.</div>
                    <a href="{{ $detail['url'] }}" class="ik-link text-[13px]">Buka di halaman penuh</a>
                </div>
            @endif
            </div>
        </div>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
