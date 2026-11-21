{{-- G-05 Editor ujian: Soal. Gaya dari tema (ik-*). --}}
<x-filament-panels::page>
    @php($readOnly = $this->readOnly())
    @if ($readOnly)
        <div class="ik-notice ik-inset">Soal terkunci karena ujian sudah dimulai. Perbaikan kunci setelah ujian ditutup dilakukan dari halaman Hasil.</div>
    @elseif ($dirty)
        <div class="ik-notice ik-inset" role="status"><strong class="ik-error-text">Ada perubahan yang belum disimpan.</strong> Tekan <strong>Simpan draf</strong> sebelum meninggalkan halaman.</div>
    @endif

    <section class="grid gap-6 lg:grid-cols-[340px_minmax(0,1fr)] items-start">
        {{-- Daftar soal --}}
        <div class="ik-card">
            <h2>Daftar soal</h2>
            @unless ($readOnly)<div class="text-[13px] ik-muted">Seret untuk mengubah urutan</div>@endunless
            <div class="flex flex-col gap-3"
                 @unless ($readOnly) x-sortable x-on:end.stop="$wire.reorder($event.target.sortable.toArray())" @endunless>
                @forelse ($questions as $key => $q)
                    @php($problems = $this->problemsFor($q))
                    <button type="button" class="ik-list-btn" wire:key="q-{{ $key }}" x-sortable-item="{{ $key }}"
                            wire:click="select('{{ $key }}')" aria-current="{{ $selected === $key ? 'true' : 'false' }}">
                        <span class="min-w-0 truncate" x-sortable-handle>
                            @if ($q['type'] === 'info')
                                <strong>i</strong> {{ \Illuminate\Support\Str::limit(trim(strtok($q['body'] ?: 'Blok info', "\n")), 32) }}
                            @else
                                <strong>{{ $this->numberFor($key) }}.</strong>
                                {{ \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', $q['body'])), 32) ?: '(belum ada teks)' }}
                            @endif
                        </span>
                        @if ($q['type'] === 'info')
                            <span class="ik-pill ik-pill-info">Info</span>
                        @elseif ($problems)
                            <span class="ik-pill ik-pill-bad">Kurang: {{ implode(', ', $problems) }}</span>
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
                </div>
            @endunless
        </div>

        {{-- Editor satu soal --}}
        <div class="ik-card">
            @if ($selected && isset($questions[$selected]))
                @php($q = $questions[$selected])
                @php($number = $this->numberFor($selected))
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2>{{ $q['type'] === 'info' ? 'Blok info' : 'Soal '.$number.' · '.$this::typeLabel($q['type']) }}</h2>
                    @unless ($readOnly)
                        <div class="flex gap-2">
                            <button type="button" class="ik-btn" wire:click="duplicate('{{ $selected }}')">Duplikat</button>
                            <button type="button" class="ik-btn ik-btn-danger-text" wire:click="remove('{{ $selected }}')"
                                    wire:confirm="Hapus {{ $q['type'] === 'info' ? 'blok info' : 'soal '.$number }}?">Hapus</button>
                        </div>
                    @endunless
                </div>

                <label class="ik-label">
                    {{ $q['type'] === 'info' ? 'Isi petunjuk' : 'Teks soal (tempel dari Word: teks Arab & harakat dipertahankan)' }}
                    <textarea class="ik-field" rows="5" dir="auto" maxlength="20000" @disabled($readOnly)
                              wire:model.live.debounce.400ms="questions.{{ $selected }}.body"></textarea>
                </label>

                @if (trim($q['body']) !== '' && preg_match('/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $q['body']))
                    <div class="ik-notice ik-inset flex flex-col gap-2" aria-label="Tampilan siswa">
                        <span class="ik-eyebrow">Tampilan siswa</span>
                        @foreach (preg_split('/\r?\n/', $q['body']) as $line)
                            <p @class(['ik-arabic' => $this::isRtl($line), 'text-[15px]' => ! $this::isRtl($line)]) dir="{{ $this::isRtl($line) ? 'rtl' : 'ltr' }}">{{ $line }}</p>
                        @endforeach
                    </div>
                @endif

                @if ($q['type'] === 'mcq')
                    <div class="text-xs font-semibold ik-muted">Opsi (klik lingkaran untuk menandai kunci · Enter di opsi terakhir menambah opsi)</div>
                    @foreach ($q['options'] as $optKey => $option)
                        <div @class(['ik-option-row', 'ik-raised-sm' => ! $option['is_correct'], 'ik-is-key' => $option['is_correct']]) wire:key="o-{{ $optKey }}">
                            <button type="button" class="ik-key" aria-label="Tandai sebagai kunci" aria-pressed="{{ $option['is_correct'] ? 'true' : 'false' }}"
                                    wire:click="setKey('{{ $selected }}', '{{ $optKey }}')" @disabled($readOnly)></button>
                            <input type="text" class="ik-field" dir="auto" maxlength="2000" placeholder="Teks opsi" aria-label="Teks opsi" @disabled($readOnly)
                                   wire:model.live.debounce.400ms="questions.{{ $selected }}.options.{{ $optKey }}.body"
                                   @if ($loop->last && ! $readOnly) wire:keydown.enter.prevent="addOption('{{ $selected }}')" @endif>
                            @if ($option['is_correct'])<span class="text-xs font-bold" style="color: var(--ik-sage-ink)">Kunci</span>@endif
                            @unless ($readOnly)
                                <button type="button" class="ik-btn ik-btn-danger-text" aria-label="Hapus opsi" wire:click="removeOption('{{ $selected }}', '{{ $optKey }}')">×</button>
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
            @else
                <p class="ik-muted">Pilih soal di kiri, atau tambahkan soal baru.</p>
            @endif
        </div>
    </section>

    @unless ($readOnly)
        <div class="flex justify-end gap-3">
            <button type="button" class="ik-btn" wire:click="saveDraft">Simpan draf</button>
            <button type="button" class="ik-btn ik-btn-sage" wire:click="saveAndContinue">Lanjut ke Setelan →</button>
        </div>
    @endunless
</x-filament-panels::page>
