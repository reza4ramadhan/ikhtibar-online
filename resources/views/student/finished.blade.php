@extends('layouts.student')

@section('title', 'Jawaban terkirim')

{{-- S-06 Selesai --}}
@section('body')
<div class="page">
    @include('student.partials.brand')
    <main class="page-center">
        <div class="card card-narrow raised text-center">
            <div class="done-icon" aria-hidden="true">
                <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#2F3A2A" stroke-width="2.6"><path d="M5 12l5 5 9-10"/></svg>
            </div>
            <h1>{{ $session->status === \App\Enums\SessionStatus::Expired ? 'Waktu habis, jawaban terkirim' : 'Jawaban terkirim' }}</h1>
            <p class="muted small">
                {{ $exam->title }} · {{ $session->student->displayName() }}<br>
                Dikirim {{ $session->submitted_at?->setTimezone(config('app.display_timezone'))->format('H.i') }}
                · {{ $answeredCount }} dari {{ $scoredCount }} soal dijawab
            </p>
            <div class="stat inset">
                <div class="caption">Skor</div>
                @if ($score !== null)
                    <div class="stat-value">{{ $score }}</div>
                @else
                    <div class="small">Dibagikan pengawas setelah ujian ditutup</div>
                @endif
            </div>
            <p class="muted small">Anda boleh menutup halaman ini.</p>
        </div>
    </main>
</div>
@endsection
