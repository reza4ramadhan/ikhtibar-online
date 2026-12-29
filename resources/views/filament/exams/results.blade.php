{{-- G-10 Hasil. Tata letak dan warna mengikuti frame canvas. --}}
@php
    $tz = config('app.display_timezone');
    $fmt = fn ($n) => $this::fmt($n);
    $canEdit = $this->canEdit();
    $finished = $this->isFinished();
@endphp
<x-filament-panels::page>
    <nav class="flex flex-wrap gap-3" aria-label="Bagian hasil">
        @foreach (['rekap' => 'Rekap', 'jawaban' => 'Jawaban per siswa', 'kunci' => 'Perbaiki kunci', 'analisis' => 'Analisis butir'] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" aria-current="{{ $tab === $key ? 'page' : 'false' }}"
                    class="ik-tab">{{ $label }}</button>
        @endforeach
    </nav>

    @unless ($finished)
        <div class="ik-notice ik-inset">Ujian masih <strong>{{ $exam->status->label() }}</strong>. Skor di bawah bisa berubah sampai ujian diakhiri. Perbaikan nilai, perbaikan kunci, dan rilis hasil tersedia setelah ujian ditutup.</div>
    @endunless

    @if ($tab === 'rekap')
        <section class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px] items-start">
            <div class="ik-card">
                <div class="overflow-x-auto">
                    <table class="ik-table">
                        <thead><tr><th>No.</th><th>Nama</th><th>Skor</th><th>Mulai – selesai</th><th>Kunci</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($recap as $r)
                                <tr wire:key="r-{{ $r['student']->id }}">
                                    <td>{{ $r['roll'] }}</td>
                                    <td>
                                        @if ($r['present'] && $canEdit && $finished)
                                            <button type="button" class="font-bold text-start hover:underline" wire:click="pickForCorrection({{ $r['session']->id }})"
                                                    title="Perbaiki nilai siswa ini">{{ $r['name'] }}</button>
                                        @else
                                            <strong>{{ $r['name'] }}</strong>
                                        @endif
                                    </td>
                                    <td class="tabular-nums whitespace-nowrap">
                                        {{ $r['score'] !== null ? $fmt($r['score']).' / 100' : '—' }}@if ($r['corrected']) <span title="Ada nilai yang diperbaiki manual">✎</span>@endif
                                        @if ($r['remedial'])
                                            <div class="text-xs ik-muted">pertama {{ $fmt($r['main_score']) }} · remedial {{ $r['remedial_score'] !== null ? $fmt($r['remedial_score']) : $r['remedial']->status->label() }}</div>
                                        @elseif ($r['remedial_allowed'])
                                            <div class="text-xs ik-muted">diizinkan remedial</div>
                                        @endif
                                    </td>
                                    <td class="tabular-nums whitespace-nowrap">
                                        @if ($r['started_at'])
                                            {{ $r['started_at']->setTimezone($tz)->format('H.i') }} – {{ $r['submitted_at'] ? $r['submitted_at']->setTimezone($tz)->format('H.i') : '…' }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        @if ($r['present'])
                                            <a href="{{ \App\Filament\Resources\Exams\ExamResource::getUrl('student', ['record' => $exam, 'session' => $r['session']->id]) }}"
                                               class="font-bold" title="Lihat log dan alasan">{{ $r['lock_count'] }}</a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>{{ $r['status'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="text-xs ik-muted">✎ = ada nilai yang diperbaiki manual. Skor siswa remedial = nilai akhir: nilai remedial paling tinggi {{ $fmt(\App\Services\ScoringService::REMEDIAL_MAX_SCORE) }}, tidak pernah lebih rendah dari nilai ujian pertama. Urut nomor absen. Klik jumlah kunci untuk melihat log dan alasan; klik nama siswa untuk memperbaiki nilainya.</div>
            </div>

            <div class="flex flex-col gap-6">
                @if ($canEdit && $finished)
                    <form class="ik-card" wire:submit="saveCorrection">
                        <h2>Perbaiki nilai</h2>
                        <label class="ik-label">Siswa
                            <select class="ik-field" wire:model.live="corrSessionId">
                                <option value="">Pilih siswa…</option>
                                @foreach ($attempts as $at)
                                    <option value="{{ $at['session']->id }}">{{ $at['row']['roll'] }} – {{ $at['row']['name'] }}{{ $at['remedial'] ? ' (remedial)' : '' }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="ik-label">Soal
                            <select class="ik-field" wire:model.live="corrQuestionId" @disabled(! $corrSession)>
                                <option value="">Pilih soal…</option>
                                @foreach ($questions as $n => $q)
                                    <option value="{{ $q->id }}">Soal {{ $n + 1 }} · {{ \App\Support\QuestionHtml::snippet($q->body, 40) }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if ($corrSession && $corrQuestion)
                            <div class="text-sm flex flex-col gap-1">
                                <span>Jawaban: <strong>{{ $query->optionLabel($corrQuestion, $corrAnswer?->question_option_id) ?? 'tidak dijawab' }}</strong></span>
                                <span>Kunci: <strong>{{ $query->optionLabel($corrQuestion, $corrQuestion->correctOption()?->id) }}</strong></span>
                                <span>Poin sekarang: <strong>{{ $fmt($corrAnswer?->points_awarded !== null ? (float) $corrAnswer->points_awarded : 0) }} / {{ $fmt((float) $corrQuestion->points) }}</strong>@if ($corrAnswer?->graded_by) · sudah diperbaiki manual @endif</span>
                            </div>
                        @endif
                        <label class="ik-label">Poin baru
                            <input type="number" class="ik-field" style="width: 90px" min="0" step="0.5" wire:model="corrPoints"
                                   @if ($corrQuestion) max="{{ (float) $corrQuestion->points }}" @endif>
                        </label>
                        @error('corrPoints')<span class="text-sm ik-error-text">{{ $message }}</span>@enderror
                        <label class="ik-label">Catatan (wajib)
                            <textarea class="ik-field" rows="3" maxlength="500" wire:model="corrNote" placeholder="Mis. jawaban B juga dapat dibenarkan menurut…"></textarea>
                        </label>
                        @error('corrNote')<span class="text-sm ik-error-text">{{ $message }}</span>@enderror
                        <div class="flex justify-end"><button type="submit" class="ik-btn ik-btn-sage">Simpan perbaikan nilai</button></div>
                    </form>
                @endif

                <div class="ik-card ik-stack">
                    <h2>Ekspor &amp; rilis</h2>
                    <div class="flex flex-col gap-2.5">
                        {{ $this->exportAction }}
                        {{ $this->printAction }}
                    </div>
                    <div class="ik-notice ik-inset text-[13px] ik-muted">
                        @if ($exam->results_released_at)
                            Hasil sudah dirilis {{ $exam->results_released_at->setTimezone($tz)->format('d/m/Y H.i') }}.
                        @endif
                        Rilis hasil ke siswa sesuai setelan:
                        <strong style="color: var(--ik-ink)">{{ $exam->result_visibility === \App\Enums\ResultVisibility::Score ? 'skor saja' : 'tidak ditampilkan' }}</strong>.
                    </div>
                    {{ $this->releaseAction }}
                    {{ $this->archiveAction }}
                </div>
            </div>
        </section>
    @elseif ($tab === 'jawaban')
        <section class="grid gap-6 lg:grid-cols-[280px_minmax(0,1fr)] items-start">
            <div class="ik-card">
                <h2>Siswa</h2>
                @foreach ($attempts as $at)
                    <button type="button" class="ik-list-btn" wire:key="v-{{ $at['session']->id }}" wire:click="$set('viewSessionId', {{ $at['session']->id }})"
                            aria-current="{{ $viewSessionId === $at['session']->id ? 'true' : 'false' }}">
                        <span>{{ $at['row']['roll'] }} – {{ $at['row']['name'] }}{{ $at['remedial'] ? ' · remedial' : '' }}</span>
                        <span class="ik-pill ik-pill-info tabular-nums">{{ $fmt($at['score']) }}</span>
                    </button>
                @endforeach
            </div>
            <div class="ik-card">
                @if ($viewAttempt ?? null)
                    @php($viewRow = $viewAttempt['row'])
                    <h2>{{ $viewRow['roll'] }} – {{ $viewRow['name'] }}{{ $viewAttempt['remedial'] ? ' · remedial' : '' }} · {{ $fmt($viewAttempt['score']) }} / 100</h2>
                    @if ($viewRow['remedial'])
                        <div class="text-[13px] ik-muted">Nilai akhir {{ $fmt($viewRow['score']) }} (ujian pertama {{ $fmt($viewRow['main_score']) }}, remedial {{ $fmt($viewRow['remedial_score']) }}).</div>
                    @endif
                    <div class="overflow-x-auto">
                        <table class="ik-table">
                            <thead><tr><th>No.</th><th>Soal</th><th>Jawaban</th><th>Kunci</th><th>Poin</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($questions as $n => $q)
                                    @php($a = $viewAnswers->get($q->id))
                                    <tr wire:key="va-{{ $q->id }}">
                                        <td>{{ $n + 1 }}</td>
                                        <td class="max-w-[280px]" dir="ltr">{{ \App\Support\QuestionHtml::snippet($q->body, 70) }}</td>
                                        <td>
                                            <span @class(['ik-pill', 'ik-pill-ok' => $a?->is_correct, 'ik-pill-bad' => $a && ! $a->is_correct, 'ik-pill-info' => ! $a])>
                                                {{ $query->optionLabel($q, $a?->question_option_id) ?? 'Tidak dijawab' }}
                                            </span>
                                        </td>
                                        <td>{{ $query->optionLabel($q, $q->correctOption()?->id) }}</td>
                                        <td class="tabular-nums whitespace-nowrap">{{ $fmt($a?->points_awarded !== null ? (float) $a->points_awarded : 0) }} / {{ $fmt((float) $q->points) }}@if ($a?->graded_by) ✎@endif</td>
                                        <td>
                                            @if ($canEdit && $finished)
                                                <button type="button" class="ik-btn" wire:click="pickForCorrection({{ $viewAttempt['session']->id }}, {{ $q->id }})">Perbaiki</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="ik-muted">Belum ada siswa yang mengikuti ujian ini.</p>
                @endif
            </div>
        </section>
    @elseif ($tab === 'analisis')
        {{-- Analisis butir soal (Fase 4, DECISIONS #20). Prototype belum punya frame; memakai komponen G-10. --}}
        @php($items = collect($analysis['items']))
        @php($reliability = $analysis['reliability'])
        @if ($analysis['participants'] === 0)
            <div class="ik-notice ik-inset">Belum ada siswa yang mengumpulkan. Analisis butir muncul setelah ada jawaban yang dikumpulkan.</div>
        @else
            <section class="grid gap-6 xl:grid-cols-2 items-start">
                    <div class="ik-card">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2>Ringkasan</h2>
                            {{ $this->printAnalysisAction }}
                        </div>
                        <div class="grid grid-cols-2 gap-3 text-sm">
                            <span class="ik-muted">Peserta</span><strong class="tabular-nums">{{ $analysis['participants'] }}</strong>
                            <span class="ik-muted">Reliabilitas (KR-20)</span>
                            <strong class="tabular-nums">
                                {{ $this::dec($reliability) }}
                                @if ($reliability !== null)
                                    <span @class(['ik-pill', 'ik-pill-ok' => $reliability >= 0.70, 'ik-pill-info' => $reliability >= 0.50 && $reliability < 0.70, 'ik-pill-bad' => $reliability < 0.50])>{{ $reliability >= 0.70 ? 'Baik' : ($reliability >= 0.50 ? 'Cukup' : 'Rendah') }}</span>
                                @endif
                            </strong>
                            <span class="ik-muted">Mudah · sedang · sukar</span>
                            <strong class="tabular-nums">{{ $items->where('difficulty', 'Mudah')->count() }} · {{ $items->where('difficulty', 'Sedang')->count() }} · {{ $items->where('difficulty', 'Sukar')->count() }}</strong>
                            <span class="ik-muted">Perlu diperiksa</span>
                            <strong class="tabular-nums">{{ $items->where('advice.level', 'bad')->count() }} soal</strong>
                        </div>
                        @if ($analysis['participants'] < \App\Services\ItemAnalysis::MIN_RELIABLE_PARTICIPANTS)
                            <div class="ik-notice ik-inset text-[13px]">Peserta kurang dari {{ \App\Services\ItemAnalysis::MIN_RELIABLE_PARTICIPANTS }}, jadi angka di sini belum stabil. Pakai sebagai petunjuk, bukan keputusan.</div>
                        @endif
                    </div>
                    <div class="ik-card ik-stack text-[13px]">
                        <h2>Cara membaca</h2>
                        <p><strong>Kesulitan</strong> = persentase siswa yang menjawab benar. Di bawah 30% sukar, 30–70% sedang, di atas 70% mudah.</p>
                        <p><strong>Daya beda</strong> = selisih persentase benar antara {{ $analysis['group_size'] }} siswa berskor tertinggi dan {{ $analysis['group_size'] }} siswa berskor terendah (27%). 0,40 ke atas sangat baik, 0,30 baik, 0,20 cukup, di bawahnya perlu direvisi. Nilai negatif biasanya berarti kunci salah.</p>
                        <p><strong>Reliabilitas</strong> = seberapa konsisten soal-soal ini mengukur hal yang sama. 0,70 ke atas baik.</p>
                    </div>
            </section>

            <section>
                <div class="ik-card">
                    <h2>Analisis butir soal</h2>
                    <div class="overflow-x-auto">
                        <table class="ik-table">
                            <thead><tr><th>No.</th><th>Soal</th><th>Kesulitan</th><th>Daya beda</th><th class="whitespace-nowrap">Sebaran jawaban</th><th>Saran</th></tr></thead>
                            <tbody>
                                @foreach ($items as $item)
                                    @php($advice = $item['advice'])
                                    <tr wire:key="ia-{{ $item['question']->id }}">
                                        <td>{{ $item['number'] }}</td>
                                        <td class="min-w-[220px] max-w-[320px]" dir="ltr">{{ \App\Support\QuestionHtml::snippet($item['question']->body, 80) }}</td>
                                        <td class="whitespace-nowrap">
                                            <span class="tabular-nums">{{ $this::pct($item['p']) }}</span>
                                            <span class="ik-pill ik-pill-info">{{ $item['difficulty'] }}</span>
                                        </td>
                                        <td class="whitespace-nowrap">
                                            <span class="tabular-nums">{{ $this::dec($item['d']) }}</span>
                                            @if ($item['discrimination'])
                                                <span @class(['ik-pill', 'ik-pill-ok' => $item['d'] >= 0.30, 'ik-pill-info' => $item['d'] >= 0.20 && $item['d'] < 0.30, 'ik-pill-bad' => $item['d'] < 0.20])>{{ $item['discrimination'] }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="flex flex-wrap gap-1.5">
                                                @foreach ($item['options'] as $o)
                                                    <span @class(['ik-pill tabular-nums', 'ik-pill-ok' => $o['is_key'], 'ik-pill-info' => ! $o['is_key'], 'opacity-60' => $o['functioning'] === false])
                                                          title="{{ $o['body'] }}{{ $o['is_key'] ? ' (kunci)' : '' }}{{ $o['functioning'] === false ? ' — pengecoh jarang dipilih' : '' }}">{{ $o['label'] }} · {{ $o['count'] }}</span>
                                                @endforeach
                                                @if ($item['blank'] > 0)
                                                    <span class="ik-pill ik-pill-info tabular-nums" title="Tidak dijawab">Kosong · {{ $item['blank'] }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="min-w-[180px]">
                                            @if ($advice)
                                                <span @class(['text-[13px]', 'ik-error-text font-semibold' => $advice['level'] === 'bad', 'ik-muted' => $advice['level'] === 'ok'])>{{ $advice['text'] }}</span>
                                                @if ($advice['check_key'] && $canEdit && $finished)
                                                    <div class="pt-2"><button type="button" class="ik-btn whitespace-nowrap" wire:click="openKey({{ $item['question']->id }})">Ubah kunci</button></div>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="text-xs ik-muted">Hijau = kunci. Pil pudar = pengecoh yang dipilih kurang dari 5% peserta. Tidak dijawab dihitung salah.</div>
                </div>

            </section>
        @endif
    @else
        <section class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px] items-start">
            <div class="ik-card">
                <h2>Kunci jawaban</h2>
                <div class="text-[13px] ik-muted">Persentase = siswa yang menjawab benar. Persentase rendah bisa berarti kunci salah.</div>
                <div class="overflow-x-auto">
                    <table class="ik-table">
                        <thead><tr><th>No.</th><th>Soal</th><th>Kunci sekarang</th><th>Benar</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($questions as $n => $q)
                                <tr wire:key="k-{{ $q->id }}">
                                    <td>{{ $n + 1 }}</td>
                                    <td class="max-w-[280px]" dir="ltr">{{ \App\Support\QuestionHtml::snippet($q->body, 70) }}</td>
                                    <td>{{ $query->optionLabel($q, $q->correctOption()?->id) }}</td>
                                    <td>
                                        @php($rate = $correctRates[$q->id] ?? null)
                                        <span @class(['ik-pill', 'ik-pill-bad' => $rate !== null && $rate < 40, 'ik-pill-ok' => $rate !== null && $rate >= 40, 'ik-pill-info' => $rate === null])>{{ $rate === null ? '—' : $rate.'%' }}</span>
                                    </td>
                                    <td>
                                        @if ($canEdit && $finished)
                                            <button type="button" class="ik-btn whitespace-nowrap" wire:click="pickKeyQuestion({{ $q->id }})">Ubah kunci</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            @if ($keyQuestion && $canEdit && $finished)
                <form class="ik-card" wire:submit="saveKey">
                    <h2>Perbaiki kunci · Soal {{ $questions->search(fn ($q) => $q->id === $keyQuestion->id) + 1 }}</h2>
                    <div class="text-sm ik-rich-view">{!! \App\Support\QuestionHtml::sanitize($keyQuestion->body) !!}</div>
                    <div class="text-xs font-semibold ik-muted">Klik lingkaran untuk memilih kunci yang benar</div>
                    @foreach ($keyQuestion->options as $i => $option)
                        @php($isKey = $keyOptionId === $option->id)
                        <div @class(['ik-option-row', 'ik-raised-sm' => ! $isKey, 'ik-is-key' => $isKey]) wire:key="ko-{{ $option->id }}">
                            <button type="button" class="ik-key" aria-pressed="{{ $isKey ? 'true' : 'false' }}" aria-label="Jadikan kunci"
                                    wire:click="chooseKeyOption({{ $option->id }})"></button>
                            <span @class(['flex-1 text-[15px]', 'font-bold' => $isKey]) dir="auto">{{ $query->optionLabel($keyQuestion, $option->id) }}</span>
                        </div>
                    @endforeach
                    <label class="ik-label">Catatan (wajib)
                        <textarea class="ik-field" rows="3" maxlength="500" wire:model="keyNote"></textarea>
                    </label>
                    @error('keyNote')<span class="text-sm ik-error-text">{{ $message }}</span>@enderror
                    <div class="ik-notice ik-inset text-[13px]">Semua siswa dinilai ulang. Nilai yang sudah diperbaiki manual tetap dipertahankan. Tercatat di audit log.</div>
                    <div class="flex justify-end"><button type="submit" class="ik-btn ik-btn-sage">Simpan &amp; nilai ulang</button></div>
                </form>
            @endif
        </section>
    @endif

    <x-filament-actions::modals />
</x-filament-panels::page>
