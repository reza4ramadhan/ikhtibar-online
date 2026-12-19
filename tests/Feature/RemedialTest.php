<?php

use App\Enums\ExamStatus;
use App\Enums\SessionStatus;
use App\Exceptions\ExamEntryException;
use App\Exports\CohortPeriodRecapExport;
use App\Exports\ExamResultsExport;
use App\Filament\Resources\Exams\Pages\ExamResults;
use App\Filament\Resources\Exams\Pages\ListExams;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Period;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Services\ExamResultsQuery;
use App\Services\ItemAnalysis;
use App\Services\ResultsService;
use App\Support\ExamDeviceCookie;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Activitylog\Models\Activity;

/**
 * Remedial di ujian yang sama, soal sama (DECISIONS #41). Ujian ditutup: Abdullah 100,
 * Ahmad 25 (q1 benar, q2 salah), Bilal tidak hadir.
 */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->period = Period::factory()->create();
    $this->exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id, 'period_id' => $this->period->id]);
    $this->q1 = Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'points' => 1, 'sort_order' => 1])->load('options');
    $this->q2 = Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'points' => 3, 'sort_order' => 2])->load('options');

    $cohort = $this->exam->cohort_id;
    $this->abdullah = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 1, 'name' => 'Abdullah']);
    $this->ahmad = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 2, 'name' => 'Ahmad']);
    $this->bilal = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 3, 'name' => 'Bilal']);

    $this->lifecycle = app(ExamLifecycle::class);
    [$this->sA, $this->tokenA] = $this->lifecycle->join($this->exam, $this->abdullah);
    [$this->sB, $this->tokenB] = $this->lifecycle->join($this->exam, $this->ahmad);
    $this->lifecycle->start($this->exam);
    $this->sA->refresh();
    $this->sB->refresh();
    answer($this->sA, $this->q1, 0);
    answer($this->sA, $this->q2, 0);
    answer($this->sB, $this->q1, 0);
    answer($this->sB, $this->q2, 1);
    $this->lifecycle->close($this->exam->fresh());
    $this->exam->refresh();
    $this->actingAs($this->guru);
});

/** Buka ulang dengan remedial untuk Ahmad, Ahmad masuk, ujian dimulai, Ahmad menjawab, ujian ditutup. */
function runRemedial(object $t, array $answers): ExamSession
{
    app(ResultsService::class)->reopen($t->exam->fresh(), 'Remedial untuk nilai di bawah 60.', [$t->ahmad->id]);
    [$remedial] = $t->lifecycle->join($t->exam->fresh(), $t->ahmad);
    $t->lifecycle->start($t->exam->fresh());
    $remedial->refresh();
    foreach ($answers as [$q, $index]) {
        answer($remedial, $q, $index);
    }
    $t->lifecycle->close($t->exam->fresh());

    return $remedial->fresh();
}

it('remedial membuat sesi kedua dengan durasi penuh; nilai akhir dibatasi 60', function () {
    $this->travel(2)->days();
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Remedial untuk nilai di bawah 60.', [$this->ahmad->id]);

    [$remedial] = $this->lifecycle->join($this->exam->fresh(), $this->ahmad);
    expect($remedial->attempt)->toBe(ExamSession::ATTEMPT_REMEDIAL)->and($remedial->status)->toBe(SessionStatus::Waiting);

    $this->lifecycle->start($this->exam->fresh());
    $remedial->refresh();
    expect((int) round(now()->diffInMinutes($remedial->deadline_at)))->toBe($this->exam->duration_minutes);

    answer($remedial, $this->q1, 0);
    answer($remedial, $this->q2, 0);
    $this->lifecycle->close($this->exam->fresh());

    $row = app(ExamResultsQuery::class)->recap($this->exam->fresh())->firstWhere('student.id', $this->ahmad->id);
    expect($row['main_score'])->toBe(25.0)
        ->and($row['remedial_score'])->toBe(100.0)
        ->and($row['score'])->toBe(60.0)
        ->and($this->sB->fresh()->score)->toEqual('25.00'); // Nilai pertama tetap tersimpan.
});

it('remedial yang lebih rendah tidak menurunkan nilai', function () {
    runRemedial($this, [[$this->q1, 1], [$this->q2, 1]]); // 0

    $row = app(ExamResultsQuery::class)->recap($this->exam->fresh())->firstWhere('student.id', $this->ahmad->id);
    expect($row['remedial_score'])->toBe(0.0)->and($row['score'])->toBe(25.0);
});

it('hanya siswa yang diizinkan yang bisa remedial, dan remedial hanya sekali', function () {
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Remedial untuk nilai di bawah 60.', [$this->ahmad->id]);

    // Abdullah tidak diizinkan: namanya tetap terpakai.
    expect(fn () => $this->lifecycle->join($this->exam->fresh(), $this->abdullah))->toThrow(ExamEntryException::class);
    // Bilal belum pernah ujian: susulan biasa (sesi pertama).
    [$susulan] = $this->lifecycle->join($this->exam->fresh(), $this->bilal);
    expect($susulan->attempt)->toBe(ExamSession::ATTEMPT_MAIN);

    $this->lifecycle->join($this->exam->fresh(), $this->ahmad);
    $this->lifecycle->start($this->exam->fresh());
    $this->lifecycle->close($this->exam->fresh());

    // Putaran berikutnya: Ahmad sudah punya sesi remedial, izin tidak dibuat lagi.
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Putaran berikutnya.', [$this->ahmad->id]);
    expect(fn () => $this->lifecycle->join($this->exam->fresh(), $this->ahmad))->toThrow(ExamEntryException::class);
    expect($this->exam->sessions()->where('student_id', $this->ahmad->id)->count())->toBe(2);
});

