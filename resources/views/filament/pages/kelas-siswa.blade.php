{{-- G-03 Kelas & Siswa. --}}
<x-filament-panels::page>
    <section class="grid gap-6 lg:grid-cols-[280px_minmax(0,1fr)] items-start">
        <div class="ik-card">
            <h2>Kelas</h2>
            @foreach ($cohorts as $c)
                <button type="button" class="ik-list-btn" wire:key="c-{{ $c->id }}" wire:click="selectCohort({{ $c->id }})"
                        aria-current="{{ $cohort?->is($c) ? 'true' : 'false' }}">
                    <span><strong>{{ $c->name }}</strong><br><span class="text-xs ik-muted">{{ $c->active_count }} siswa</span></span>
                </button>
            @endforeach
            {{ $this->newCohortAction }}
        </div>

        <div class="ik-card">
            @if ($cohort)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2>Perbarui daftar siswa — {{ $cohort->name }}</h2>
                    <div class="flex gap-2">{{ $this->recapAction }} {{ $this->editCohortAction }}</div>
                </div>
                <div class="flex flex-wrap gap-3 items-center">
                    {{ $this->templateAction }}
                    <label class="ik-btn cursor-pointer">
                        <span wire:loading.remove wire:target="upload">Unggah file (.xlsx/.csv)</span>
                        <span wire:loading wire:target="upload">Membaca file…</span>
                        <input type="file" class="sr-only" accept=".xlsx,.csv" wire:model="upload">
                    </label>
                    @error('upload')<span class="text-sm ik-error-text font-semibold">{{ $message }}</span>@enderror
                </div>

                @if ($preview !== null)
                    @php($bad = collect($preview['rows'])->filter(fn ($r) => $r['errors'] !== []))
                    <div class="ik-notice ik-inset" role="status">
                        @if ($preview['rows'] === [])
                            <strong class="ik-error-text">File kosong atau judul kolom tidak dikenali.</strong> Pakai template: kolom <code>no</code>, <code>nama</code>, <code>nomor_induk</code>.
                        @elseif ($bad->isNotEmpty())
                            <strong class="ik-error-text">{{ $bad->count() }} baris ditolak:</strong>
                            {{ $bad->take(3)->map(fn ($r) => 'baris '.$r['row'].' ('.implode(', ', $r['errors']).')')->implode('; ') }}{{ $bad->count() > 3 ? '; …' : '' }}.
                            Perbaiki file lalu unggah ulang. {{ count($preview['rows']) - $bad->count() }} baris lain valid.
                        @else
                            <strong>Semua {{ count($preview['rows']) }} baris valid.</strong> Siswa yang tidak ada di file akan dinonaktifkan, bukan dihapus.
                        @endif
                    </div>
                    <div class="ik-eyebrow">Pratinjau (urut nomor absen)</div>
                    <div class="overflow-x-auto">
                        <table class="ik-table">
                            <thead><tr><th>No.</th><th>Nama</th><th>Nomor induk</th><th>Validasi</th></tr></thead>
                            <tbody>
                                @foreach ($preview['rows'] as $row)
                                    <tr wire:key="p-{{ $row['row'] }}">
                                        <td>{{ $row['roll_number'] ?? '—' }}</td>
                                        <td>{{ $row['name'] ?: '—' }}</td>
                                        <td>{{ $row['student_number'] ?? '—' }}</td>
                                        <td>
                                            @if ($row['errors'] === [])
                                                <span class="ik-pill ik-pill-ok">OK</span>
                                            @else
                                                @foreach ($row['errors'] as $error)<span class="ik-pill ik-pill-bad">{{ $error }}</span> @endforeach
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex justify-end gap-3">
                        <button type="button" class="ik-btn" wire:click="cancelPreview">Batal</button>
                        <button type="button" class="ik-btn ik-btn-sage" wire:click="saveRoster" @disabled(! $preview['valid'])>Simpan daftar</button>
                    </div>
                @else
                    <div class="flex items-center justify-between gap-3">
                        <div class="ik-eyebrow">Daftar siswa ({{ $students->where('is_active', true)->count() }} aktif)</div>
                        {{ ($this->studentAction)([]) }}
                    </div>
                    <div class="overflow-x-auto">
                        <table class="ik-table">
                            <thead><tr><th>No.</th><th>Nama</th><th>Nomor induk</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                @forelse ($students as $s)
                                    <tr wire:key="s-{{ $s->id }}">
                                        <td>{{ $s->roll_number }}</td>
                                        <td>{{ $s->name }}</td>
                                        <td>{{ $s->student_number ?? '—' }}</td>
                                        <td><span @class(['ik-pill', 'ik-pill-ok' => $s->is_active, 'ik-pill-info' => ! $s->is_active])>{{ $s->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                                        <td class="text-end">{{ ($this->studentAction)(['studentId' => $s->id]) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="ik-muted">Belum ada siswa. Unggah daftar dari Excel atau tambah satu per satu.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                @endif
            @else
                <h2>Belum ada kelas</h2>
                <p class="ik-muted">Buat kelas dulu dengan tombol "+ Kelas baru".</p>
            @endif
        </div>
    </section>

    <x-filament-actions::modals />
</x-filament-panels::page>
