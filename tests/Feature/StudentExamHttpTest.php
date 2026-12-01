<?php

use App\Enums\ExamStatus;
use App\Enums\ResultVisibility;
use App\Enums\SessionStatus;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-21 00:00:00');
    $this->exam = Exam::factory()->ready()->create(['duration_minutes' => 30]);
    $this->q1 = Question::factory()->mcq()->create([
        'exam_id' => $this->exam->id, 'sort_order' => 1, 'explanation' => 'PEMBAHASAN-RAHASIA',
    ])->load('options');
    $this->q2 = Question::factory()->trueFalse()->create(['exam_id' => $this->exam->id, 'sort_order' => 2])->load('options');
    $this->info = Question::factory()->info()->create(['exam_id' => $this->exam->id, 'sort_order' => 0]);
});

function save(array $session, array $answers)
{
    return asDevice(...$session)->postJson(route('student.exam.answers', $session[0]), ['answers' => $answers]);
}

it('menolak akses sesi tanpa cookie perangkat', function () {
    [$session] = startedSession($this->exam);

    $this->get(route('student.exam', $session))->assertForbidden();
    $this->getJson(route('student.exam.questions', $session))->assertForbidden();
});

it('menolak token perangkat sesi A untuk sesi B (IDOR)', function () {
    [$a, $tokenA] = startedSession($this->exam);
    [$b] = startedSession($this->exam);

    // Cookie A dengan id sesi B, dan cookie A dikirim ke URL B.
    $this->withCredentials()->withCookie(ExamDeviceCookie::name($this->exam->id), $b->id.'|'.$tokenA)
        ->getJson(route('student.exam.questions', $b))->assertForbidden();
    asDevice($a, $tokenA)->getJson(route('student.exam.questions', $b))->assertForbidden();
    asDevice($a, $tokenA)->postJson(route('student.exam.answers', $b), ['answers' => []])->assertForbidden();
});

it('menampilkan lobi dan tidak memberikan soal sebelum ujian dimulai', function () {
    $student = Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
    [$session, $token] = app(ExamLifecycle::class)->join($this->exam, $student);

    asDevice($session, $token)->get(route('student.exam', $session))
        ->assertOk()->assertSee('Menunggu pengawas memulai ujian');
    asDevice($session, $token)->getJson(route('student.exam.questions', $session))
        ->assertStatus(409)->assertJsonPath('status', 'waiting');
    asDevice($session, $token)->getJson(route('student.exam.status', $session))
        ->assertOk()->assertExactJsonStructure(['status', 'deadline_at', 'now'])
        ->assertJsonPath('status', 'waiting');
});

it('mengirim soal sesuai layout dengan bobot, tanpa kunci jawaban atau pembahasan', function () {
    $s = startedSession($this->exam);

    $response = asDevice(...$s)->getJson(route('student.exam.questions', $s[0]))->assertOk();

    expect($response->json('items.*.id'))->toBe($s[0]->layoutQuestionIds())
        ->and($response->json('items.0.type'))->toBe('info')
        ->and(array_keys($response->json('items.1')))->toBe(['id', 'type', 'body', 'points', 'options'])
        ->and(array_keys($response->json('items.1.options.0')))->toBe(['id', 'body'])
        ->and($response->getContent())->not->toContain('is_correct')
        ->and($response->getContent())->not->toContain('PEMBAHASAN-RAHASIA')
        ->and($response->getContent())->not->toContain('explanation');
});

it('menyimpan jawaban secara idempoten dan menilai saat dikumpulkan', function () {
    $s = startedSession($this->exam);
    $payload = [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 1000]];

    save($s, $payload)->assertOk();
    save($s, $payload)->assertOk();
    save($s, [['question_id' => $this->q2->id, 'option_id' => $this->q2->options[1]->id, 'flagged' => true]])->assertOk();

    expect($s[0]->answers()->count())->toBe(2)
        ->and($s[0]->answers()->where('question_id', $this->q2->id)->value('is_flagged'))->toBeTruthy();

    asDevice(...$s)->postJson(route('student.exam.submit', $s[0]))->assertOk();

    $session = $s[0]->fresh();
    expect($session->status)->toBe(SessionStatus::Submitted)
        ->and((float) $session->score)->toBe(50.0); // q1 benar, q2 salah ("Salah" padahal "Benar")
});

