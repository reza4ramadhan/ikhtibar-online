<?php

use App\Enums\ExamStatus;
use App\Enums\UserRole;
use App\Filament\Pages\KelasSiswa;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\CreateExam;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Filament\Resources\Exams\Pages\ExamResults;
use App\Filament\Resources\Exams\Pages\ListExams;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/** DECISIONS #32: Pengawas Umum. */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->pengawas = User::factory()->pengawas()->create();
    $this->other = User::factory()->withMfa()->create();
});

it('masuk panel tanpa MFA', function () {
    expect($this->pengawas->requiresMfa())->toBeFalse();

    $this->actingAs($this->pengawas)->get(ExamResource::getUrl('index'))->assertOk();
});

it('melihat dan mengawasi ujian orang lain yang lobinya dibuka, tapi tidak draf orang lain', function () {
    $draft = Exam::factory()->create(['created_by' => $this->other->id]);
    $ready = Exam::factory()->ready()->create(['created_by' => $this->other->id]);
    $open = Exam::factory()->open()->create(['created_by' => $this->other->id]);
    $own = Exam::factory()->create(['created_by' => $this->pengawas->id]);
    $this->actingAs($this->pengawas);

    Livewire::test(ListExams::class)->assertCanSeeTableRecords([$ready, $open, $own])
        ->assertCanNotSeeTableRecords([$draft]);

    expect(Gate::allows('view', $draft))->toBeFalse()
        ->and(Gate::allows('supervise', $draft))->toBeFalse()
        ->and(Gate::allows('view', $ready))->toBeTrue()
        ->and(Gate::allows('supervise', $open))->toBeTrue();

    // Soal ujian orang lain hanya dibaca lewat pratinjau, tidak di editor.
    $this->get(route('filament.guru.exams.preview', $draft))->assertForbidden();
    $this->get(route('filament.guru.exams.preview', $ready))->assertOk();
    $this->get(ExamResource::getUrl('questions', ['record' => $ready]))->assertForbidden();
    $this->get(ExamResource::getUrl('edit', ['record' => $ready]))->assertForbidden();
    expect(Gate::allows('update', $ready))->toBeFalse();
});

it('memulai dan mengakhiri ujian milik pengajar lain', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->other->id]);
    Question::withoutEditGuard(fn () => Question::factory()->mcq()->create(['exam_id' => $exam->id]));
    startedSession(Exam::factory()->ready()->create()); // sesi ujian lain, tidak tersentuh
    $this->actingAs($this->pengawas);

    Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()])->callAction('start');
    expect($exam->fresh()->status)->toBe(ExamStatus::Open);

    Livewire::test(MonitorExam::class, ['record' => $exam->getRouteKey()])->callAction('close');
    expect($exam->fresh()->status)->toBe(ExamStatus::Closed);
});

it('tidak bisa membuka lobi atau memperbaiki nilai ujian orang lain', function () {
    $ready = Exam::factory()->ready()->create(['created_by' => $this->other->id]);
    $closed = Exam::factory()->status(ExamStatus::Closed)->create(['created_by' => $this->other->id]);
    $this->actingAs($this->pengawas);

    Livewire::test(MonitorExam::class, ['record' => $ready->getRouteKey()])->assertActionHidden('backToDraft');
    // Hasil bisa dilihat, tapi Perbaiki nilai/kunci, Rilis, dan Buka ulang tertutup.
    $page = Livewire::test(ExamResults::class, ['record' => $closed->getRouteKey()])->assertOk()
        ->assertActionHidden('release')->assertActionHidden('reopen');
    expect($page->instance()->canEdit())->toBeFalse();
});

it('membuat ujian sendiri lalu mengedit soalnya', function () {
    $this->actingAs($this->pengawas);
    $subject = Subject::factory()->create();
    $cohort = Cohort::factory()->create();

    Livewire::test(CreateExam::class)->fillForm([
        'subject_id' => $subject->id,
        'exam_label' => 'UTS',
        'cohort_id' => $cohort->id,
        'duration_minutes' => 60,
    ])->call('create')->assertHasNoFormErrors();

    $exam = Exam::query()->sole();
    expect($exam->created_by)->toBe($this->pengawas->id)
        ->and(Gate::allows('update', $exam))->toBeTrue();

    Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()])->assertOk();
});

it('tidak bisa mengelola kelas dan siswa', function () {
    $this->actingAs($this->pengawas);

    expect(KelasSiswa::canAccess())->toBeFalse()
        ->and(Gate::allows('create', Cohort::class))->toBeFalse()
        ->and(Gate::allows('update', Cohort::factory()->create()))->toBeFalse();
    $this->get(KelasSiswa::getUrl())->assertForbidden();
});

it('melihat gambar soal ujian yang boleh ia lihat walau tanpa MFA', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->other->id]);
    $draft = Exam::factory()->create(['created_by' => $this->other->id]);
    $file = str_repeat('b', 40).'.png';
    Storage::disk('local')->put("soal/{$exam->id}/{$file}", 'PNG');
    Storage::disk('local')->put("soal/{$draft->id}/{$file}", 'PNG');

    $this->actingAs($this->pengawas)->get("/media/soal/{$exam->id}/{$file}")->assertOk();
    $this->actingAs($this->pengawas)->get("/media/soal/{$draft->id}/{$file}")->assertNotFound();
});

it('admin membuat akun Pengawas Umum tanpa MFA, lalu bisa mewajibkannya; semuanya tercatat', function () {
    $admin = User::factory()->admin()->withMfa()->create();

    Livewire::actingAs($admin)->test(ManageUsers::class)->callAction('create', data: [
        'name' => 'Ustadz Pengawas', 'email' => 'pengawas@demo.test', 'role' => UserRole::Pengawas->value,
        'is_active' => true, 'password' => 'Kata-Sandi-Panjang-2026!',
    ])->assertHasNoActionErrors();

    $user = User::where('email', 'pengawas@demo.test')->sole();
    expect($user->role)->toBe(UserRole::Pengawas)
        ->and($user->mfa_required)->toBeFalse()
        ->and(Activity::where('event', 'user.created')->where('subject_id', $user->id)->count())->toBe(1)
        ->and(Activity::where('event', 'user.mfa_disabled')->where('subject_id', $user->id)->count())->toBe(1);

    Livewire::actingAs($admin)->test(ManageUsers::class)->callTableAction('requireMfa', $user);
    expect($user->fresh()->requiresMfa())->toBeTrue();
});

it('mengganti peran mengembalikan MFA ke bawaan peran baru dan tercatat', function () {
    $admin = User::factory()->admin()->withMfa()->create();
    $guru = User::factory()->withMfa()->create();

    Livewire::actingAs($admin)->test(ManageUsers::class)
        ->callTableAction('edit', $guru, data: ['role' => UserRole::Pengawas->value])->assertHasNoTableActionErrors();
    $guru->refresh();
    expect($guru->role)->toBe(UserRole::Pengawas)
        ->and($guru->mfa_required)->toBeFalse()
        ->and($guru->app_authentication_secret)->toBeNull();
    $log = Activity::where('event', 'user.role_changed')->sole();
    expect($log->properties['old'])->toBe('pengajar')->and($log->properties['new'])->toBe('pengawas');

    Livewire::actingAs($admin)->test(ManageUsers::class)
        ->callTableAction('edit', $guru, data: ['role' => UserRole::Pengajar->value])->assertHasNoTableActionErrors();
    expect($guru->fresh()->mfa_required)->toBeTrue();
});
