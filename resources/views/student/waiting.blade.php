@extends('layouts.student')

@section('title', 'Menunggu izin pengawas')

{{-- S-02 lanjutan: nama sedang dipakai perangkat lain → menunggu "Izinkan / Tolak" di G-08. --}}
@section('body')
<div class="page">
    @include('student.partials.brand')
    <main class="page-center">
        <div class="card card-narrow raised text-center" x-data="deviceWait" data-status-url="{{ $statusUrl }}" data-exam-url="{{ $examUrl }}" data-rejected="{{ $rejected ? '1' : '0' }}">
            <h1>Menunggu izin pengawas</h1>
            <p class="muted small">{{ $exam->title }} · {{ $exam->cohort->name }}</p>
            <div class="notice inset" role="status" aria-live="polite">
                <template x-if="state === 'pending'">
                    <div><strong>{{ $student->displayName() }} sedang dipakai di perangkat lain.</strong><br><span class="muted">Pengawas sudah diberi tahu. Halaman ini lanjut otomatis setelah diizinkan.</span></div>
                </template>
                <template x-if="state === 'rejected'">
                    <div><strong class="error">Permintaan ditolak pengawas.</strong><br><span class="muted">Kalau ini nama Anda, hubungi pengawas di ruangan.</span></div>
                </template>
            </div>
            <a href="{{ route('student.enter') }}" class="btn btn-block" x-show="state === 'rejected'">Kembali</a>
        </div>
    </main>
</div>
@endsection
