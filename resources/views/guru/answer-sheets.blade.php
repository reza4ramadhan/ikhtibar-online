@extends('layouts.student')

@section('title', 'Lembar jawaban · '.$exam->title)

@section('body')
@php($fmt = fn ($n) => \App\Filament\Resources\Exams\Pages\ExamResults::fmt($n))
<div class="preview-banner no-print" x-data="printPage">
    <span><strong>Lembar jawaban per siswa</strong> · {{ $attempts->pluck('row.student.id')->unique()->count() }} siswa · pilih "Simpan sebagai PDF" di jendela cetak</span>
    <button type="button" class="btn" @click="print">Cetak / simpan PDF</button>
</div>
<main class="sheets">
    @forelse ($attempts as $attempt)
        @php($r = $attempt['row'])
        <section class="sheet">
            <header class="sheet-head">
                <div>
                    <div class="caption">{{ $exam->title }} · {{ $exam->cohort->name }}</div>
                    <h1>{{ $r['roll'] }} – {{ $r['name'] }}@if ($attempt['remedial']) · Remedial @endif</h1>
                    <div class="small muted">
                        Nomor induk: {{ $r['student_number'] ?? '—' }} · {{ $query->statusLabel($attempt['session']) }}
                        @if ($r['remedial']) · nilai akhir {{ $fmt($r['score']) }} @endif
                    </div>
                </div>
                <div class="sheet-score">{{ $fmt($attempt['score']) }}<span>/ 100</span></div>
            </header>
            @php($answers = $query->answersFor($attempt['session']))
            <table class="sheet-table">
                <thead><tr><th>No.</th><th>Soal</th><th>Jawaban</th><th>Kunci</th><th>Poin</th></tr></thead>
                <tbody>
                    @foreach ($questions as $n => $q)
                        @php($a = $answers->get($q->id))
                        <tr>
                            <td>{{ $n + 1 }}</td>
                            <td class="sheet-question">{!! \App\Support\QuestionHtml::sanitize($q->body) !!}</td>
                            <td>{{ $query->optionLabel($q, $a?->question_option_id) ?? 'Tidak dijawab' }} {{ $a?->is_correct ? '✓' : '✕' }}</td>
                            <td>{{ $query->optionLabel($q, $q->correctOption()?->id) }}</td>
                            <td class="pts">{{ $fmt($a?->points_awarded !== null ? (float) $a->points_awarded : 0) }}/{{ $fmt((float) $q->points) }}@if ($a?->graded_by) ✎@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @empty
        <p class="loading">Belum ada siswa yang mengikuti ujian ini.</p>
    @endforelse
</main>
@endsection
