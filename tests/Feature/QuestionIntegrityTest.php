<?php

use App\Enums\ExamStatus;
use App\Enums\UserRole;
use App\Exceptions\QuestionLockedException;
use App\Models\Exam;
use App\Models\Question;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Support\QuestionHtml;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;

it('masih bisa mengedit soal saat draf dan di lobi', function (ExamStatus $status) {
    $exam = Exam::factory()->status($status)->create();
    $q = Question::factory()->mcq()->create(['exam_id' => $exam->id]);

    $q->update(['body' => 'Diperbaiki']);

    expect(QuestionHtml::toPlainText($q->fresh()->body))->toBe('Diperbaiki');
})->with([ExamStatus::Draft, ExamStatus::Ready]);

it('menolak edit, hapus, dan ubah kunci soal setelah ujian dimulai', function (ExamStatus $status) {
    $exam = Exam::factory()->create();
    $q = Question::factory()->mcq()->create(['exam_id' => $exam->id]);
    $exam->status = $status;
    $exam->save();
    $q = $q->fresh();

    expect(fn () => $q->update(['body' => 'Diubah']))->toThrow(QuestionLockedException::class)
        ->and(fn () => $q->delete())->toThrow(QuestionLockedException::class)
        ->and(function () use ($q) {
            $o = $q->options()->first();
            $o->is_correct = ! $o->is_correct;
            $o->save();
        })->toThrow(QuestionLockedException::class)
        ->and(fn () => Question::factory()->create(['exam_id' => $exam->id]))->toThrow(QuestionLockedException::class);
})->with([ExamStatus::Open, ExamStatus::Closed, ExamStatus::Archived]);

it('mengizinkan koreksi kunci resmi lewat withoutEditGuard', function () {
    $exam = Exam::factory()->status(ExamStatus::Closed)->create();
    $q = Question::withoutEditGuard(fn () => Question::factory()->mcq()->create(['exam_id' => $exam->id]));

    Question::withoutEditGuard(fn () => $q->update(['points' => 2]));

    expect((float) $q->fresh()->points)->toBe(2.0)
        ->and(fn () => $q->update(['points' => 3]))->toThrow(QuestionLockedException::class);
});

it('tidak pernah menyerialisasi kunci jawaban atau pembahasan', function () {
    $q = Question::factory()->mcq()->create(['explanation' => 'Pembahasan rahasia']);
    $json = $q->load('options')->toJson();

    expect($json)->not->toContain('is_correct')
        ->and($json)->not->toContain('Pembahasan rahasia');
});

it('tidak membiarkan kolom sensitif diisi lewat mass assignment', function () {
    $q = Question::factory()->mcq()->create();

    // Lokal/test: Eloquent ketat menolak kolom yang tidak fillable.
    expect(fn () => $q->options()->make(['body' => 'X', 'is_correct' => true]))->toThrow(MassAssignmentException::class)
        ->and(fn () => (new User)->fill(['role' => 'admin']))->toThrow(MassAssignmentException::class);

    // Produksi: kolomnya dibuang diam-diam.
    Model::preventSilentlyDiscardingAttributes(false);
    $o = $q->options()->create(['body' => 'X', 'is_correct' => true]);
    $user = User::factory()->create();
    $user->fill(['role' => 'admin', 'is_active' => false]);

    expect($o->fresh()->is_correct)->toBeFalse()
        ->and($user->role)->toBe(UserRole::Pengajar)
        ->and($user->is_active)->toBeTrue();

    [$session] = startedSession(Exam::factory()->ready()->create());
    $session->fill(['score' => 100, 'status' => 'submitted', 'device_token_hash' => str_repeat('a', 64)]);

    expect($session->isDirty(['score', 'status', 'device_token_hash']))->toBeFalse();
});

it('mengacak soal tapi membiarkan blok info di posisinya dan opsi benar/salah tetap urut', function () {
    $exam = Exam::factory()->ready()->create(['shuffle_questions' => true, 'shuffle_options' => true]);
    $info = Question::factory()->info()->create(['exam_id' => $exam->id, 'sort_order' => 0]);
    $tf = Question::factory()->trueFalse()->create(['exam_id' => $exam->id, 'sort_order' => 1]);
    foreach (range(2, 9) as $i) {
        Question::factory()->mcq()->create(['exam_id' => $exam->id, 'sort_order' => $i]);
    }

    $layouts = collect(range(1, 8))->map(fn () => app(ExamLifecycle::class)->buildLayout($exam->fresh()));

    $layouts->each(function ($layout) use ($info, $tf) {
        expect($layout['questions'][0])->toBe($info->id)
            ->and($layout['questions'])->toHaveCount(10)
            ->and($layout['options'])->not->toHaveKey((string) $info->id)
            ->and($layout['options'][(string) $tf->id])->toBe($tf->options->pluck('id')->all());
    });
    // Dengan 8 soal acak, 8 layout identik hampir mustahil.
    expect($layouts->map(fn ($l) => implode(',', $l['questions']))->unique()->count())->toBeGreaterThan(1);
});
