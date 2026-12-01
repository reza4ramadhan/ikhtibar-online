@extends('layouts.student')

@section('title', $exam->title)

{{--
  S-03 Lobi, S-04 Mengerjakan, layar terkunci. Satu komponen Alpine (resources/js/exam.js).
  Semua status dan waktu berasal dari server; browser hanya menampilkan.
--}}
@section('body')
<div class="no-copy" x-data="examApp" data-config="{{ json_encode($config) }}">

    {{-- S-03 Lobi --}}
    <div class="page" x-show="view === 'lobby'">
        @include('student.partials.brand')
        <main class="page-center">
            <div class="card card-medium raised">
                <div class="caption">{{ $session->student->displayName() }} · {{ $exam->cohort->name }}</div>
                <h1>{{ $exam->title }}</h1>
                <div class="stats">
                    <div class="stat inset"><div class="caption">Durasi</div><div class="stat-value">{{ $exam->duration_minutes }} menit</div></div>
                    <div class="stat inset"><div class="caption">Jumlah soal</div><div class="stat-value">{{ $scoredCount }}</div></div>
                </div>
                <div class="eyebrow">Aturan</div>
                <ul class="rules">
                    <li>Ujian berjalan dalam layar penuh.</li>
                    <li>Keluar dari layar penuh, berpindah tab, atau membuka aplikasi lain akan <strong>mengunci ujian</strong>. Hanya pengawas yang bisa membukanya.</li>
                    <li>Waktu berjalan serentak untuk semua siswa sejak pengawas memulai ujian, termasuk saat terkunci.</li>
                    <li>Jawaban tersimpan otomatis.</li>
                </ul>
                <div class="notice inset" role="status" aria-live="polite">
                    <template x-if="!started">
                        <div><strong>Menunggu pengawas memulai ujian…</strong><br><span class="muted">Jangan tutup halaman ini. Tombol Mulai aktif otomatis.</span></div>
                    </template>
                    <template x-if="started">
                        <div><strong>Ujian sudah dimulai.</strong><br><span class="muted">Tekan Mulai ujian untuk mengerjakan.</span></div>
                    </template>
                </div>
                <button type="button" class="btn btn-primary btn-block" :disabled="!started" @click="begin">Mulai ujian</button>
            </div>
        </main>
    </div>

    {{-- S-04 Mengerjakan --}}
    <div class="exam-shell" x-show="(view === 'working' || view === 'loading') && !fullscreenGate" x-cloak>
        <header class="exam-header">
            <div class="brand">
                <div class="logo"><img src="{{ asset('images/logo-sekolah-dai.jpg') }}" alt="Logo Sekolah Dai"></div>
                <div>
                    <div class="meta-top">{{ $exam->exam_label ?: $exam->title }} · {{ $session->student->displayName() }}</div>
                    <div class="meta-title">{{ $exam->subject->name }}</div>
                </div>
            </div>
            <div class="header-right">
                <span class="save-state" :class="saveStateClass" role="status" aria-live="polite"><span class="dot" aria-hidden="true"></span><span x-text="saveStateText"></span></span>
                <span class="timer" :class="timerClass" role="timer" aria-label="Sisa waktu"><span class="dot" aria-hidden="true"></span><span x-text="timerText"></span></span>
            </div>
        </header>

        <p class="loading" x-show="view === 'loading'">Memuat soal…</p>

        <div class="exam-layout" x-show="view === 'working'">
            <section class="card raised" aria-labelledby="question-heading">
                <template x-if="current">
                    <div class="card">
                        <div class="question-meta">
                            <span id="question-heading" x-text="currentHeading"></span>
                            <span x-text="currentTypeLabel"></span>
                        </div>
                        {{-- Isi soal: HTML yang sudah disanitasi server (SECURITY §8). --}}
                        {{-- Build CSP Alpine melarang x-html; isi dipasang oleh paintBody() di exam.js. --}}
                        <div class="question-body" :class="currentIsInfo ? 'info-block inset' : ''" data-question-body x-init="paintBody"></div>
                        <div class="options" role="group" aria-labelledby="question-heading" x-show="!currentIsInfo">
                            <template x-for="(option, oi) in current.options" :key="option.id">
                                <button type="button" class="option" :aria-pressed="isChosenAttr(option.id)" :disabled="currentReadOnly" @click="choose(option.id)">
                                    <span class="radio" aria-hidden="true"></span>
                                    <span class="option-text" :dir="textDir(option.body)" x-text="optionLabel(oi, option.body)"></span>
                                </button>
                            </template>
                        </div>
                        <p class="muted small" x-show="currentReadOnly">Soal ini sudah ditutup karena Anda sudah pindah soal.</p>
                        <div class="question-nav">
                            <button type="button" class="btn" :disabled="atStart" @click="prev">← Sebelumnya</button>
                            <button type="button" class="btn flag-btn" :class="currentFlagged ? 'flagged' : ''" x-show="!currentIsInfo" :aria-pressed="currentFlaggedAttr" @click="toggleFlag">Tandai ragu-ragu</button>
                            <button type="button" class="btn" :disabled="atEnd" @click="next">Berikutnya →</button>
                        </div>
                    </div>
                </template>
            </section>

            <aside class="side">
                <nav class="card raised" aria-label="Navigasi soal">
                    <div class="nav-head"><h2>Navigasi soal</h2><span class="caption" x-text="answeredText"></span></div>
                    <div class="num-grid">
                        <template x-for="(item, index) in items" :key="item.id">
                            <button type="button" class="num" :class="numClass(item.id)" :aria-current="isCurrentAttr(index)" :aria-label="numAriaLabel(index)" @click="go(index)" x-text="labels[index]"></button>
                        </template>
                    </div>
                    <div class="legend" aria-hidden="true">
                        <span><i class="l-answered"></i>Terjawab</span>
                        <span><i class="l-flagged"></i>Ragu-ragu</span>
                        <span><i class="l-current"></i>Sedang dibuka</span>
                    </div>
                </nav>
                <div class="warning inset"><strong>Perhatian:</strong> keluar dari halaman ini atau berpindah aplikasi akan mengunci ujian. Hanya pengawas yang dapat membukanya.</div>
                <button type="button" class="btn btn-primary btn-block" @click="askSubmit">Kumpulkan Jawaban</button>
            </aside>
        </div>
    </div>

    {{-- Konfirmasi kumpul --}}
    <div class="overlay" x-show="confirming" x-cloak role="dialog" aria-modal="true" aria-labelledby="confirm-title">
        <div class="card card-narrow raised">
            <h2 id="confirm-title">Kumpulkan jawaban?</h2>
            <p x-text="confirmText"></p>
            <p class="error" x-show="hasPending">Masih ada jawaban yang belum tersimpan di server. Periksa koneksi, lalu coba lagi.</p>
            <p class="error" x-show="submitError" x-text="submitError"></p>
            <div class="dialog-actions">
                <button type="button" class="btn" @click="cancelSubmit">Kembali</button>
                <button type="button" class="btn btn-primary" :disabled="submitting" @click="submit">Kumpulkan</button>
            </div>
        </div>
    </div>

    {{-- Terkunci (Fase 2 menambah alasan dan permintaan buka) --}}
    <div class="overlay overlay-solid" x-show="view === 'locked'" x-cloak role="alertdialog" aria-modal="true" aria-labelledby="lock-title">
        <header class="exam-header">
            <div class="brand">
                <div class="logo"><img src="{{ asset('images/logo-sekolah-dai.jpg') }}" alt="Logo Sekolah Dai"></div>
                <div>
                    <div class="meta-top">{{ $exam->exam_label ?: $exam->title }} · {{ $session->student->displayName() }}</div>
                    <div class="meta-title">{{ $exam->subject->name }}</div>
                </div>
            </div>
        </header>
        <div class="overlay-center">
        {{-- S-05 Terkunci, persis frame canvas. --}}
        <div class="card card-narrow raised text-center">
            <div class="lock-icon" aria-hidden="true">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
            </div>
            <h1 id="lock-title">Ujian terkunci</h1>
            <p class="muted">Anda keluar dari layar ujian. Soal disembunyikan sampai pengawas membuka kunci. Waktu tetap berjalan.</p>
            <template x-if="!lockNoteSent">
                <div class="lock-form">
                    <label class="field text-start">Mengapa Anda keluar dari layar? (wajib, min. 5 karakter)
                        <textarea class="input" rows="3" maxlength="500" x-model="lockNote"></textarea>
                    </label>
                    <p class="error" x-show="lockNoteError" x-text="lockNoteError" role="alert"></p>
                    <button type="button" class="btn btn-sage btn-block" :disabled="sendingNote" @click="sendNote">Minta dibuka</button>
                    <div class="notice inset"><strong>Setelah dikirim: “Menunggu pengawas…”</strong></div>
                </div>
            </template>
            <template x-if="lockNoteSent">
                <div class="notice inset" role="status" aria-live="polite"><strong>Menunggu pengawas…</strong><span class="muted">Pengawas akan datang ke meja Anda.</span></div>
            </template>
            <p class="small muted">Jawaban Anda aman. Tombol Kumpulkan tidak tersedia selama terkunci.</p>
        </div>
        </div>
    </div>

    {{-- Sesi dipindahkan ke perangkat lain (G-08 "Izinkan") atau direset pengawas. --}}
    <div class="overlay overlay-solid" x-show="view === 'moved'" x-cloak role="alertdialog" aria-modal="true" aria-labelledby="moved-title">
        <div class="overlay-center">
            <div class="card card-narrow raised text-center">
                <h1 id="moved-title">Sesi dipindahkan</h1>
                <p class="muted">Sesi ujian ini sekarang dipakai di perangkat lain atau sudah direset pengawas. Jawaban yang sudah tersimpan tetap aman.</p>
                <p class="small">Kalau ini keliru, hubungi pengawas di ruangan.</p>
            </div>
        </div>
    </div>

    {{-- Soal hanya tampil dalam layar penuh (DECISIONS #23). Browser hanya mengizinkan layar
         penuh dari klik siswa, jadi kalau belum aktif (ditolak, atau baru dibuka pengawas) siswa
         mengklik tombol ini. Soal disembunyikan selama layar ini tampil. --}}
    <div class="overlay overlay-solid" x-show="fullscreenGate" x-cloak role="dialog" aria-modal="true" aria-labelledby="fullscreen-title">
        <div class="overlay-center">
            <div class="card card-narrow raised text-center">
                <template x-if="resumeNeeded">
                    <h2 id="fullscreen-title">Kunci sudah dibuka pengawas</h2>
                </template>
                <template x-if="!resumeNeeded">
                    <h2 id="fullscreen-title">Ujian berjalan dalam layar penuh</h2>
                </template>
                <p class="muted small">Tekan tombol di bawah untuk melanjutkan. Keluar dari layar penuh akan mengunci ujian. Waktu tetap berjalan.</p>
                <button type="button" class="btn btn-sage btn-block" @click="continueAfterUnlock">Masuk layar penuh</button>
            </div>
        </div>
    </div>

    <noscript>
        <div class="page"><div class="card card-narrow raised"><h1>JavaScript diperlukan</h1><p>Aktifkan JavaScript di browser untuk mengerjakan ujian.</p></div></div>
    </noscript>
</div>
@endsection
