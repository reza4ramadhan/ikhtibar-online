<?php

use App\Enums\DeviceRequestStatus;
use App\Enums\SessionStatus;
use App\Models\DeviceRequest;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;

it('menampilkan halaman masuk dengan CSP ketat dan header keamanan', function () {
    $this->get('/masuk')
        ->assertOk()
        ->assertSee('Masuk ujian')
        ->assertSee('Ujian bukan sekadar mengukur apa yang telah kita ketahui')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy');

    $csp = $this->get('/masuk')->headers->get('Content-Security-Policy');
    expect($csp)->toContain("script-src 'self'")
        ->and($csp)->not->toContain('unsafe-eval')
        ->and($csp)->not->toContain('unsafe-inline')
        ->and($csp)->toContain("frame-ancestors 'none'");
});

it('halaman masuk punya tautan ke panel guru', function () {
    $this->get('/masuk')->assertOk()
        ->assertSee('Masuk sebagai guru')
        ->assertSee('href="'.url('/guru').'"', false);
});

it('mengarahkan kode yang benar ke daftar nama', function () {
    $exam = Exam::factory()->ready()->create();

    $this->post('/masuk', ['code' => strtolower($exam->access_token)])
        ->assertRedirect(route('student.names'));
});

it('menolak kode yang salah dengan pesan generik', function () {
    Exam::factory()->create(['access_token' => 'ABCDEF']); // masih draf

    $this->from('/masuk')->post('/masuk', ['code' => 'ABCDEF'])
        ->assertRedirect('/masuk')
        ->assertSessionHasErrors(['code' => 'Kode ujian tidak berlaku atau pintu masuk sudah ditutup.']);
});

it('membatasi percobaan kode per session browser', function () {
    // Bawa cookie session antar-request seperti browser sungguhan.
    $sessionId = $this->get('/masuk')->getCookie(config('session.cookie'))->getValue();

    foreach (range(1, 10) as $i) {
        $this->withCookie(config('session.cookie'), $sessionId)
            ->post('/masuk', ['code' => 'ZZZZZ'.$i])->assertRedirect();
    }

    $this->withCookie(config('session.cookie'), $sessionId)
        ->post('/masuk', ['code' => 'ZZZZZZ'])->assertTooManyRequests();

    // Browser lain di WiFi yang sama (IP sama) tidak ikut terblokir.
    $this->flushSession();
    $this->withCookie(config('session.cookie'), 'session-lain')
        ->post('/masuk', ['code' => 'ZZZZZZ'])->assertRedirect();
});

it('tidak membuka daftar nama tanpa kode yang valid', function () {
    $this->get('/masuk/nama')->assertRedirect(route('student.enter'));
});

it('menampilkan nama siswa tanpa nomor induk dan menandai nama yang dipakai', function () {
    [$exam, $taken] = readyExamWithStudent();
    $free = Student::factory()->create(['cohort_id' => $exam->cohort_id, 'roll_number' => 99, 'name' => 'Yunus']);
    Student::factory()->create(['cohort_id' => $exam->cohort_id, 'name' => 'Nonaktif', 'is_active' => false]);
    app(ExamLifecycle::class)->join($exam, $taken);

    $this->post('/masuk', ['code' => $exam->access_token]);

    $this->get('/masuk/nama')
        ->assertOk()
        ->assertSee('99 – Yunus')
        ->assertSee('sedang dipakai')
        ->assertDontSee('Nonaktif')
        ->assertDontSee($free->student_number)
        ->assertDontSee($taken->student_number);
});

it('membuat sesi dan cookie perangkat saat siswa memilih nama', function () {
    [$exam, $student] = readyExamWithStudent();
    $this->post('/masuk', ['code' => $exam->access_token]);

    $response = $this->post('/masuk/nama', ['student_id' => $student->id]);

    $session = ExamSession::sole();
    $response->assertRedirect(route('student.exam', $session))
        ->assertCookie(ExamDeviceCookie::name($exam->id));

    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === ExamDeviceCookie::name($exam->id));
    expect($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('strict')
        ->and($session->status)->toBe(SessionStatus::Waiting);
});

it('nama yang sudah dipakai tidak membuat sesi kedua; perangkat baru harus menunggu izin pengawas', function () {
    [$exam, $student] = readyExamWithStudent();
    app(ExamLifecycle::class)->join($exam, $student);
    $this->post('/masuk', ['code' => $exam->access_token]);

    $this->post('/masuk/nama', ['student_id' => $student->id])
        ->assertRedirect(route('student.waiting', $exam));

    expect(ExamSession::count())->toBe(1)
        ->and(DeviceRequest::sole()->status)->toBe(DeviceRequestStatus::Pending);
});

it('menolak siswa dari kelas lain walau id-nya dikirim manual', function () {
    [$exam] = readyExamWithStudent();
    $other = Student::factory()->create();
    $this->post('/masuk', ['code' => $exam->access_token]);

    $this->post('/masuk/nama', ['student_id' => $other->id])->assertSessionHasErrors('student_id');
    expect(ExamSession::count())->toBe(0);
});

it('melanjutkan sesi yang sudah ada kalau perangkat yang sama memasukkan kode lagi', function () {
    [$exam, $student] = readyExamWithStudent();
    [$session, $token] = app(ExamLifecycle::class)->join($exam, $student);

    asDevice($session, $token)->post('/masuk', ['code' => $exam->access_token])
        ->assertRedirect(route('student.exam', $session));
});

it('perangkat yang sudah punya sesi bisa kembali dengan kode setelah ujian ditutup, untuk melihat skor (DECISIONS #37)', function () {
    [$exam, $student] = readyExamWithStudent();
    [$session, $token] = app(ExamLifecycle::class)->join($exam, $student);
    app(ExamLifecycle::class)->close($exam->fresh());

    asDevice($session, $token)->post('/masuk', ['code' => strtolower($exam->access_token)])
        ->assertRedirect(route('student.exam', $session));

    // Tanpa cookie perangkat yang cocok, kode ujian yang ditutup tetap ditolak.
    $this->withCookie(ExamDeviceCookie::name($exam->id), $session->id.'|salah')
        ->post('/masuk', ['code' => $exam->access_token])->assertSessionHasErrors('code');
});

it('kode ujian draf tidak mengembalikan siapa pun', function () {
    $exam = Exam::factory()->create();
    $this->post('/masuk', ['code' => $exam->access_token])->assertSessionHasErrors('code');
});

it('browser yang tidak mengirim cookie sesi diberi tahu dengan jelas, bukan kembali ke halaman kosong (DECISIONS #28)', function () {
    $exam = Exam::factory()->ready()->create();

    // Token formulir dari halaman yang dibuka, tetapi sesinya tidak ikut terkirim (sesi baru, token lain).
    $this->withSession(['_token' => 'token-sesi-baru'])
        ->post('/masuk', ['_token' => 'token-dari-halaman', 'code' => $exam->access_token])
        ->assertRedirect(route('student.enter', ['cek' => 'cookie']))
        ->assertSessionMissing('student_entry_exam_id');

    $this->get(route('student.enter', ['cek' => 'cookie']))
        ->assertOk()
        ->assertSee('Browser ini tidak menyimpan cookie');
    expect($this->get('/masuk')->getContent())->toMatch('/data-cookie-warning\s+hidden/');
});

it('token formulir yang cocok dengan sesi lanjut ke daftar nama', function () {
    $exam = Exam::factory()->ready()->create();

    $this->withSession(['_token' => 'token-sama'])
        ->post('/masuk', ['_token' => 'token-sama', 'code' => $exam->access_token])
        ->assertRedirect(route('student.names'));
});
