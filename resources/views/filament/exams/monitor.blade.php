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
                Soal masih bisa diedit. Tekan <strong>Mulai ujian</strong> saat semua siap; waktu {{ $exam->duration_minutes }} menit
                berjalan serentak, siswa yang terlambat mendapat sisa waktu.
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_300px] items-start">
            <div class="flex flex-col gap-6 min-w-0">
                <div class="grid grid-cols-2 gap-6 md:grid-cols-4">
                    @foreach ($stats as $label => $value)
                        <div class="ik-card">
                            <div class="text-[15px] ik-muted">{{ $label }}</div>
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
                    @unless ($isLobby)
                        <div class="text-[13px] ik-muted">Baris yang perlu tindakan selalu di atas. Klik nama untuk melihat detail. Menu ⋯: +10 menit, Paksa kumpul, Reset sesi, Detail.</div>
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
                                    <tr wire:key="row-{{ $row['roll'] }}-{{ $row['session_id'] }}">
                                        <td>{{ $row['roll'] }}</td>
                                        <td>
                                            @if ($row['detail_url'])
                                                <a href="{{ $row['detail_url'] }}" class="ik-name-link" title="Lihat detail {{ $row['name'] }}"><strong>{{ $row['name'] }}</strong></a>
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
                                                            <x-filament::dropdown.list.item tag="a" :href="$row['detail_url']">Detail</x-filament::dropdown.list.item>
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

            <div class="ik-card ik-stack items-center text-center">
                <div class="ik-eyebrow">Kode ujian</div>
                <div class="ik-code text-5xl font-extrabold" style="letter-spacing: 8px">{{ $exam->access_token }}</div>
                {{ $this->projectorAction }}
                @if ($exam->status->acceptsEntry())
                    <div>{{ $this->regenerateTokenAction }}</div>
                @endif
            </div>
        </div>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
