<?php

use App\Enums\DeviceRequestStatus;
use App\Enums\LockReason;
use App\Enums\SessionStatus;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Filament\Resources\Exams\Pages\StudentDetail;
use App\Models\DeviceRequest;
use App\Models\Exam;
use App\Models\LockEvent;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Services\IntegrityService;
use App\Support\ExamDeviceCookie;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-21 01:00:00');
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id, 'duration_minutes' => 60]);
    $this->q = Question::factory()->mcq()->create(['exam_id' => $this->exam->id])->load('options');
    $this->student = Student::factory()->create(['cohort_id' => $this->exam->cohort_id, 'name' => 'Hasan']);
    [$this->session, $this->token] = app(ExamLifecycle::class)->join($this->exam, $this->student, null, 'Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile');
    app(ExamLifecycle::class)->start($this->exam);
    $this->session->refresh();
    $this->integrity = app(IntegrityService::class);
});

it('browser melapor pemicu kunci: sesi terkunci, tercatat, dan simpan jawaban ditolak 423', function () {
    asDevice($this->session, $this->token)
        ->postJson(route('student.exam.lock', $this->session), ['reason' => 'tab_hidden', 'client_time' => '2026-11-21T09:00:00+08:00'])
        ->assertOk()->assertJson(['status' => 'locked']);

    $event = LockEvent::sole();
    expect($this->session->fresh())->status->toBe(SessionStatus::Locked)->lock_count->toBe(1)
        ->and($event->reason)->toBe(LockReason::TabHidden)
        ->and($event->client_meta['client_time'])->toBe('2026-11-21T09:00:00+08:00');

    asDevice($this->session, $this->token)->postJson(route('student.exam.answers', $this->session), [
        'answers' => [['question_id' => $this->q->id, 'option_id' => $this->q->options[0]->id]],
    ])->assertStatus(423);

    // Laporan kedua saat sudah terkunci tidak membuat kunci baru (idempoten).
    asDevice($this->session, $this->token)->postJson(route('student.exam.lock', $this->session), ['reason' => 'window_blur'])->assertOk();
    expect(LockEvent::count())->toBe(1)->and($this->session->fresh()->lock_count)->toBe(1);
});

it('browser tidak bisa mengirim alasan kunci khusus server', function () {
    asDevice($this->session, $this->token)
        ->postJson(route('student.exam.lock', $this->session), ['reason' => 'manual'])->assertUnprocessable();
    expect(LockEvent::count())->toBe(0);
});

it('tidak mengunci kalau kunci layar dinonaktifkan untuk ujian itu', function () {
    $this->exam->update(['lock_enabled' => false]);

    asDevice($this->session, $this->token)
        ->postJson(route('student.exam.lock', $this->session), ['reason' => 'tab_hidden'])->assertJson(['status' => 'active']);
});

it('siswa mengirim alasan (S-05) dan pengawas membukanya; waktu tetap berjalan', function () {
    $this->integrity->lock($this->session, LockReason::FullscreenExit);
    $deadline = $this->session->fresh()->deadline_at;

    asDevice($this->session, $this->token)->postJson(route('student.exam.note', $this->session), ['note' => 'abc'])->assertUnprocessable();
    asDevice($this->session, $this->token)->postJson(route('student.exam.note', $this->session), ['note' => 'Tidak sengaja tekan tombol kembali'])->assertOk();
    expect(LockEvent::sole()->student_note)->toBe('Tidak sengaja tekan tombol kembali');

    $this->actingAs($this->guru);
    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->assertSee('Terkunci · ')
        ->callAction('unlock', arguments: ['session' => $this->session->id]);

    $event = LockEvent::sole();
    expect($this->session->fresh())->status->toBe(SessionStatus::Active)->deadline_at->toEqual($deadline)
        ->and($event->unlocked_by)->toBe($this->guru->id)
        ->and(Activity::where('event', 'session.unlocked')->count())->toBe(1);
});

it('pengajar yang bukan pengawas tidak bisa membuka kunci (SECURITY §17)', function () {
    $this->integrity->lock($this->session, LockReason::TabHidden);
    $other = User::factory()->withMfa()->create();
    $this->actingAs($other);

    expect($this->get(ExamResource::getUrl('monitor', ['record' => $this->exam]))->status())->toBeIn([403, 404])
        ->and($this->get(ExamResource::getUrl('student', ['record' => $this->exam, 'session' => $this->session->id]))->status())->toBeIn([403, 404])
        ->and($this->session->fresh()->status)->toBe(SessionStatus::Locked);
});

