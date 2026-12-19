<?php

use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Exam;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/** DECISIONS #24: MFA opsional per akun pengajar; admin selalu wajib MFA. */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->admin = User::factory()->admin()->withMfa()->create();
});

it('pengajar dengan MFA dinonaktifkan bisa masuk panel tanpa mengatur MFA', function () {
    $guru = User::factory()->create();
    $guru->forceFill(['mfa_required' => false])->save();

    $this->actingAs($guru)->get(ExamResource::getUrl('index'))->assertOk();
    // Rute di luar tata letak panel memakai middleware yang sama.
    $this->actingAs($guru)->get(route('filament.guru.exams.preview', Exam::factory()->create(['created_by' => $guru->id])))
        ->assertOk();
});

it('admin tetap wajib MFA walau kolomnya dimatikan', function () {
    $admin = User::factory()->admin()->create();
    $admin->forceFill(['mfa_required' => false])->save();

    expect($admin->requiresMfa())->toBeTrue();
    $this->actingAs($admin)->get(ExamResource::getUrl('index'))
        ->assertRedirect(route('filament.guru.auth.multi-factor-authentication.set-up-required'));
});

it('mfa_required tidak bisa diisi lewat mass assignment', function () {
    $data = ['name' => 'X', 'email' => 'x@y.test', 'password' => 'kata-sandi-1234', 'mfa_required' => false];

    // Lokal/test: Eloquent ketat menolak kolom yang tidak fillable.
    expect(fn () => new User($data))->toThrow(MassAssignmentException::class);

    // Produksi: kolomnya dibuang diam-diam.
    Model::preventSilentlyDiscardingAttributes(false);
    expect((new User($data))->mfa_required)->toBeTrue();
});

it('admin menonaktifkan MFA pengajar dengan alasan: autentikator dihapus dan tercatat', function () {
    $guru = User::factory()->withMfa()->create();
    $guru->saveAppAuthenticationRecoveryCodes(['kode-1', 'kode-2']);

    Livewire::actingAs($this->admin)->test(ManageUsers::class)
        ->callTableAction('disableMfa', $guru, data: ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required']);
    expect($guru->fresh()->mfa_required)->toBeTrue();

    Livewire::actingAs($this->admin)->test(ManageUsers::class)
        ->callTableAction('disableMfa', $guru, data: ['reason' => 'Repot memasukkan kode setiap login'])
        ->assertHasNoTableActionErrors();

    $guru->refresh();
    expect($guru->mfa_required)->toBeFalse()
        ->and($guru->app_authentication_secret)->toBeNull()
        ->and($guru->app_authentication_recovery_codes)->toBeNull();
    $log = Activity::where('event', 'user.mfa_disabled')->sole();
    expect($log->causer_id)->toBe($this->admin->id)
        ->and($log->subject_id)->toBe($guru->id)
        ->and($log->properties['reason'])->toBe('Repot memasukkan kode setiap login');

    // Diwajibkan lagi: login berikutnya harus mengatur MFA.
    Livewire::actingAs($this->admin)->test(ManageUsers::class)->callTableAction('requireMfa', $guru);
    expect($guru->fresh()->mfa_required)->toBeTrue()
        ->and(Activity::where('event', 'user.mfa_required')->count())->toBe(1);
    $this->actingAs($guru->fresh())->get(ExamResource::getUrl('index'))
        ->assertRedirect(route('filament.guru.auth.multi-factor-authentication.set-up-required'));
});

it('opsi menonaktifkan MFA tidak tersedia untuk akun admin dan akun sendiri', function () {
    $otherAdmin = User::factory()->admin()->withMfa()->create();

    Livewire::actingAs($this->admin)->test(ManageUsers::class)
        ->assertTableActionHidden('disableMfa', $otherAdmin)
        ->assertTableActionHidden('disableMfa', $this->admin);
});

it('pengajar tidak bisa membuka menu Akun guru', function () {
    $guru = User::factory()->withMfa()->create();

    $this->actingAs($guru)->get(UserResource::getUrl('index'))->assertForbidden();
});
