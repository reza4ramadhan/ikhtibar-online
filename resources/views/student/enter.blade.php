@extends('layouts.student')

@section('title', 'Masuk ujian')

{{-- S-01 Masukkan kode --}}
@section('body')
<div class="page">
    @include('student.partials.brand')
    <main class="page-center">
        <form method="POST" action="{{ route('student.enter') }}" class="card card-narrow raised" novalidate>
            @csrf
            <h1 class="text-center">Masuk ujian</h1>
            <p class="text-center muted small">Masukkan kode 6 karakter dari pengawas.</p>
            <label class="field">Kode ujian
                <input class="input input-code" name="code" value="{{ old('code') }}" maxlength="6"
                       autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus
                       @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
            </label>
            @error('code')<p id="code-error" class="error" role="alert">{{ $message }}</p>@enderror
            <button type="submit" class="btn btn-sage btn-block">Masuk</button>
        </form>
    </main>
</div>
@endsection
