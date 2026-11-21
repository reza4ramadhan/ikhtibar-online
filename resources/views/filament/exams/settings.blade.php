{{-- G-06 Editor ujian: Setelan + Cek kelengkapan. --}}
<x-filament-panels::page>
    <section class="grid gap-6 lg:grid-cols-2 items-start">
        <form class="ik-card" wire:submit="saveDraft">
            <h2>Setelan</h2>
            @foreach ([
                'shuffle_questions' => ['Acak urutan soal', 'Blok info tetap di posisinya'],
                'shuffle_options' => ['Acak urutan opsi', 'Tidak berlaku untuk benar/salah'],
                'lock_answered_questions' => ['Tutup soal yang sudah dijawab', 'Saat siswa pindah soal, jawabannya tidak bisa diubah lagi'],
            ] as $field => [$label, $hint])
                <label class="flex justify-between items-center gap-4 font-semibold text-[15px]">
                    <span>{{ $label }}<br><span class="text-xs ik-muted font-medium">{{ $hint }}</span></span>
                    <input type="checkbox" class="size-5 accent-[#4E6240]" wire:model="{{ $field }}" @disabled(! $editable)>
                </label>
            @endforeach
            <label class="ik-label">Tampilan
                <select class="ik-field" disabled><option>Satu soal per layar</option></select>
            </label>
            <label class="ik-label">Hasil untuk siswa
                <select class="ik-field" wire:model="result_visibility">
                    <option value="none">Tidak ditampilkan</option>
                    <option value="score">Skor saja, setelah hasil dirilis</option>
                </select>
            </label>
            <div class="text-[13px] ik-muted">Kunci jawaban dan pembahasan tidak pernah tampil ke siswa.</div>
            <div class="flex justify-end"><button type="submit" class="ik-btn">Simpan setelan</button></div>
        </form>

        <div class="ik-card">
            <h2>Cek kelengkapan</h2>
            @if ($exam->status === \App\Enums\ExamStatus::Draft)
                <div class="flex flex-wrap gap-2">
                    <span @class(['ik-pill', 'ik-pill-ok' => $cohortChosen, 'ik-pill-bad' => ! $cohortChosen])>{{ $cohortChosen ? '✓' : '✕' }} Kelas peserta dipilih</span>
                    <span @class(['ik-pill', 'ik-pill-ok' => $scored > 0 && $complete === $scored, 'ik-pill-info' => $scored === 0 || $complete < $scored])>✓ {{ $complete }} dari {{ $scored }} soal lengkap</span>
                    @if ($problems->isNotEmpty())
                        <span class="ik-pill ik-pill-bad">✕ {{ $problems->count() }} masalah harus diperbaiki</span>
                    @endif
                </div>
                @foreach ($problems as $problem)
                    @php([$title, $detail] = array_pad(explode(' — ', $problem['text'], 2), 2, null))
                    <a href="{{ $problem['number'] ? $this->questionUrl($problem['number']) : \App\Filament\Resources\Exams\ExamResource::getUrl('edit', ['record' => $exam]) }}"
                       class="ik-list-btn no-underline">
                        <span><strong>{{ $title }}</strong>@if ($detail) — {{ $detail }}@endif</span>
                        <span class="font-bold text-[13px] ik-error-text">Perbaiki →</span>
                    </a>
                @endforeach
                <div class="ik-notice ik-inset">"Buka lobi" aktif setelah semua soal punya teks, minimal 2 opsi, tepat 1 kunci, dan poin lebih dari 0.</div>
                <div class="flex justify-end">{{ $this->openLobbyAction }}</div>
            @else
                <div class="ik-notice ik-inset">Ujian sudah <strong>{{ $exam->status->label() }}</strong>. Cek kelengkapan hanya berlaku untuk draf.</div>
            @endif
        </div>
    </section>

    <x-filament-actions::modals />
</x-filament-panels::page>
