<?php

use App\Enums\ExamStatus;
use App\Enums\QuestionType;
use App\Enums\SessionStatus;
use App\Exceptions\QuestionLockedException;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Services\ExamQuestionWriter;
use App\Services\ExamReadiness;
use Spatie\Activitylog\Models\Activity;

function editorState(): array
{
    return [
        ['type' => 'info', 'body' => 'Petunjuk umum'],
        ['type' => 'mcq', 'body' => 'Makna tauhid rububiyah?', 'points' => 5, 'options' => [
            ['body' => 'A', 'is_correct' => false],
            ['body' => 'B', 'is_correct' => true],
            ['body' => 'C', 'is_correct' => false],
        ]],
        ['type' => 'true_false', 'body' => 'Syirik kecil membatalkan iman.', 'points' => 2, 'tf_answer' => 'false'],
    ];
}

beforeEach(function () {
    $this->author = User::factory()->create();
    $this->exam = Exam::factory()->create(['created_by' => $this->author->id]);
    Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
});

it('menyimpan soal dari editor termasuk kunci jawaban', function () {
    app(ExamQuestionWriter::class)->sync($this->exam, editorState(), $this->author);

    $qs = $this->exam->questions()->with('options')->get();
    expect($qs->pluck('type')->all())->toBe([QuestionType::Info, QuestionType::Mcq, QuestionType::TrueFalse])
        ->and((float) $qs[0]->points)->toBe(0.0)
        ->and($qs[1]->correctOption()->body)->toBe('B')
        ->and($qs[2]->options->pluck('body')->all())->toBe(['Benar', 'Salah'])
        ->and($qs[2]->correctOption()->body)->toBe('Salah');
});

it('memperbarui, mengurutkan ulang, dan menghapus soal sesuai state editor', function () {
    $writer = app(ExamQuestionWriter::class);
    $writer->sync($this->exam, editorState(), $this->author);
    $state = $writer->toState($this->exam);

    expect($state[2]['tf_answer'])->toBe('false')
        ->and(collect($state[1]['options'])->firstWhere('is_correct', true)['body'])->toBe('B');

    // Hapus info, pindahkan benar/salah ke depan, ubah kunci pilihan ganda, hapus satu opsi.
    $mcq = $state[1];
    $mcq['options'][0]['is_correct'] = true;
    $mcq['options'][1]['is_correct'] = false;
    unset($mcq['options'][2]);
    $writer->sync($this->exam, [$state[2], $mcq], $this->author);

    $qs = $this->exam->questions()->with('options')->get();
    expect($qs)->toHaveCount(2)
        ->and($qs[0]->type)->toBe(QuestionType::TrueFalse)
        ->and($qs[1]->id)->toBe($mcq['id'])
        ->and($qs[1]->options)->toHaveCount(2)
        ->and($qs[1]->correctOption()->body)->toBe('A');
});

it('menolak menyimpan soal setelah ujian dimulai', function () {
    $this->exam->status = ExamStatus::Open;
    $this->exam->save();

    app(ExamQuestionWriter::class)->sync($this->exam, editorState(), $this->author);
})->throws(QuestionLockedException::class);

it('melaporkan masalah kelengkapan per soal', function () {
    app(ExamQuestionWriter::class)->sync($this->exam, [
        ['type' => 'mcq', 'body' => 'Lengkap', 'points' => 1, 'options' => [['body' => 'a', 'is_correct' => true], ['body' => 'b']]],
        ['type' => 'mcq', 'body' => '', 'points' => 0, 'options' => [['body' => 'a'], ['body' => 'b']]],
        ['type' => 'mcq', 'body' => 'Dua kunci', 'points' => 1, 'options' => [['body' => 'a', 'is_correct' => true], ['body' => 'b', 'is_correct' => true]]],
        ['type' => 'mcq', 'body' => 'Satu opsi', 'points' => 1, 'options' => [['body' => 'a', 'is_correct' => true]]],
    ], $this->author);

    expect(app(ExamReadiness::class)->problems($this->exam))->toBe([
        'Soal 2 — belum ada teks soal',
        'Soal 2 — belum ada kunci jawaban',
        'Soal 2 — poin harus lebih dari 0',
        'Soal 3 — kunci jawaban lebih dari satu',
        'Soal 4 — kurang dari 2 opsi',
    ]);
});

it('hanya membuka lobi kalau ujian lengkap, dan mencatatnya di audit log', function () {
    $lifecycle = app(ExamLifecycle::class);
    expect(fn () => $lifecycle->openLobby($this->exam))->toThrow(InvalidArgumentException::class, 'Belum ada soal');

    app(ExamQuestionWriter::class)->sync($this->exam, editorState(), $this->author);
    $this->actingAs($this->author);
    $lifecycle->openLobby($this->exam);

    expect($this->exam->fresh()->status)->toBe(ExamStatus::Ready)
        ->and(Activity::where('event', 'exam.lobby_opened')->first())
        ->causer_id->toBe($this->author->id)
        ->subject_id->toBe($this->exam->id);
});

it('menduplikat ujian beserta soal dan kunci sebagai draf dengan kode baru', function () {
    app(ExamQuestionWriter::class)->sync($this->exam, editorState(), $this->author);
    $this->exam->status = ExamStatus::Closed;
    $this->exam->save();
    $other = User::factory()->create();

    $copy = app(ExamLifecycle::class)->duplicate($this->exam, $other);

    expect($copy->status)->toBe(ExamStatus::Draft)
        ->and($copy->created_by)->toBe($other->id)
        ->and($copy->access_token)->not->toBe($this->exam->access_token)
        ->and($copy->questions()->count())->toBe(3)
        ->and($copy->questions()->where('type', 'mcq')->first()->options()->where('is_correct', true)->value('body'))->toBe('B');
});

it('reset sesi menghapus sesi dan jawaban dengan alasan di audit log', function () {
    app(ExamQuestionWriter::class)->sync($this->exam, editorState(), $this->author);
    $this->exam->status = ExamStatus::Ready;
    $this->exam->save();
    [$session] = startedSession($this->exam);
    $q = Question::where('type', 'mcq')->first()->load('options');
    answer($session, $q, 0);

    app(ExamLifecycle::class)->resetSession($session, 'HP mati, pindah perangkat');

    expect($this->exam->sessions()->count())->toBe(0)
        ->and(Activity::where('event', 'session.reset')->first()->properties['reason'])->toBe('HP mati, pindah perangkat');
});

it('paksa kumpul hanya untuk sesi yang berjalan', function () {
    $this->exam->status = ExamStatus::Ready;
    $this->exam->save();
    [$session] = startedSession($this->exam);

    app(ExamLifecycle::class)->forceSubmit($session);

    expect($session->fresh()->status)->toBe(SessionStatus::Submitted)
        ->and(fn () => app(ExamLifecycle::class)->forceSubmit($session->fresh()))->toThrow(InvalidArgumentException::class);
});
