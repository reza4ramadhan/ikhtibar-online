<x-filament-panels::page>
    <div wire:poll.5s class="flex flex-col gap-6">
        @if ($exam->status === \App\Enums\ExamStatus::Ready)
            <x-filament::section compact>
                Siswa yang memasukkan kode <code class="font-mono font-bold">{{ $exam->access_token }}</code> menunggu di lobi.
                Soal masih bisa diedit. Tekan <strong>Mulai ujian</strong> saat semua siap; waktu {{ $exam->duration_minutes }} menit
                berjalan serentak, siswa yang terlambat mendapat sisa waktu.
            </x-filament::section>
        @endif

        <div class="grid gap-6 lg:grid-cols-[1fr_260px]">
            <div class="flex flex-col gap-6 min-w-0">
                <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
                    @foreach ($stats as $label => $value)
                        <x-filament::section compact>
                            <div class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ $label }}</div>
                            <div @class(['text-3xl font-extrabold', 'text-danger-600 dark:text-danger-400' => $label === 'Terkunci' && $value > 0])>{{ $value }}</div>
                        </x-filament::section>
                    @endforeach
                </div>

                <x-filament::section>
                    <x-slot name="heading">Siswa</x-slot>
                    <x-slot name="description">Baris yang perlu tindakan selalu di atas. Diperbarui otomatis setiap 5 detik.</x-slot>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-start text-xs text-gray-500 dark:text-gray-400">
                                    <th class="px-3 pb-2 text-start">No.</th>
                                    <th class="px-3 pb-2 text-start">Nama</th>
                                    <th class="px-3 pb-2 text-start">Status</th>
                                    @if ($exam->status === \App\Enums\ExamStatus::Ready)
                                        <th class="px-3 pb-2 text-start">Waktu masuk</th>
                                    @else
                                        <th class="px-3 pb-2 text-start">Progres</th>
                                        <th class="px-3 pb-2 text-start">Sisa waktu</th>
                                        <th class="px-3 pb-2 text-start">Kunci</th>
                                    @endif
                                    <th class="px-3 pb-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr class="border-t border-gray-200 dark:border-white/10" wire:key="row-{{ $row['roll'] }}-{{ $row['session_id'] }}">
                                        <td class="px-3 py-2">{{ $row['roll'] }}</td>
                                        <td class="px-3 py-2 font-semibold">{{ $row['name'] }}</td>
                                        <td class="px-3 py-2">
                                            <x-filament::badge :color="match ($row['status']) {
                                                \App\Enums\SessionStatus::Locked => 'danger',
                                                \App\Enums\SessionStatus::Active, \App\Enums\SessionStatus::Waiting => 'success',
                                                \App\Enums\SessionStatus::Submitted, \App\Enums\SessionStatus::Expired => 'primary',
                                                default => 'gray',
                                            }">{{ $row['status_label'] }}</x-filament::badge>
                                        </td>
                                        @if ($exam->status === \App\Enums\ExamStatus::Ready)
                                            <td class="px-3 py-2">{{ $row['joined_at'] ? 'masuk '.$row['joined_at'] : '—' }}</td>
                                        @else
                                            <td class="px-3 py-2">{{ $row['answered'] !== null ? $row['answered'].'/'.$scoredCount : '—' }}</td>
                                            <td class="px-3 py-2 tabular-nums">
                                                {{ $row['remaining'] !== null ? sprintf('%02d:%02d', intdiv($row['remaining'], 60), $row['remaining'] % 60) : '—' }}
                                                @if ($row['extra_minutes'])<span class="text-xs text-gray-500">(+{{ $row['extra_minutes'] }})</span>@endif
                                            </td>
                                            <td class="px-3 py-2">{{ $row['session_id'] ? $row['lock_count'] : '—' }}</td>
                                        @endif
                                        <td class="px-3 py-2">
                                            <div class="flex justify-end gap-2">
                                                @if ($row['running'])
                                                    {{ ($this->addTimeAction)(['session' => $row['session_id']]) }}
                                                    {{ ($this->forceSubmitAction)(['session' => $row['session_id']]) }}
                                                @endif
                                                @if ($row['resettable'])
                                                    {{ ($this->resetSessionAction)(['session' => $row['session_id']]) }}
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-filament::section>
            </div>

            <x-filament::section>
                <div class="text-xs font-bold tracking-wide text-gray-500 dark:text-gray-400">KODE UJIAN</div>
                <div class="my-3 font-mono text-4xl font-extrabold tracking-widest">{{ $exam->access_token }}</div>
                {{ $this->projectorAction }}
            </x-filament::section>
        </div>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
