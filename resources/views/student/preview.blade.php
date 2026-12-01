@extends('layouts.student')

@section('title', 'Pratinjau · '.$exam->title)

{{-- G-07 Pratinjau guru: tampilan persis seperti siswa (S-04), jawaban hanya di browser ini. --}}
@section('body')
<div class="preview-banner" role="status">
    <span><strong>Mode pratinjau</strong> · tampilan persis seperti siswa · kunci layar tidak aktif · jawaban tidak disimpan</span>
    <a class="btn" href="{{ \App\Filament\Resources\Exams\ExamResource::getUrl('questions', ['record' => $exam]) }}">Tutup pratinjau</a>
</div>
<div class="no-copy" x-data="previewApp" data-items="{{ json_encode($items) }}">
    <div class="exam-shell">
        <header class="exam-header">
            <div class="brand">
                <div class="logo"><img src="{{ asset('images/logo-sekolah-dai.jpg') }}" alt="Logo Sekolah Dai"></div>
                <div>
                    <div class="meta-top">{{ $exam->exam_label ?: $exam->title }} · Pratinjau guru</div>
                    <div class="meta-title">{{ $exam->subject->name }}</div>
                </div>
            </div>
            <div class="header-right">
                <span class="timer"><span class="dot" aria-hidden="true"></span>{{ sprintf('%02d:00', $exam->duration_minutes) }}</span>
            </div>
        </header>

        <p class="loading" x-show="items.length === 0">Belum ada soal.</p>

        <div class="exam-layout" x-show="items.length > 0" x-cloak>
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
                                <button type="button" class="option" :aria-pressed="isChosenAttr(option.id)" @click="choose(option.id)">
                                    <span class="radio" aria-hidden="true"></span>
                                    <span class="option-text" :dir="textDir(option.body)" x-text="optionLabel(oi, option.body)"></span>
                                </button>
                            </template>
                        </div>
                        <div class="question-nav">
                            <button type="button" class="btn" :disabled="atStart" @click="prev">← Sebelumnya</button>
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
                            <button type="button" class="num" :class="numClass(item.id)" :aria-current="isCurrentAttr(index)" @click="go(index)" x-text="labels[index]"></button>
                        </template>
                    </div>
                </nav>
                <div class="warning inset"><strong>Pratinjau:</strong> di ujian sungguhan, keluar dari halaman akan mengunci ujian.</div>
            </aside>
        </div>
    </div>
</div>
@endsection
