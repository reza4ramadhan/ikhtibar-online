{{-- G-05 Editor ujian: Soal. Gaya dari tema (ik-*). --}}
<x-filament-panels::page>
    @php($readOnly = $this->readOnly())
    @if ($readOnly)
        <div class="ik-notice ik-inset">Soal terkunci karena ujian sudah dimulai. Perbaikan kunci setelah ujian ditutup dilakukan dari halaman Hasil.</div>
    @elseif ($dirty)
        <div class="ik-notice ik-inset" role="status"><strong class="ik-error-text">Ada perubahan yang belum disimpan.</strong> Tekan <strong>Simpan draf</strong> sebelum meninggalkan halaman.</div>
    @endif

    {{-- Impor soal dari PDF (Fase 3): status batch. Polling hanya selama ada yang diproses. --}}
    @php($imports = $this->visibleImports())
    @if ($imports->isNotEmpty())
        <div class="flex flex-col gap-3" @if ($pendingBatchIds) wire:poll.5s="pollImports" @endif>
            @foreach ($imports as $batch)
                <div class="ik-notice ik-inset flex flex-wrap items-center justify-between gap-3" wire:key="import-{{ $batch->id }}"
                     role="{{ $batch->status === \App\Enums\ImportStatus::Failed ? 'alert' : 'status' }}">
                    <span class="min-w-0">
                        @switch($batch->status)
                            @case(\App\Enums\ImportStatus::Failed)
                                <strong class="ik-error-text">Impor gagal:</strong> {{ $batch->original_name }} — {{ $batch->error }}
                                @break
                            @case(\App\Enums\ImportStatus::NeedsReview)
                                <strong>Impor dari {{ $batch->original_name }}:</strong>
                                {{ $batch->draft_count }} dari {{ $batch->question_count }} soal belum ditinjau. Soal bertanda <span class="ik-pill ik-pill-bad">Draf AI</span> wajib diperiksa dan disetujui sebelum lobi bisa dibuka.
                                @break
                            @default
                                <strong>Membaca {{ $batch->original_name }}…</strong> AI sedang menyusun soal (biasanya 1–3 menit). Halaman ini boleh ditinggal.
                                @if ($batch->error)<span class="ik-muted">{{ $batch->error }}</span>@endif
                        @endswitch
                    </span>
                    @if ($batch->status === \App\Enums\ImportStatus::Failed)
                        <button type="button" class="ik-btn" wire:click="dismissImport({{ $batch->id }})">Tutup</button>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <section class="grid gap-6 lg:grid-cols-[340px_minmax(0,1fr)] items-start">
        {{-- Daftar soal --}}
        <div class="ik-card">
            <h2>Daftar soal</h2>
            <div class="flex flex-col gap-3"
                 @unless ($readOnly) x-sortable x-on:end.stop="$wire.reorder($event.target.sortable.toArray())" @endunless>
                @forelse ($questions as $key => $q)
                    @php($problems = $this->problemsFor($q))
                    <button type="button" class="ik-list-btn" wire:key="q-{{ $key }}" x-sortable-item="{{ $key }}"
                            wire:click="select('{{ $key }}')" aria-current="{{ $selected === $key ? 'true' : 'false' }}">
                        <span class="min-w-0 truncate" x-sortable-handle>
                            @if ($q['type'] === 'info')
                                <strong>i</strong> {{ $this::snippetFor($q) ?: 'Blok info' }}
                            @else
                                <strong>{{ $this->numberFor($key) }}.</strong>
                                {{ $this::snippetFor($q) ?: '(belum ada teks)' }}
                            @endif
                        </span>
                        @if ($q['type'] === 'info')
                            <span class="ik-pill ik-pill-info">Info</span>
                        @elseif (($q['status'] ?? 'approved') === 'draft')
                            <span class="ik-pill ik-pill-bad" title="Hasil impor AI, belum disetujui">Draf AI</span>
                        @elseif ($problems)
                            <span class="ik-pill ik-pill-bad" title="Kurang: {{ implode(', ', $problems) }}">Kurang<span class="sr-only">: {{ implode(', ', $problems) }}</span></span>
                        @else
                            <span class="ik-pill ik-pill-ok">{{ rtrim(rtrim(number_format((float) $q['points'], 2, ',', ''), '0'), ',') }} poin</span>
                        @endif
                    </button>
                @empty
                    <p class="ik-muted text-sm">Belum ada soal. Tambahkan dengan tombol di bawah.</p>
                @endforelse
            </div>
            @unless ($readOnly)
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="ik-btn" wire:click="add('mcq')">+ Pilihan ganda</button>
                    <button type="button" class="ik-btn" wire:click="add('true_false')">+ Benar/salah</button>
                    <button type="button" class="ik-btn" wire:click="add('info')">+ Blok info</button>
                    {{ $this->importPdfAction }}
                </div>
            @endunless
        </div>

        {{-- Editor satu soal --}}
        <div class="ik-card">
            @if ($selected && isset($questions[$selected]))
                @php($q = $questions[$selected])
                @php($number = $this->numberFor($selected))
                @php($keys = array_keys($questions))
                @php($index = array_search($selected, $keys, true))
                {{-- wire:key per soal: kunci lokal dibuat ulang setelah simpan, jadi field harus dirender ulang. --}}
                <div class="contents" wire:key="pane-{{ $selected }}">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2>{{ $q['type'] === 'info' ? 'Blok info' : 'Soal '.$number.' · '.$this::typeLabel($q['type']) }}</h2>
                    @unless ($readOnly)
                        <div class="flex gap-2">
                            <button type="button" class="ik-btn ik-btn-icon" aria-label="Pindah ke atas" title="Pindah ke atas"
                                    wire:click="move('{{ $selected }}', -1)" @disabled($index === 0)>
                                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M6 11l6-6 6 6"/></svg>
                            </button>
                            <button type="button" class="ik-btn ik-btn-icon" aria-label="Pindah ke bawah" title="Pindah ke bawah"
                                    wire:click="move('{{ $selected }}', 1)" @disabled($index === count($keys) - 1)>
                                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M6 13l6 6 6-6"/></svg>
                            </button>
                            <button type="button" class="ik-btn" wire:click="duplicate('{{ $selected }}')">Duplikat</button>
                            <button type="button" class="ik-btn ik-btn-danger-text" wire:click="remove('{{ $selected }}')"
                                    wire:confirm="Hapus {{ $q['type'] === 'info' ? 'blok info' : 'soal '.$number }}?">Hapus</button>
                        </div>
                    @endunless
                </div>

                @if (($q['status'] ?? 'approved') === 'draft')
                    {{-- Draf impor AI (GUIDE §10): wajib ditinjau dan disetujui pengajar. --}}
                    @php($confidence = $q['ai_confidence'])
                    <div class="ik-notice ik-inset flex flex-wrap items-center justify-between gap-3" role="status">
                        <span class="min-w-0">
                            <strong>Draf dari impor AI</strong>
                            @if ($confidence !== null)
                                · keyakinan <span @class(['ik-error-text' => $confidence < 0.7])>{{ (int) round($confidence * 100) }}%</span>
                            @endif
                            <br><span class="text-[13px]">Periksa teks, opsi, dan kunci jawaban; kunci dari AI hanya usulan.</span>
                            @if (filled($q['ai_notes']))
                                <br><span class="text-[13px]"><strong>Catatan AI:</strong> {{ $q['ai_notes'] }}</span>
                            @endif
                        </span>
                        @unless ($readOnly)
                            <button type="button" class="ik-btn ik-btn-sage" wire:click="approve('{{ $selected }}')" wire:loading.attr="disabled">Setujui soal</button>
                        @endunless
                    </div>
                @endif

                {{-- Teks Arab: baris-baris RTL (Amiri) yang tampil di atas teks soal. --}}
                <label class="ik-label text-[13px]">Teks Arab (opsional, kanan-ke-kiri)
                    <textarea class="ik-field ik-arabic ik-arabic-field" dir="rtl" lang="ar" rows="3" maxlength="20000" @disabled($readOnly)
                              wire:model.live.debounce.400ms="questions.{{ $selected }}.arabic"></textarea>
                </label>

                {{-- Teks soal dengan toolbar B · I · U. --}}
                <div class="ik-label text-[13px]">
                    <span id="body-label-{{ $selected }}">{{ $q['type'] === 'info' ? 'Isi petunjuk' : 'Teks soal' }}</span>
                    <div class="ik-inset ik-rich-box" wire:key="editor-{{ $selected }}" wire:ignore
                         x-data="ikRichEditor(@js($selected), @js($readOnly))">
                        @unless ($readOnly)
                            <div class="ik-rich-toolbar" role="toolbar" aria-label="Format teks soal">
                                <button type="button" x-on:mousedown.prevent x-on:click="exec('bold')" aria-label="Tebal" title="Tebal (Ctrl+B)"><b>B</b></button>
                                <button type="button" x-on:mousedown.prevent x-on:click="exec('italic')" aria-label="Miring" title="Miring (Ctrl+I)"><em>I</em></button>
                                <button type="button" x-on:mousedown.prevent x-on:click="exec('underline')" aria-label="Garis bawah" title="Garis bawah (Ctrl+U)"><u>U</u></button>
                            </div>
                        @endunless
                        <div x-ref="area" class="ik-rich" role="textbox" aria-multiline="true" aria-labelledby="body-label-{{ $selected }}"
                             contenteditable="{{ $readOnly ? 'false' : 'true' }}"></div>
                    </div>
                </div>

                @if ($q['type'] === 'mcq')
                    <div class="text-[13px] font-semibold ik-muted">Opsi — klik lingkaran untuk menandai kunci · Enter di opsi terakhir menambah opsi</div>
                    @foreach ($q['options'] as $optKey => $option)
                        <div @class(['ik-option-row', 'ik-raised-sm' => ! $option['is_correct'], 'ik-is-key' => $option['is_correct']]) wire:key="o-{{ $optKey }}">
                            <button type="button" class="ik-key" aria-label="Tandai sebagai kunci" aria-pressed="{{ $option['is_correct'] ? 'true' : 'false' }}"
                                    wire:click="setKey('{{ $selected }}', '{{ $optKey }}')" @disabled($readOnly)></button>
                            <input type="text" class="ik-field" dir="auto" maxlength="2000" placeholder="Opsi {{ chr(65 + $loop->index) }}" aria-label="Teks opsi {{ chr(65 + $loop->index) }}" @disabled($readOnly)
                                   wire:model.live.debounce.400ms="questions.{{ $selected }}.options.{{ $optKey }}.body"
                                   @if ($loop->last && ! $readOnly) wire:keydown.enter.prevent="addOption('{{ $selected }}')" @endif>
                            @if ($option['is_correct'])<span class="text-xs font-bold" style="color: var(--ik-sage-ink)">Kunci</span>@endif
                            @unless ($readOnly)
                                <button type="button" class="ik-btn ik-btn-icon" aria-label="Hapus opsi {{ chr(65 + $loop->index) }}" wire:click="removeOption('{{ $selected }}', '{{ $optKey }}')">
                                    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>
                                </button>
                            @endunless
                        </div>
                    @endforeach
                    @unless ($readOnly || count($q['options']) >= 8)
                        <div><button type="button" class="ik-btn" wire:click="addOption('{{ $selected }}')">+ Opsi</button></div>
                    @endunless
                @elseif ($q['type'] === 'true_false')
                    <div class="text-xs font-semibold ik-muted">Jawaban benar (klik lingkaran)</div>
                    @foreach (['true' => 'Benar', 'false' => 'Salah'] as $value => $label)
                        @php($isKey = ($q['tf_answer'] ?? 'true') === $value)
                        <div @class(['ik-option-row', 'ik-raised-sm' => ! $isKey, 'ik-is-key' => $isKey])>
                            <button type="button" class="ik-key" aria-label="Tandai {{ $label }} sebagai jawaban benar" aria-pressed="{{ $isKey ? 'true' : 'false' }}"
                                    wire:click="setTrueFalse('{{ $selected }}', '{{ $value }}')" @disabled($readOnly)></button>
                            <span @class(['flex-1 text-[15px]', 'font-bold' => $isKey])>{{ $label }}</span>
                            @if ($isKey)<span class="text-xs font-bold" style="color: var(--ik-sage-ink)">Kunci</span>@endif
                        </div>
                    @endforeach
                @endif

                @if ($q['type'] !== 'info')
                    <div class="flex items-end gap-4">
                        <label class="ik-label">Poin
                            <input type="number" class="ik-field" min="0" max="999" step="0.5" style="width: 90px" @disabled($readOnly)
                                   wire:model.live.debounce.400ms="questions.{{ $selected }}.points">
                        </label>
                        <span class="text-[13px] ik-muted pb-3">Tanpa nilai minus</span>
                    </div>
                @endif
                </div>
            @else
                <p class="ik-muted">Pilih soal di kiri, atau tambahkan soal baru.</p>
            @endif
        </div>
    </section>

    @if ($saveError)
        <div class="ik-notice ik-inset" role="alert"><strong class="ik-error-text">Belum bisa disimpan:</strong> {{ $saveError }}</div>
    @endif
    <div class="flex justify-end gap-3">
        @if ($readOnly)
            {{-- Ujian sudah dimulai: tidak ada yang disimpan, tetap bisa pindah langkah. --}}
            <a class="ik-btn ik-btn-sage" href="{{ \App\Filament\Resources\Exams\ExamResource::getUrl('settings', ['record' => $this->exam()]) }}">Lanjut ke Setelan →</a>
        @else
            <button type="button" class="ik-btn" wire:click="saveDraft" wire:loading.attr="disabled">Simpan draf</button>
            <button type="button" class="ik-btn ik-btn-sage" wire:click="saveAndContinue" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="saveAndContinue">Lanjut ke Setelan →</span>
                <span wire:loading wire:target="saveAndContinue">Menyimpan…</span>
            </button>
        @endif
    </div>
    <x-filament-actions::modals />
</x-filament-panels::page>
