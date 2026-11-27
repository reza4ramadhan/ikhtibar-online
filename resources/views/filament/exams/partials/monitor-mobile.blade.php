{{--
  G-08 di HP (< 768px). Desktop memakai tabel di monitor.blade.php dan tidak berubah.
  Atas: "Perlu tindakan" (terkunci / minta pindah perangkat) dengan jenis kejadian, pesan siswa,
  dan tombol Buka kunci besar. Bawah: siswa lain, ketuk untuk membuka panel detail.
--}}
@php
    $needs = $rows->where('needs_action', true);
    $others = $rows->where('needs_action', false);
@endphp
<div class="md:hidden ik-mlist">
    @if ($needs->isNotEmpty())
        <div class="ik-eyebrow ik-mlist-heading ik-mlist-heading-alert">Perlu tindakan ({{ $needs->count() }})</div>
        @foreach ($needs as $row)
            <article class="ik-mcard ik-mcard-alert" wire:key="m-act-{{ $row['session_id'] }}">
                <div class="ik-mcard-head">
                    <button type="button" class="ik-name-link ik-mcard-name" wire:click="selectSession({{ $row['session_id'] }})">
                        <strong>{{ $row['name'] }}</strong>
                        <span class="ik-muted">No. {{ $row['roll'] }}</span>
                    </button>
                    <span class="ik-pill ik-pill-bad">{{ $row['request_id'] ? 'Pindah perangkat' : $row['status_label'] }}</span>
                </div>

                @if ($row['request_id'])
                    <div class="ik-mcard-reason">Perangkat lain memilih nama ini dan menunggu izin.</div>
                    <div class="ik-mcard-note-empty">Pastikan siswanya benar sebelum mengizinkan.</div>
                @else
                    <div class="ik-mcard-reason">Keluar karena: <strong>{{ $row['lock_reason'] ?? 'terkunci' }}</strong></div>
                    @if (filled($row['lock_note']))
                        <blockquote class="ik-mcard-note">“{{ $row['lock_note'] }}”</blockquote>
                    @else
                        <div class="ik-mcard-note-empty">Siswa belum menulis alasan.</div>
                    @endif
                @endif

                <div class="ik-mcard-meta">
                    @if ($row['remaining'] !== null)
                        Sisa <span class="tabular-nums" wire:key="mcd-{{ $row['session_id'] }}-{{ $row['remaining'] }}" x-data="ikCountdown({{ (int) $row['remaining'] }})" x-text="text">{{ sprintf('%02d:%02d', intdiv($row['remaining'], 60), $row['remaining'] % 60) }}</span>@if ($row['extra_minutes']) (+{{ $row['extra_minutes'] }})@endif ·
                    @endif
                    {{ $row['answered'] ?? 0 }}/{{ $scoredCount }} dijawab · {{ $row['lock_count'] }}× terkunci
                </div>

                <div class="ik-mcard-actions">
                    @if ($row['request_id'])
                        {{ ($this->approveDeviceAction)(['request' => $row['request_id']]) }}
                        {{ ($this->rejectDeviceAction)(['request' => $row['request_id']]) }}
                    @else
                        {{ ($this->unlockAction)(['session' => $row['session_id']]) }}
                        {{ ($this->addTimeAction)(['session' => $row['session_id']]) }}
                    @endif
                </div>
            </article>
        @endforeach
    @endif

    <div class="ik-eyebrow ik-mlist-heading">{{ $needs->isNotEmpty() ? 'Siswa lain' : 'Siswa' }}</div>
    <ul class="ik-mrows">
        @foreach ($others as $row)
            <li wire:key="m-row-{{ $row['roll'] }}-{{ $row['session_id'] }}" @class(['ik-mrow', 'ik-row-selected' => $detail && $row['session_id'] && $detail['session']->id === $row['session_id']])>
                @if ($row['session_id'])
                    <button type="button" class="ik-mrow-btn" wire:click="selectSession({{ $row['session_id'] }})" aria-label="Detail {{ $row['name'] }}">
                @else
                    <div class="ik-mrow-btn">
                @endif
                    <span class="ik-mrow-no">{{ $row['roll'] }}</span>
                    <span class="ik-mrow-main">
                        <strong>{{ $row['name'] }}</strong>
                        <span class="ik-mrow-sub">
                            @if (! $row['session_id'])
                                Belum masuk
                            @elseif ($isLobby)
                                {{ $row['joined_at'] ? 'masuk '.$row['joined_at'] : '—' }}
                            @else
                                {{ $row['answered'] ?? 0 }}/{{ $scoredCount }} dijawab
                                @if ($row['remaining'] !== null)
                                    · sisa <span class="tabular-nums" wire:key="mrcd-{{ $row['session_id'] }}-{{ $row['remaining'] }}" x-data="ikCountdown({{ (int) $row['remaining'] }})" x-text="text">{{ sprintf('%02d:%02d', intdiv($row['remaining'], 60), $row['remaining'] % 60) }}</span>
                                @endif
                                @if ($row['lock_count'])
                                    · {{ $row['lock_count'] }}× terkunci
                                @endif
                            @endif
                        </span>
                    </span>
                    @if ($row['session_id'])
                        <span class="ik-pill {{ $pill($row) }}">{{ $row['status_label'] }}</span>
                        <span class="ik-mrow-chev" aria-hidden="true">›</span>
                    @endif
                @if ($row['session_id'])
                    </button>
                @else
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
    @unless ($isLobby)
        <div class="text-[12px] ik-muted">Ketuk nama untuk detail: log kejadian, +10 menit, Paksa kumpul, Reset sesi.</div>
    @endunless
</div>