it('tidak menimpa jawaban yang lebih baru dengan kiriman lama', function () {
    $s = startedSession($this->exam);
    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[2]->id, 'client_saved_at' => 1_795_000_000_000 + 2000]]);
    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[1]->id, 'client_saved_at' => 1_795_000_000_000 + 1000]]);

    expect($s[0]->answers()->value('question_option_id'))->toBe($this->q1->options[2]->id);
});

it('menolak soal di luar layout, blok info, dan opsi dari soal lain', function (string $case) {
    $s = startedSession($this->exam);
    $foreign = Question::withoutEditGuard(fn () => Question::factory()->mcq()->create())->load('options');

    $answer = match ($case) {
        'soal lain' => ['question_id' => $foreign->id, 'option_id' => $foreign->options[0]->id],
        'blok info' => ['question_id' => $this->info->id, 'option_id' => null],
        'opsi soal lain' => ['question_id' => $this->q1->id, 'option_id' => $this->q2->options[0]->id],
    };

    save($s, [$answer])->assertStatus(422);
    expect($s[0]->answers()->count())->toBe(0);
})->with(['soal lain', 'blok info', 'opsi soal lain']);

it('menolak simpan dengan 423 saat sesi terkunci', function () {
    $s = startedSession($this->exam);
    $s[0]->status = SessionStatus::Locked;
    $s[0]->save();

    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id]])->assertStatus(423);
    asDevice(...$s)->get(route('student.exam', $s[0]))->assertOk();
});

it('menolak simpan dengan 410 setelah deadline dan mengumpulkan otomatis', function () {
    $s = startedSession($this->exam);
    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id]])->assertOk();

    CarbonImmutable::setTestNow('2026-11-21 00:30:00');

    save($s, [['question_id' => $this->q2->id, 'option_id' => $this->q2->options[0]->id]])->assertStatus(410);

    $session = $s[0]->fresh();
    expect($session->status)->toBe(SessionStatus::Expired)
        ->and($session->answers()->count())->toBe(1)
        ->and((float) $session->score)->toBe(50.0);
});

it('menolak simpan dengan 409 setelah dikumpulkan', function () {
    $s = startedSession($this->exam);
    asDevice(...$s)->postJson(route('student.exam.submit', $s[0]))->assertOk();

    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id]])->assertStatus(409);
    asDevice(...$s)->postJson(route('student.exam.submit', $s[0]))->assertStatus(409);
});

it('menyembunyikan skor sampai hasil dirilis', function () {
    $this->exam->update(['result_visibility' => ResultVisibility::Score]);
    $s = startedSession($this->exam);
    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id]]);
    asDevice(...$s)->postJson(route('student.exam.submit', $s[0]));

    asDevice(...$s)->get(route('student.exam', $s[0]))
        ->assertOk()->assertSee('Jawaban terkirim')->assertSee('setelah pengajar merilis hasil')
        ->assertSee('http-equiv="refresh"', false)->assertDontSee('50,00');

    $exam = $this->exam->fresh();
    $exam->status = ExamStatus::Closed;
    $exam->results_released_at = CarbonImmutable::now();
    $exam->save();

    asDevice(...$s)->get(route('student.exam', $s[0]))->assertSee('50,00')->assertDontSee('http-equiv="refresh"', false);
});

it('tidak memuat ulang S-06 kalau skor memang tidak ditampilkan', function () {
    $s = startedSession($this->exam);
    asDevice(...$s)->postJson(route('student.exam.submit', $s[0]));

    asDevice(...$s)->get(route('student.exam', $s[0]))
        ->assertSee('Tidak ditampilkan di aplikasi')->assertDontSee('http-equiv="refresh"', false);
});