it('tambah waktu saat terkunci tercatat di kunci itu dan tampil di log G-09', function () {
    $this->integrity->lock($this->session, LockReason::TabHidden);
    $this->integrity->submitNote($this->session->fresh(), 'Ada telepon masuk dari orang tua');
    app(ExamLifecycle::class)->addExtraMinutes($this->session->fresh(), 5);
    $this->actingAs($this->guru);
    $this->integrity->unlock($this->session->fresh(), $this->guru);

    expect(LockEvent::sole()->extra_minutes_granted)->toBe(5);

    Livewire::test(StudentDetail::class, ['record' => $this->exam->getRouteKey(), 'session' => $this->session->id])
        ->assertSee('Masuk dari HP (Chrome Android)')
        ->assertSee('Mulai mengerjakan')
        ->assertSee('Terkunci — tab tersembunyi')
        ->assertSee('Alasan: “Ada telepon masuk dari orang tua”', false)
        ->assertSee('Dibuka oleh '.$this->guru->name.' · +5 menit')
        ->assertSee('Log tidak bisa diubah guru.');
});

it('G-09 menolak sesi dari ujian lain (scoped binding)', function () {
    $other = Exam::factory()->ready()->create();
    [$foreign] = startedSession($other);
    $this->actingAs($this->guru);

    $this->get(ExamResource::getUrl('student', ['record' => $this->exam, 'session' => $foreign->id]))->assertNotFound();
});

it('membuka semua yang terkunci sekaligus', function () {
    $s2 = Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
    [$second] = app(ExamLifecycle::class)->join($this->exam->fresh(), $s2);
    $this->integrity->lock($this->session, LockReason::TabHidden);
    $this->integrity->lock($second, LockReason::WindowBlur);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->assertSee('Buka semua yang terkunci (2)')
        ->callAction('unlockAll');

    expect($this->exam->sessions()->where('status', SessionStatus::Locked)->count())->toBe(0);
});

it('memilih nama yang sedang dipakai: sesi terkunci second_device, menunggu izin (GUIDE §12)', function () {
    $this->post('/masuk', ['code' => $this->exam->access_token]);
    $response = $this->post('/masuk/nama', ['student_id' => $this->student->id]);

    $response->assertRedirect(route('student.waiting', $this->exam));
    $request = DeviceRequest::sole();
    expect($request->status)->toBe(DeviceRequestStatus::Pending)
        ->and($this->session->fresh()->status)->toBe(SessionStatus::Locked)
        ->and(LockEvent::sole()->reason)->toBe(LockReason::SecondDevice);

    // Perangkat baru belum bisa membuka soal.
    [, $newToken] = explode('|', $response->getCookie(ExamDeviceCookie::name($this->exam->id))->getValue(), 2);
    asDevice($this->session, $newToken)->getJson(route('student.exam.questions', $this->session))->assertForbidden();
    asDevice($this->session, $newToken)->getJson(route('student.waiting.status', $this->exam))->assertJson(['status' => 'pending']);

    // Pengawas mengizinkan: perangkat baru mengambil alih, perangkat lama tertolak.
    $this->actingAs($this->guru);
    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->assertSee('Minta pindah perangkat')
        ->callAction('approveDevice', arguments: ['request' => $request->id]);
    auth()->logout();

    expect($this->session->fresh()->status)->toBe(SessionStatus::Active);
    asDevice($this->session, $newToken)->getJson(route('student.exam.questions', $this->session))->assertOk();
    asDevice($this->session, $this->token)->getJson(route('student.exam.questions', $this->session))->assertForbidden();
});

it('menolak permintaan pindah perangkat melepas kunci second_device; perangkat asal lanjut', function () {
    [$request] = $this->integrity->requestDevice($this->session, null, null);
    $this->actingAs($this->guru);

    $this->integrity->rejectDevice($request, $this->guru);

    expect($request->fresh()->status)->toBe(DeviceRequestStatus::Rejected)
        ->and($this->session->fresh()->status)->toBe(SessionStatus::Active);
    asDevice($this->session, $this->token)->getJson(route('student.exam.questions', $this->session))->assertOk();
});

