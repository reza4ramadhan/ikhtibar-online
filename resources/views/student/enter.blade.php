@extends('layouts.student')

@section('title', 'Masuk ujian')

{{-- S-01 Masukkan kode (DECISIONS #25) --}}
@section('body')
<div class="page entry">
    <div class="entry-scene" aria-hidden="true">
        <img src="{{ asset('images/masuk-ilustrasi.webp') }}" width="730" height="880" alt="" loading="lazy">
    </div>
    @include('student.partials.brand')
    <main class="entry-main">
        <form method="POST" action="{{ route('student.enter') }}" class="entry-form" novalidate>
            @csrf
            <h1>Masuk ujian</h1>
            <p class="muted">Masukkan kode 6 karakter dari pengawas.</p>
            <label class="entry-label" for="code">Kode ujian</label>
            {{-- Satu input asli; kotaknya hanya tampilan. Tanpa JavaScript, input biasa yang tampil. --}}
            <div class="code-entry" x-data="codeEntry">
                <input class="input input-code" id="code" name="code" value="{{ old('code') }}" maxlength="6"
                       autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus
                       @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                <div class="code-slots" aria-hidden="true">
                    <span></span><span></span><span></span><span></span><span></span><span></span>
                </div>
            </div>
            @error('code')<p id="code-error" class="error" role="alert">{{ $message }}</p>@enderror
            {{-- Browser tidak menyimpan cookie (DECISIONS #28). Dari server (?cek=cookie) atau dari navigator.cookieEnabled. --}}
            <div class="notice-cookie" role="alert" data-cookie-warning @unless (request('cek') === 'cookie') hidden @endunless>
                <strong>Browser ini tidak menyimpan cookie, jadi belum bisa masuk ujian.</strong>
                Coba tekan <em>Masuk</em> sekali lagi. Kalau pesan ini muncul lagi, buka alamat ujian di Google Chrome atau
                Samsung Internet (bukan mode penghemat data atau aplikasi lain), atau izinkan cookie untuk situs ini.
                Beri tahu pengawas kalau masih belum bisa.
            </div>
            <button type="submit" class="btn btn-sage btn-block">Masuk</button>
            {{-- Pintu ke panel guru; yang sudah login langsung masuk panel. --}}
            <p class="entry-teacher">Guru atau pengawas? <a href="{{ url('/guru') }}">Masuk sebagai guru</a></p>
        </form>
        <div class="entry-rule" aria-hidden="true">
            <svg viewBox="0 0 40 40" focusable="false">
                <path d="M20.00 1.50L25.42 6.92L33.08 6.92L33.08 14.58L38.50 20.00L33.08 25.42L33.08 33.08L25.42 33.08L20.00 38.50L14.58 33.08L6.92 33.08L6.92 25.42L1.50 20.00L6.92 14.58L6.92 6.92L14.58 6.92Z"/>
                <path d="M20.00 7.00L23.81 10.81L29.19 10.81L29.19 16.19L33.00 20.00L29.19 23.81L29.19 29.19L23.81 29.19L20.00 33.00L16.19 29.19L10.81 29.19L10.81 23.81L7.00 20.00L10.81 16.19L10.81 10.81L16.19 10.81Z"/>
            </svg>
        </div>
        <p class="entry-quote">Ujian bukan sekadar mengukur apa yang telah kita ketahui, tetapi juga mengingatkan kita pada apa yang masih perlu dipelajari.</p>
    </main>
</div>
@endsection