it('membatasi polling status per sesi', function () {
    $s = startedSession($this->exam);
    foreach (range(1, 40) as $i) {
        asDevice(...$s)->getJson(route('student.exam.status', $s[0]))->assertOk();
    }

    asDevice(...$s)->getJson(route('student.exam.status', $s[0]))->assertTooManyRequests();
});

it('"Tutup soal yang sudah dijawab" ditegakkan di server', function () {
    $this->exam->update(['lock_answered_questions' => true]);
    $s = startedSession($this->exam);
    $q1 = $this->q1;
    $q2 = $this->q2;

    save($s, [['question_id' => $q1->id, 'option_id' => $q1->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 1000]])->assertOk();
    // Masih di soal 1: boleh mengganti jawaban.
    save($s, [['question_id' => $q1->id, 'option_id' => $q1->options[1]->id, 'client_saved_at' => 1_795_000_000_000 + 2000]])->assertOk();
    // Pindah ke soal 2 → soal 1 tertutup.
    save($s, [['question_id' => $q2->id, 'option_id' => $q2->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 3000]])->assertOk();

    save($s, [['question_id' => $q1->id, 'option_id' => $q1->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 4000]])
        ->assertStatus(409)->assertJson(['closed_question_id' => $q1->id]);
    // Menandai ragu-ragu tanpa mengubah jawaban tetap boleh.
    save($s, [['question_id' => $q1->id, 'option_id' => $q1->options[1]->id, 'flagged' => true, 'client_saved_at' => 1_795_000_000_000 + 5000]])->assertOk();

    expect($s[0]->answers()->where('question_id', $q1->id)->value('question_option_id'))->toBe($q1->options[1]->id);
    asDevice(...$s)->getJson(route('student.exam.questions', $s[0]))->assertJsonPath("answers.{$q1->id}.closed", true);
});

it('antrean offline: soal yang terakhir diubah dalam satu kiriman tetap terbuka', function () {
    $this->exam->update(['lock_answered_questions' => true]);
    $s = startedSession($this->exam);

    save($s, [
        ['question_id' => $this->q2->id, 'option_id' => $this->q2->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 2000],
        ['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id, 'client_saved_at' => 1_795_000_000_000 + 1000],
    ])->assertOk();

    expect($s[0]->answers()->whereNotNull('closed_at')->pluck('question_id')->all())->toBe([$this->q1->id]);
});

it('tetap menyimpan jawaban walau jam perangkat siswa ngawur (1970 / lewat 2038)', function () {
    $s = startedSession($this->exam);

    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[0]->id, 'client_saved_at' => 1000]])->assertOk();
    // 2049: lewat batas TIMESTAMP MySQL (2038) tetapi masuk akal → disimpan (kolom DATETIME).
    save($s, [['question_id' => $this->q2->id, 'option_id' => $this->q2->options[0]->id, 'client_saved_at' => 2_500_000_000_000]])->assertOk();
    // 2150: tidak masuk akal → diabaikan, jawaban tetap tersimpan.
    save($s, [['question_id' => $this->q1->id, 'option_id' => $this->q1->options[1]->id, 'client_saved_at' => 5_700_000_000_000]])->assertOk();

    expect($s[0]->answers()->count())->toBe(2)
        ->and($s[0]->answers()->where('question_id', $this->q1->id)->value('question_option_id'))->toBe($this->q1->options[1]->id)
        ->and($s[0]->answers()->whereNotNull('client_saved_at')->pluck('question_id')->all())->toBe([$this->q2->id]);
});

it('halaman ujian memasang pelindung salin/klik kanan pada pembungkus komponen (DECISIONS #29)', function () {
    $student = Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
    [$session, $token] = app(ExamLifecycle::class)->join($this->exam, $student);

    asDevice($session, $token)->get(route('student.exam', $session))
        ->assertOk()->assertSeeHtml('<div class="no-copy" x-data="examApp"');
});
