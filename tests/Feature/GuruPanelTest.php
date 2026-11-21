<?php

use App\Enums\ExamStatus;
use App\Enums\SessionStatus;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\EditExam;
use App\Filament\Resources\Exams\Pages\ListExams;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Filament\Resources\Users\UserResource;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
});

it('mengarahkan tamu ke halaman login guru', function () {
    $this->get('/guru')->assertRedirect('/guru/login');
});

it('mewajibkan pengajar tanpa MFA mengatur MFA dulu', function () {
    $this->actingAs(User::factory()->create())
        ->get(ExamResource::getUrl('index'))
        ->assertRedirect(route('filament.guru.auth.multi-factor-authentication.set-up-required'));
});

it('menolak akun nonaktif masuk panel', function () {
    $this->actingAs(User::factory()->withMfa()->inactive()->create())
        ->get(ExamResource::getUrl('index'))
        ->assertForbidden();
});

it('hanya menampilkan ujian yang dibuat atau diawasi pengajar', function () {
    $own = Exam::factory()->create(['created_by' => $this->guru->id]);
    $supervised = Exam::factory()->create();
    $supervised->supervisors()->attach($this->guru);
    $other = Exam::factory()->create();

    $this->actingAs($this->guru);
    Livewire::test(ListExams::class)
        ->assertCanSeeTableRecords([$own, $supervised])
        ->assertCanNotSeeTableRecords([$other]);

    // 404 (tidak ditemukan dalam lingkup pengajar) atau 403: keduanya menolak, 404 tidak membocorkan keberadaan ujian.
    expect($this->get(ExamResource::getUrl('edit', ['record' => $other]))->status())->toBeIn([403, 404])
        ->and($this->get(ExamResource::getUrl('monitor', ['record' => $other]))->status())->toBeIn([403, 404]);
});

it('hanya admin yang mengelola akun guru', function () {
    $this->actingAs($this->guru)->get(UserResource::getUrl('index'))->assertForbidden();
    $this->actingAs(User::factory()->withMfa()->admin()->create())->get(UserResource::getUrl('index'))->assertOk();
});

it('menyimpan soal dari editor ujian lewat form Filament', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    $this->actingAs($this->guru);

    Livewire::test(EditExam::class, ['record' => $exam->getRouteKey()])
        ->fillForm([
            'title' => 'Aqidah I — UTS',
            'questions' => [
                ['type' => 'mcq', 'body' => 'Dalil tauhid uluhiyah?', 'points' => 5, 'options' => [
                    ['body' => 'Rububiyah', 'is_correct' => false],
                    ['body' => 'Uluhiyah', 'is_correct' => true],
                ]],
                ['type' => 'true_false', 'body' => 'Wudhu batal karena tidur.', 'points' => 1, 'tf_answer' => 'true'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $exam->refresh();
    expect($exam->title)->toBe('Aqidah I — UTS')
        ->and($exam->questions()->count())->toBe(2)
        ->and($exam->questions()->first()->options()->where('is_correct', true)->value('body'))->toBe('Uluhiyah');
});

it('tidak mengubah soal lewat form setelah ujian dimulai', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id, 'body' => 'Asli']);
    $exam->status = ExamStatus::Open;
    $exam->save();
    $this->actingAs($this->guru);

    Livewire::test(EditExam::class, ['record' => $exam->getRouteKey()])
        ->fillForm(['questions' => [['type' => 'mcq', 'body' => 'Diubah', 'options' => []]]])
        ->call('save');

    expect($exam->questions()->value('body'))->toBe('Asli');
});

it('menambah waktu dari halaman monitoring, tapi menolak sesi milik ujian lain', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    [$session] = startedSession($exam);
    $foreign = Exam::factory()->ready()->create();
    [$foreignSession] = startedSession($foreign);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()])
        ->assertSee($exam->access_token)
        ->callAction('addTime', arguments: ['session' => $session->id])
        ->assertHasNoActionErrors();

    expect($session->fresh()->extra_minutes)->toBe(5);

    expect(fn () => Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()])
        ->callAction('addTime', arguments: ['session' => $foreignSession->id]))
        ->toThrow(Exception::class); // abort(404) di onSession(); helper Filament lalu gagal membaca komponen
    expect($foreignSession->fresh()->extra_minutes)->toBe(0);
});

it('memulai ujian dari lobi lewat tombol Mulai ujian', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    Question::withoutEditGuard(fn () => Question::factory()->mcq()->create(['exam_id' => $exam->id]));
    $student = Student::factory()->create(['cohort_id' => $exam->cohort_id]);
    [$session] = app(ExamLifecycle::class)->join($exam, $student);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()])
        ->assertSee('Di lobi')
        ->callAction('start');

    expect($exam->fresh()->status)->toBe(ExamStatus::Open)
        ->and($session->fresh()->status)->toBe(SessionStatus::Active);
});

it('menyalakan satu "Kunci" mematikan kunci lain di soal yang sama', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq(3, 0)->create(['exam_id' => $exam->id]);
    $this->actingAs($this->guru);

    $page = Livewire::test(EditExam::class, ['record' => $exam->getRouteKey()]);
    $qKey = array_key_first($page->get('data.questions'));
    $optKeys = array_keys($page->get("data.questions.{$qKey}.options"));

    $page->set("data.questions.{$qKey}.options.{$optKeys[2]}.is_correct", true);

    expect(array_column($page->get("data.questions.{$qKey}.options"), 'is_correct'))->toBe([false, false, true]);
});