it('aksi Izinkan menolak permintaan dari ujian lain (IDOR)', function () {
    $other = Exam::factory()->ready()->create();
    [$foreign] = startedSession($other);
    [$foreignRequest] = $this->integrity->requestDevice($foreign, null, null);
    $this->actingAs($this->guru);

    try {
        Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
            ->callAction('approveDevice', arguments: ['request' => $foreignRequest->id]);
    } catch (Throwable) {
        // abort(404) di onDeviceRequest
    }

    expect($foreignRequest->fresh()->status)->toBe(DeviceRequestStatus::Pending)
        ->and($foreign->fresh()->device_token_hash)->not->toBe($foreignRequest->fresh()->device_token_hash);
});

it('membuka kunci setelah deadline tidak menghidupkan sesi; langsung dikumpulkan otomatis', function () {
    $this->integrity->lock($this->session, LockReason::TabHidden);
    CarbonImmutable::setTestNow('2026-11-21 02:00:00');

    expect(fn () => $this->integrity->unlock($this->session->fresh(), $this->guru))->toThrow(InvalidArgumentException::class, 'Waktu siswa ini sudah habis');
    expect($this->session->fresh()->status)->toBe(SessionStatus::Expired);
});

it('klik nama siswa di G-08 menampilkan detailnya di panel kanan tanpa pindah halaman', function () {
    Student::factory()->create(['cohort_id' => $this->exam->cohort_id, 'name' => 'Belum Datang']);
    $this->integrity->lock($this->session, LockReason::TabHidden);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->assertSeeHtml('wire:click="selectSession('.$this->session->id.')"')
        ->assertDontSeeHtml('title="Lihat detail Belum Datang"')
        ->assertDontSee('Log kejadian')
        ->call('selectSession', $this->session->id)
        ->assertNoRedirect()
        ->assertSet('selectedSession', $this->session->id)
        ->assertSee('Detail siswa')
        ->assertSee('Log kejadian')
        ->assertSee('Terkunci — tab tersembunyi')
        ->call('closeDetail')
        ->assertDontSee('Log kejadian');
});

it('panel detail G-08 tidak menampilkan sesi dari ujian lain (IDOR)', function () {
    $other = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    $s = Student::factory()->create(['cohort_id' => $other->cohort_id, 'name' => 'Orang Lain']);
    [$foreign] = app(ExamLifecycle::class)->join($other, $s);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->call('selectSession', $foreign->id)
        ->assertDontSee('Orang Lain')
        ->assertDontSee('Log kejadian')
        ->assertSet('selectedSession', null);
});

it('aksi dari panel detail G-08 berlaku untuk sesi yang dipilih', function () {
    $this->integrity->lock($this->session, LockReason::TabHidden);
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->call('selectSession', $this->session->id)
        ->callAction('unlock', arguments: ['session' => $this->session->id])
        ->callAction('addFive', arguments: ['session' => $this->session->id]);

    $this->session->refresh();
    expect($this->session->status)->toBe(SessionStatus::Active)
        ->and($this->session->extra_minutes)->toBe(5);
});

it('G-08 di HP: kartu "Perlu tindakan" menampilkan jenis kejadian, pesan siswa, dan tombol Buka kunci', function () {
    $this->integrity->lock($this->session, LockReason::FullscreenExit);
    $this->integrity->submitNote($this->session->fresh(), 'HP saya tertekan tombol kembali');
    $this->actingAs($this->guru);

    Livewire::test(MonitorExam::class, ['record' => $this->exam->getRouteKey()])
        ->assertSeeHtml('class="md:hidden ik-mlist"')
        ->assertSee('Perlu tindakan (1)')
        ->assertSee('keluar layar penuh')
        ->assertSee('HP saya tertekan tombol kembali')
        ->assertSeeHtml('wire:key="m-act-'.$this->session->id.'"')
        ->callAction('unlock', arguments: ['session' => $this->session->id])
        ->assertDontSee('Perlu tindakan (1)');

    expect($this->session->fresh()->status)->toBe(SessionStatus::Active);
});
