{{-- Cetak analisis butir (G-10, DECISIONS #42). Kunci dan pengecoh lemah ditulis dengan teks, bukan hanya warna, supaya terbaca di cetakan hitam-putih. --}}
@extends('layouts.student')

@section('title', 'Analisis butir · '.$exam->title)

@section('body')
@php
    $page = \App\Filament\Resources\Exams\Pages\ExamResults::class;
    $items = collect($analysis['items']);
    $reliability = $analysis['reliability'];
    $minimum = \App\Services\ItemAnalysis::MIN_RELIABLE_PARTICIPANTS;
@endphp
<div class="preview-banner no-print" x-data="printPage">
    <span><strong>Analisis butir soal</strong> · {{ $items->count() }} soal · pilih printer atau "Simpan sebagai PDF" di jendela cetak</span>
    <button type="button" class="btn" @click="print">Cetak / simpan PDF</button>
</div>
<main class="sheets">
    @if ($analysis['participants'] === 0)
        <p class="loading">Belum ada siswa yang mengumpulkan ujian ini.</p>
    @else
        <section class="sheet analysis-sheet">
            <header class="sheet-head">
                <div>
                    <div class="caption">{{ $exam->title }} · {{ $exam->cohort->name }}</div>
                    <h1>Analisis butir soal</h1>
                    <div class="small muted">
                        @if ($exam->started_at) Ujian {{ $exam->started_at->setTimezone(config('app.display_timezone'))->format('d/m/Y') }} · @endif
                        Dicetak {{ now()->setTimezone(config('app.display_timezone'))->format('d/m/Y H.i') }} WITA
                    </div>
                </div>
            </header>

            <dl class="analysis-summary">
                <div><dt>Peserta</dt><dd>{{ $analysis['participants'] }}</dd></div>
                <div><dt>Reliabilitas (KR-20)</dt><dd>{{ $page::dec($reliability) }}@if ($reliability !== null) · {{ $reliability >= 0.70 ? 'Baik' : ($reliability >= 0.50 ? 'Cukup' : 'Rendah') }}@endif</dd></div>
                <div><dt>Mudah · sedang · sukar</dt><dd>{{ $items->where('difficulty', 'Mudah')->count() }} · {{ $items->where('difficulty', 'Sedang')->count() }} · {{ $items->where('difficulty', 'Sukar')->count() }}</dd></div>
                <div><dt>Perlu diperiksa</dt><dd>{{ $items->where('advice.level', 'bad')->count() }} soal</dd></div>
            </dl>
            @if ($analysis['participants'] < $minimum)
                <p class="analysis-note"><strong>Peserta kurang dari {{ $minimum }}</strong>, jadi angka di sini belum stabil. Pakai sebagai petunjuk, bukan keputusan.</p>
            @endif

            <table class="sheet-table">
                <thead><tr><th>No.</th><th>Soal</th><th>Kesulitan</th><th>Daya beda</th><th>Sebaran jawaban</th><th>Saran</th></tr></thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr>
                            <td>{{ $item['number'] }}</td>
                            <td class="sheet-question">{!! \App\Support\QuestionHtml::sanitize($item['question']->body) !!}</td>
                            <td><strong>{{ $page::pct($item['p']) }}</strong><br>{{ $item['difficulty'] }}</td>
                            <td><strong>{{ $page::dec($item['d']) }}</strong><br>{{ $item['discrimination'] }}</td>
                            <td class="analysis-options">
                                @foreach ($item['options'] as $o)
                                    <div @class(['is-key' => $o['is_key']])>{{ $o['label'] }}: {{ $o['count'] }}{{ $o['is_key'] ? ' ✓ kunci' : '' }}{{ $o['functioning'] === false ? ' (jarang dipilih)' : '' }}</div>
                                @endforeach
                                @if ($item['blank'] > 0)
                                    <div>Kosong: {{ $item['blank'] }}</div>
                                @endif
                            </td>
                            <td @class(['analysis-bad' => ($item['advice']['level'] ?? null) === 'bad'])>{{ $item['advice']['text'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="analysis-guide">
                <p><strong>Kesulitan</strong> = persentase siswa yang menjawab benar; tidak dijawab dihitung salah. Di bawah 30% sukar, 30–70% sedang, di atas 70% mudah.</p>
                <p><strong>Daya beda</strong> = selisih persentase benar antara {{ $analysis['group_size'] }} siswa berskor tertinggi dan {{ $analysis['group_size'] }} siswa berskor terendah (27%). 0,40 ke atas sangat baik, 0,30 baik, 0,20 cukup, di bawahnya perlu direvisi. Nilai negatif biasanya berarti kunci salah.</p>
                <p><strong>Reliabilitas</strong> = seberapa konsisten soal-soal ini mengukur hal yang sama. 0,70 ke atas baik.</p>
                <p><strong>Jarang dipilih</strong> = pengecoh yang dipilih kurang dari 5% peserta.</p>
            </div>
        </section>
    @endif
</main>
@endsection
