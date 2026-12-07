<?php

use App\Enums\GradingStatus;
use App\Models\Exam;
use App\Models\Question;
use App\Services\ScoringService;

beforeEach(function () {
    $this->exam = Exam::factory()->ready()->create();
    $mk = fn (float $points, int $order) => Question::factory()->mcq(4, 0)
        ->create(['exam_id' => $this->exam->id, 'points' => $points, 'sort_order' => $order])
        ->load('options');
    $this->q1 = $mk(1, 1);
    $this->q2 = $mk(1, 2);
    $this->q3 = $mk(2, 3);
    // Blok info tidak dinilai dan tidak menambah total poin.
    Question::factory()->info()->create(['exam_id' => $this->exam->id, 'sort_order' => 0]);
    [$this->session] = startedSession($this->exam);
});

it('memberi 100 kalau semua benar', function () {
    answer($this->session, $this->q1, 0);
    answer($this->session, $this->q2, 0);
    answer($this->session, $this->q3, 0);

    expect(app(ScoringService::class)->score($this->session))->toBe(100.0)
        ->and($this->session->fresh()->grading_status)->toBe(GradingStatus::AutoGraded);
});

it('memberi 0 kalau semua salah', function () {
    answer($this->session, $this->q1, 1);
    answer($this->session, $this->q2, 2);
    answer($this->session, $this->q3, 3);

    expect(app(ScoringService::class)->score($this->session))->toBe(0.0);
    expect($this->session->answers()->where('is_correct', true)->count())->toBe(0);
});

it('menghitung sebagian benar dengan bobot berbeda', function () {
    // benar: q1 (1) + q3 (2) = 3 dari total 4
    answer($this->session, $this->q1, 0);
    answer($this->session, $this->q2, 1);
    answer($this->session, $this->q3, 0);

    expect(app(ScoringService::class)->score($this->session))->toBe(75.0);
    expect((float) $this->session->answers()->where('question_id', $this->q3->id)->value('points_awarded'))->toBe(2.0);
});

it('menghitung soal yang tidak dijawab sebagai nol tapi tetap masuk total', function () {
    answer($this->session, $this->q1, 0);

    expect(app(ScoringService::class)->score($this->session))->toBe(25.0);
});

it('membulatkan ke dua desimal', function () {
    $exam = Exam::factory()->ready()->create();
    $qs = collect(range(1, 3))->map(fn ($i) => Question::factory()->mcq()
        ->create(['exam_id' => $exam->id, 'sort_order' => $i])->load('options'));
    [$session] = startedSession($exam);
    answer($session, $qs[0], 0);

    expect(app(ScoringService::class)->score($session))->toBe(33.33);
});

it('menilai soal benar/salah seperti pilihan ganda', function () {
    $exam = Exam::factory()->ready()->create();
    $tf = Question::factory()->trueFalse(answerIsTrue: false)->create(['exam_id' => $exam->id])->load('options');
    [$session] = startedSession($exam);
    answer($session, $tf, 1); // "Salah"

    expect(app(ScoringService::class)->score($session))->toBe(100.0);
});

it('memberi 0 tanpa error kalau ujian tidak punya soal bernilai', function () {
    $exam = Exam::factory()->ready()->create();
    Question::factory()->info()->create(['exam_id' => $exam->id]);
    [$session] = startedSession($exam);

    expect(app(ScoringService::class)->score($session))->toBe(0.0);
});

it('nilai akhir remedial: maksimal 60, tidak pernah menurunkan nilai ujian pertama (DECISIONS #41)', function (?float $main, ?float $remedial, ?float $final) {
    expect(app(ScoringService::class)->finalScore($main, $remedial))->toBe($final);
})->with([
    'tanpa remedial' => [45.0, null, 45.0],
    'remedial tinggi dibatasi 60' => [40.0, 90.0, 60.0],
    'remedial tepat 60' => [40.0, 60.0, 60.0],
    'remedial di bawah 60, lebih tinggi dari pertama' => [40.0, 55.5, 55.5],
    'remedial lebih rendah: tetap nilai pertama' => [40.0, 30.0, 40.0],
    'nilai pertama di atas 60 tidak turun' => [65.0, 90.0, 65.0],
    'tidak hadir' => [null, null, null],
]);
