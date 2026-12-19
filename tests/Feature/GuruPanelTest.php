<?php

use App\Enums\ExamStatus;
use App\Enums\SessionStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Cohorts\Pages\ListCohorts;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\ListExams;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Filament\Resources\Exams\Tables\ExamsTable;
use App\Filament\Resources\Users\UserResource;
use App\Models\Cohort;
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

it('membatasi percobaan login guru (SECURITY §9)', function () {
    auth()->logout();
    $user = User::factory()->withMfa()->create(['email' => 'target@demo.test']);

    foreach (range(1, 5) as $i) {
        Livewire::test(Login::class)
            ->fillForm(['email' => 'target@demo.test', 'password' => 'salah-'.$i])
            ->call('authenticate')->assertHasFormErrors(['email']);
    }

    Livewire::test(Login::class)
        ->fillForm(['email' => 'target@demo.test', 'password' => 'salah-lagi'])
        ->call('authenticate')
        ->assertNotified();
    expect(auth()->check())->toBeFalse();
});

it('menduplikat ujian yang sudah ditutup dari tabel Ujian (kolom "Sudah kumpul" tidak ikut tersalin)', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    Question::factory()->mcq()->create(['exam_id' => $exam->id]);
    [$session] = startedSession($exam);
    app(ExamLifecycle::class)->forceSubmit($session->setRelation('exam', $exam->fresh()));
    app(ExamLifecycle::class)->close($exam->fresh());

    $this->actingAs($this->guru);
    Livewire::test(ListExams::class)
        ->callTableAction('duplicate', $exam)
        ->assertHasNoErrors();

    $copy = Exam::query()->whereKeyNot($exam->id)->latest('id')->firstOrFail();
    expect($copy->status)->toBe(ExamStatus::Draft)
        ->and($copy->questions()->count())->toBe(1)
        ->and($exam->fresh()->status)->toBe(ExamStatus::Closed);
});

it('tabel Ujian punya kolom Aksi dan label sel untuk tampilan kartu di HP', function () {
    Exam::factory()->create(['created_by' => $this->guru->id]);
    $this->actingAs($this->guru);

    Livewire::test(ListExams::class)
        ->assertSee('Aksi')
        ->assertSeeHtml('data-label="Kelas"')
        ->assertSeeHtml('data-label="Sudah kumpul"');

    // Tombol × drawer sidebar ada di kerangka panel (render hook).
    $this->get(ExamResource::getUrl('index'))->assertOk()->assertSee('Tutup menu');
});

it('klik baris di tabel Ujian mengikuti status: draf → editor, siap/dibuka → monitor, ditutup → hasil', function () {
    $mine = ['created_by' => $this->guru->id];
    $draft = Exam::factory()->create($mine);
    $ready = Exam::factory()->ready()->create($mine);
    $open = Exam::factory()->open()->create($mine);
    $closed = Exam::factory()->create([...$mine, 'status' => ExamStatus::Closed]);
    $archived = Exam::factory()->create([...$mine, 'status' => ExamStatus::Archived]);

    $this->actingAs($this->guru);
    expect(ExamsTable::recordUrl($draft))->toBe(ExamResource::getUrl('edit', ['record' => $draft]))
        ->and(ExamsTable::recordUrl($ready))->toBe(ExamResource::getUrl('monitor', ['record' => $ready]))
        ->and(ExamsTable::recordUrl($open))->toBe(ExamResource::getUrl('monitor', ['record' => $open]))
        ->and(ExamsTable::recordUrl($closed))->toBe(ExamResource::getUrl('results', ['record' => $closed]))
        ->and(ExamsTable::recordUrl($archived))->toBe(ExamResource::getUrl('results', ['record' => $archived]));

    // Pengawas yang bukan pembuat tidak boleh mengedit draf: baris draf tidak bisa diklik.
    $supervised = Exam::factory()->create();
    $supervised->supervisors()->attach($this->guru);
    expect(ExamsTable::recordUrl($supervised))->toBeNull();

    Livewire::test(ListExams::class)
        ->assertSeeHtml('href="'.ExamResource::getUrl('results', ['record' => $closed]).'"');
});

it('daftar kelas menghitung siswa aktif saja', function () {
    $cohort = Cohort::factory()->create();
    Student::factory()->count(2)->create(['cohort_id' => $cohort->id]);
    Student::factory()->create(['cohort_id' => $cohort->id])->forceFill(['is_active' => false])->save();

    $this->actingAs($this->guru);
    Livewire::test(ListCohorts::class)
        ->assertTableColumnStateSet('students_count', 2, $cohort);
});