it('analisis butir hanya memakai ujian pertama; ekspor dan rekap periode memakai nilai akhir', function () {
    runRemedial($this, [[$this->q1, 0], [$this->q2, 0]]); // remedial 100 → akhir 60
    $exam = $this->exam->fresh();

    expect(app(ItemAnalysis::class)->analyze($exam)['participants'])->toBe(2);

    $path = tempnam(sys_get_temp_dir(), 'hasil').'.xlsx';
    file_put_contents($path, Excel::raw(new ExamResultsExport($exam), ExcelFormat::XLSX));
    $book = IOFactory::load($path);
    $rekap = $book->getSheetByName('Rekap')->toArray();
    expect($rekap[0][7])->toBe('Nilai ujian pertama')->and($rekap[0][8])->toBe('Nilai remedial')
        ->and((float) $rekap[2][3])->toBe(60.0)->and((float) $rekap[2][7])->toBe(25.0)->and((float) $rekap[2][8])->toBe(100.0)
        ->and($rekap[1][7])->toBeNull(); // Abdullah tidak remedial.
    $jawaban = $book->getSheetByName('Jawaban')->toArray();
    expect($jawaban)->toHaveCount(1 + 3 * 2) // 2 sesi pertama + 1 remedial, × 2 soal
        ->and(collect($jawaban)->where(9, 'Remedial'))->toHaveCount(2);
    unlink($path);

    $recapPath = tempnam(sys_get_temp_dir(), 'periode').'.xlsx';
    file_put_contents($recapPath, Excel::raw(new CohortPeriodRecapExport($exam->cohort, $this->period), ExcelFormat::XLSX));
    $matrix = IOFactory::load($recapPath)->getActiveSheet()->toArray();
    expect((float) $matrix[2][3])->toBe(60.0);
    unlink($recapPath);
});

it('G-10: buka ulang mencentang siswa di bawah 60 dan mencatat remedial di audit log', function () {
    Livewire::test(ExamResults::class, ['record' => $this->exam->getRouteKey()])
        ->mountAction('reopen')
        ->assertSchemaStateSet(['remedial' => [$this->ahmad->id]], 'mountedActionSchema0')
        ->setActionData(['reason' => 'Remedial untuk nilai di bawah 60.'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->exam->fresh()->status)->toBe(ExamStatus::Ready)
        ->and($this->sB->fresh()->remedial_allowed_at)->not->toBeNull()
        ->and($this->sA->fresh()->remedial_allowed_at)->toBeNull();
    expect(Activity::where('event', 'exam.reopened')->sole()->properties['remedial_student_ids'])->toBe([$this->ahmad->id]);
});

it('S-02/S-06: perangkat siswa remedial dibawa ke daftar nama, lalu mendapat sesi remedial', function () {
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Remedial untuk nilai di bawah 60.', [$this->ahmad->id]);
    $code = $this->exam->fresh()->access_token;

    // Abdullah (tidak remedial) kembali ke S-06-nya.
    asDevice($this->sA, $this->tokenA)->post('/masuk', ['code' => $code])->assertRedirect(route('student.exam', $this->sA));

    // Ahmad dibawa ke daftar nama; namanya bertanda remedial dan bisa dipilih.
    asDevice($this->sB, $this->tokenB)->post('/masuk', ['code' => $code])->assertRedirect(route('student.names'));
    $this->get(route('student.names'))->assertOk()->assertSee('remedial');
    $response = $this->post(route('student.names'), ['student_id' => $this->ahmad->id]);

    $remedial = $this->exam->sessions()->where('student_id', $this->ahmad->id)->where('attempt', 2)->sole();
    $response->assertRedirect(route('student.exam', $remedial))
        ->assertCookie(ExamDeviceCookie::name($this->exam->id));
    expect($remedial->status)->toBe(SessionStatus::Waiting);
});

it('G-02 "Sudah kumpul" menghitung siswa sekali walau ikut remedial', function () {
    runRemedial($this, [[$this->q1, 0], [$this->q2, 0]]);
    $this->bilal->forceFill(['is_active' => false])->save();
    $this->abdullah->forceFill(['is_active' => false])->save();

    // Pembilang: Abdullah dan Ahmad, Ahmad sekali walau remedial. Penyebut: Ahmad (aktif) + Abdullah
    // (nonaktif tapi ikut ujian); Bilal nonaktif dan tidak hadir, jadi tidak dihitung.
    Livewire::test(ListExams::class)
        ->assertTableColumnFormattedStateSet('sessions_count', '2 / 2', $this->exam->fresh());
});
