<?php

use App\Enums\ExamStatus;
use App\Exceptions\ExamEntryException;
use App\Models\Exam;
use App\Models\Student;
use App\Services\ExamLifecycle;

it('menemukan ujian dari kode tanpa peduli huruf kecil dan spasi', function () {
    $exam = Exam::factory()->ready()->create();

    expect(app(ExamLifecycle::class)->findByAccessToken(' '.strtolower($exam->access_token).' ')?->id)->toBe($exam->id);
});

it('menolak kode ujian yang belum siap, sudah ditutup, atau pintu masuknya ditutup', function (ExamStatus $status, bool $entryOpen) {
    $exam = Exam::factory()->status($status)->create();
    $exam->entry_open = $entryOpen;
    $exam->save();

    expect(app(ExamLifecycle::class)->findByAccessToken($exam->access_token))->toBeNull();
})->with([
    'draft' => [ExamStatus::Draft, true],
    'closed' => [ExamStatus::Closed, true],
    'archived' => [ExamStatus::Archived, true],
    'pintu ditutup' => [ExamStatus::Open, false],
]);

it('membuat kode 6 karakter tanpa huruf/angka yang membingungkan', function () {
    $token = Exam::factory()->create()->access_token;

    expect($token)->toHaveLength(6)->and($token)->toMatch('/^[A-HJ-KM-NP-Z2-9]{6}$/');
});

it('menyimpan hanya hash token perangkat', function () {
    [$exam, $student] = readyExamWithStudent();
    [$session, $raw] = app(ExamLifecycle::class)->join($exam, $student);

    expect($raw)->toHaveLength(64)
        ->and($session->device_token_hash)->toBe(hash('sha256', $raw))
        ->and($session->device_token_hash)->not->toBe($raw)
        ->and($session->hasDeviceToken($raw))->toBeTrue()
        ->and($session->hasDeviceToken('salah'))->toBeFalse()
        ->and($session->hasDeviceToken(null))->toBeFalse();
});

it('tidak mengizinkan nama yang sudah dipakai dipilih lagi', function () {
    [$exam, $student] = readyExamWithStudent();
    app(ExamLifecycle::class)->join($exam, $student);

    app(ExamLifecycle::class)->join($exam, $student);
})->throws(ExamEntryException::class, 'sedang dipakai');

it('menolak siswa dari kelas lain', function () {
    [$exam] = readyExamWithStudent();

    app(ExamLifecycle::class)->join($exam, Student::factory()->create());
})->throws(ExamEntryException::class, 'tidak terdaftar');

it('menolak siswa nonaktif', function () {
    [$exam, $student] = readyExamWithStudent();
    $student->update(['is_active' => false]);

    app(ExamLifecycle::class)->join($exam, $student);
})->throws(ExamEntryException::class);

it('menolak bergabung ke ujian yang masih draf', function () {
    $exam = Exam::factory()->create();
    $student = Student::factory()->create(['cohort_id' => $exam->cohort_id]);

    app(ExamLifecycle::class)->join($exam, $student);
})->throws(ExamEntryException::class);
