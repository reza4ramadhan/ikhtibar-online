<?php

use App\Http\Controllers\QuestionMediaController;
use App\Http\Controllers\Student\EntryController;
use App\Http\Controllers\Student\ExamController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/masuk');

// Gambar soal (privat; guru ber-MFA atau siswa dengan sesi aktif).
Route::get('/media/soal/{exam}/{file}', QuestionMediaController::class)
    ->whereNumber('exam')->middleware('throttle:120,1')->name('question-media');

/*
| Halaman siswa (tanpa akun, DECISIONS #10). CSP ketat, Blade + Alpine (build CSP).
*/
Route::middleware('student.csp')->group(function () {
    Route::get('/masuk', [EntryController::class, 'showCode'])->name('student.enter');
    Route::post('/masuk', [EntryController::class, 'submitCode'])->middleware('throttle:exam-entry');
    Route::get('/masuk/nama', [EntryController::class, 'showNames'])->name('student.names');
    Route::post('/masuk/nama', [EntryController::class, 'pickName'])->middleware('throttle:exam-pick-name');
    // Fase 2: menunggu izin pengawas untuk pindah perangkat (S-02 → G-08 Izinkan/Tolak).
    Route::get('/masuk/menunggu/{exam}', [EntryController::class, 'waiting'])->whereNumber('exam')->name('student.waiting');
    Route::get('/masuk/menunggu/{exam}/status', [EntryController::class, 'waitingStatus'])->whereNumber('exam')
        ->middleware('throttle:exam-device-wait')->name('student.waiting.status');

    Route::prefix('/ujian/{examSession}')->middleware('exam.device')->group(function () {
        Route::get('/', [ExamController::class, 'show'])->name('student.exam');
        Route::get('/status', [ExamController::class, 'status'])->middleware('throttle:exam-status')->name('student.exam.status');
        Route::get('/soal', [ExamController::class, 'questions'])->middleware('throttle:exam-status')->name('student.exam.questions');
        Route::post('/jawaban', [ExamController::class, 'saveAnswers'])->middleware('throttle:exam-answers')->name('student.exam.answers');
        Route::post('/kumpulkan', [ExamController::class, 'submit'])->middleware('throttle:exam-answers')->name('student.exam.submit');
        Route::post('/kunci', [ExamController::class, 'lock'])->middleware('throttle:exam-lock')->name('student.exam.lock');
        Route::post('/alasan', [ExamController::class, 'note'])->middleware('throttle:exam-note')->name('student.exam.note');
    });
});
