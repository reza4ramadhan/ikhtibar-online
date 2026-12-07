@extends('layouts.student')

@section('title', 'Pilih nama')

{{-- S-02 Pilih nama. Tanpa JavaScript tetap berfungsi (radio + submit); Alpine hanya menyaring. --}}
@section('body')
<div class="page">
    @include('student.partials.brand')
    <main class="page-center">
        <form method="POST" action="{{ route('student.names') }}" class="card card-medium raised" x-data="pickName">
            @csrf
            <h1>Pilih nama Anda</h1>
            <p class="muted small">{{ $exam->title }} · {{ $exam->cohort->name }}</p>

            <label class="field">Cari nama atau nomor
                <input class="input" type="search" placeholder="Ketik nama…" autocomplete="off" x-model="query">
            </label>

            <fieldset class="name-list" aria-label="Daftar siswa">
                @forelse ($students as $s)
                    <label class="name-option" data-label="{{ $s['label'] }}" x-show="matches($el.dataset.label)">
                        <input type="radio" name="student_id" value="{{ $s['id'] }}" data-label="{{ $s['label'] }}"
                               @checked(old('student_id') == $s['id']) @change="select($event.target.dataset.label)">
                        <span>{{ $s['label'] }} @if ($s['taken'])<small class="taken">sedang dipakai</small>@elseif ($s['remedial'])<small class="taken">remedial</small>@endif</span>
                    </label>
                @empty
                    <p class="muted">Belum ada siswa di kelas ini. Hubungi pengawas.</p>
                @endforelse
            </fieldset>

            @error('student_id')<p class="error" role="alert">{{ $message }}</p>@enderror

            <div class="confirm-row inset">
                <span x-show="selected" x-cloak>Anda <strong x-text="selected"></strong>?</span>
                <span x-show="!selected" class="muted small">Pilih nama di atas.</span>
                <button type="submit" class="btn btn-sage">Ya, ini saya</button>
            </div>
            <p class="muted small">Memilih nama yang sedang dipakai di perangkat lain akan mengirim permintaan izin ke pengawas.</p>
        </form>
    </main>
</div>
@endsection
