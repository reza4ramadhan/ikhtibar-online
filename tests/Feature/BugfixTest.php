<?php

use App\Enums\ExamStatus;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Models\Exam;
use App\Models\Question;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->actingAs($this->guru);
});

it('"Lanjut ke Setelan" menyimpan lalu pindah ke langkah 3', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id]);

    Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()])
        ->call('saveAndContinue')
        ->assertRedirect(ExamResource::getUrl('settings', ['record' => $exam]));
});

it('ujian yang sudah dimulai tetap bisa lanjut ke langkah berikutnya (tanpa menyimpan)', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id]);
    $exam->status = ExamStatus::Closed;
    $exam->save();

    $this->get(ExamResource::getUrl('edit', ['record' => $exam]))
        ->assertSee('Lanjut ke Soal')->assertSee(ExamResource::getUrl('questions', ['record' => $exam]), false);
    $this->get(ExamResource::getUrl('questions', ['record' => $exam]))
        ->assertSee('Lanjut ke Setelan')->assertSee(ExamResource::getUrl('settings', ['record' => $exam]), false);
});

it('kesalahan simpan ditampilkan di halaman dalam Bahasa Indonesia, lengkap dengan nomor soal', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id]);

    $page = Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()]);
    $key = $page->get('selected');
    $page->set("questions.{$key}.points", 1000)
        ->call('saveAndContinue')
        ->assertNoRedirect()
        ->assertSet('saveError', 'Soal 1: Poin maksimal 999.')
        ->assertSee('Belum bisa disimpan');
});

it('halaman monitoring dibatasi 60 request per menit per guru (SECURITY §9, DECISIONS #26)', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    $page = Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()]);

    foreach (range(1, 60) as $i) {
        $page->call('$refresh')->assertOk();
    }
    $page->call('$refresh')->assertStatus(429); // ke-61 dalam satu menit
});
