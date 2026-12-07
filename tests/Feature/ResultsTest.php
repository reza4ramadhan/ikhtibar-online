<?php

use App\Enums\ExamStatus;
use App\Enums\GradingStatus;
use App\Enums\ResultVisibility;
use App\Enums\SessionStatus;
use App\Exports\CohortPeriodRecapExport;
use App\Exports\ExamResultsExport;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\ExamResults;
use App\Models\Exam;
use App\Models\Period;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Services\ResultsService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Activitylog\Models\Activity;

/** Ujian ditutup: 2 soal (poin 1 dan 3), Abdullah benar semua, Ahmad hanya soal 1, Bilal tidak hadir. */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id, 'result_visibility' => ResultVisibility::Score]);
    $this->q1 = Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'points' => 1, 'sort_order' => 1])->load('options');
    $this->q2 = Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'points' => 3, 'sort_order' => 2])->load('options');

    $cohort = $this->exam->cohort_id;
    $this->abdullah = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 1, 'name' => 'Abdullah']);
    $this->ahmad = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 2, 'name' => '=HYPERLINK("http://x")']);
    $this->bilal = Student::factory()->create(['cohort_id' => $cohort, 'roll_number' => 3, 'name' => 'Bilal']);

    $lifecycle = app(ExamLifecycle::class);
    [$this->sA] = $lifecycle->join($this->exam, $this->abdullah);
    [$this->sB] = $lifecycle->join($this->exam, $this->ahmad);
    $lifecycle->start($this->exam);
    $this->sA->refresh();
    $this->sB->refresh();
    answer($this->sA, $this->q1, 0);
    answer($this->sA, $this->q2, 0);
    answer($this->sB, $this->q1, 0);
    answer($this->sB, $this->q2, 1);
    $lifecycle->close($this->exam->fresh());
    $this->exam->refresh();
    $this->actingAs($this->guru);
});

it('memperbaiki nilai dengan alasan, mencatat nilai lama → baru, dan tetap bertahan saat dinilai ulang', function () {
    expect((float) $this->sB->fresh()->score)->toBe(25.0);

    app(ResultsService::class)->correctPoints($this->sB->fresh(), $this->q2, 3, 'Jawaban B juga dapat dibenarkan.', $this->guru);

    expect((float) $this->sB->fresh()->score)->toBe(100.0);
    $log = Activity::where('event', 'result.points_corrected')->sole();
    expect($log->properties['score'])->toEqual(['old' => 25, 'new' => 100]) // MySQL JSON mengurutkan ulang kunci
        ->and($log->properties['reason'])->toBe('Jawaban B juga dapat dibenarkan.')
        ->and($log->causer_id)->toBe($this->guru->id);

    // Perbaiki kunci soal 2 ke opsi B: Abdullah jadi salah; nilai manual Ahmad tetap.
    app(ResultsService::class)->correctKey($this->q2, $this->q2->options[1]->id, 'Kunci di bank soal salah ketik.');

    expect((float) $this->sA->fresh()->score)->toBe(25.0)
        ->and((float) $this->sB->fresh()->score)->toBe(100.0)
        ->and(Activity::where('event', 'result.key_corrected')->sole()->properties['key']['new'])->toBe('Opsi B');
});

it('menolak perbaikan nilai tanpa alasan, di luar rentang, atau saat ujian masih berjalan', function () {
    $service = app(ResultsService::class);

    expect(fn () => $service->correctPoints($this->sB, $this->q2, 3, '', $this->guru))->toThrow(InvalidArgumentException::class, 'Catatan wajib')
        ->and(fn () => $service->correctPoints($this->sB, $this->q2, 4, 'Terlalu banyak', $this->guru))->toThrow(InvalidArgumentException::class, 'antara 0 dan 3')
        ->and(fn () => $service->correctKey($this->q2, $this->q1->options[0]->id, 'Opsi soal lain'))->toThrow(InvalidArgumentException::class, 'bukan milik');

    $this->exam->status = ExamStatus::Open; // status sengaja tidak fillable
    $this->exam->save();
    expect(fn () => $service->correctPoints($this->sB->fresh(), $this->q2, 3, 'Masih berjalan', $this->guru))->toThrow(InvalidArgumentException::class, 'setelah ujian ditutup');
});

it('rilis hasil membuat nilai final; siswa melihat skor; koreksi setelahnya tetap bisa dengan alasan', function () {
    app(ResultsService::class)->release($this->exam);

    expect($this->sA->fresh()->grading_status)->toBe(GradingStatus::Final)
        ->and($this->exam->fresh()->results_released_at)->not->toBeNull();

    $html = view('student.finished', [
        'session' => $this->sA->fresh()->load('student'), 'exam' => $this->exam->fresh(),
        'answeredCount' => 2, 'scoredCount' => 2, 'score' => '100',
    ])->render();
    expect($html)->toContain('100');

    app(ResultsService::class)->correctPoints($this->sA->fresh(), $this->q1, 0, 'Koreksi setelah final.', $this->guru);
    expect($this->sA->fresh()->grading_status)->toBe(GradingStatus::Final)
        ->and((float) $this->sA->fresh()->score)->toBe(75.0);
});

it('membuka ulang ujian ke lobi dengan kode baru dan membatalkan rilis (DECISIONS #40)', function () {
    $oldCode = $this->exam->access_token;
    app(ResultsService::class)->release($this->exam);
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Ujian susulan untuk yang belum hadir.');

    $exam = $this->exam->fresh();
    expect($exam)->status->toBe(ExamStatus::Ready)
        ->results_released_at->toBeNull()
        ->entry_open->toBeTrue()
        ->and($exam->access_token)->not->toBe($oldCode)
        ->and($exam->isReopenedLobby())->toBeTrue();

    // Kode lama tidak berlaku lagi; kode baru membuka lobi.
    $lifecycle = app(ExamLifecycle::class);
    expect($lifecycle->findByAccessToken($oldCode))->toBeNull()
        ->and($lifecycle->findByAccessToken($exam->access_token)?->id)->toBe($exam->id);

    $log = Activity::where('event', 'exam.reopened')->sole();
    expect($log->properties['finished_sessions'])->toBe(2)
        ->and($log->properties['token_regenerated'])->toBeTrue();
});

it('siswa yang belum mengerjakan mendapat durasi penuh setelah ujian dibuka ulang dan dimulai lagi (DECISIONS #40)', function () {
    $this->travel(3)->hours(); // Jauh melewati durasi putaran pertama.
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Ujian susulan untuk yang belum hadir.');

    $lifecycle = app(ExamLifecycle::class);
    [$sBilal] = $lifecycle->join($this->exam->fresh(), $this->bilal);
    expect($sBilal->status)->toBe(SessionStatus::Waiting);

    $lifecycle->start($this->exam->fresh());
    $sBilal->refresh();
    expect($sBilal->status)->toBe(SessionStatus::Active)
        ->and((int) round(now()->diffInMinutes($sBilal->deadline_at)))->toBe($this->exam->duration_minutes);

    // Jawaban putaran pertama tetap.
    expect($this->sA->fresh()->status)->toBe(SessionStatus::Submitted)
        ->and((float) $this->sA->fresh()->score)->toBe(100.0);
});

it('soal tetap terkunci dan tidak bisa kembali ke Draf di lobi hasil buka ulang (DECISIONS #40)', function () {
    app(ResultsService::class)->reopen($this->exam->fresh(), 'Ujian susulan untuk yang belum hadir.');
    $exam = $this->exam->fresh();

    expect($exam->questionsEditable())->toBeFalse()
        ->and($this->q1->fresh()->isEditable())->toBeFalse()
        ->and(fn () => app(ExamLifecycle::class)->backToDraft($exam))->toThrow(InvalidArgumentException::class, 'pernah dimulai');

    // Setelah mulai lagi dan ditutup, buka ulang lagi tetap bisa.
    app(ExamLifecycle::class)->start($exam);
    app(ExamLifecycle::class)->close($exam->fresh());
    app(ResultsService::class)->reopen($exam->fresh(), 'Putaran ketiga.');
    expect($exam->fresh()->status)->toBe(ExamStatus::Ready);
});

it('ekspor Excel: kolom GUIDE §9, siswa tidak hadir, dan teks tidak pernah jadi formula', function () {
    $path = tempnam(sys_get_temp_dir(), 'hasil').'.xlsx';
    file_put_contents($path, Excel::raw(new ExamResultsExport($this->exam), ExcelFormat::XLSX));
    $book = IOFactory::load($path);
    $rekap = $book->getSheetByName('Rekap')->toArray();

    expect(array_slice($rekap[0], 0, 6))->toBe(['No', 'Nomor Induk', 'Nama', 'Nilai', 'Status', 'Jumlah kunci'])
        ->and($rekap[1][2])->toBe('Abdullah')->and((float) $rekap[1][3])->toBe(100.0)->and($rekap[1][4])->toBe('Hadir')
        ->and($rekap[3][2])->toBe('Bilal')->and($rekap[3][4])->toBe('Tidak hadir')->and($rekap[3][3])->toBeNull();

    $nameCell = $book->getSheetByName('Rekap')->getCell('C3');
    expect($nameCell->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($nameCell->getValue())->toBe('=HYPERLINK("http://x")');

    $jawaban = $book->getSheetByName('Jawaban')->toArray();
    expect($jawaban)->toHaveCount(1 + 2 * 2) // judul + 2 siswa hadir × 2 soal
        ->and($jawaban[0])->toBe(['No', 'Nama', 'Soal', 'Jawaban', 'Kunci', 'Benar', 'Poin', 'Poin maks', 'Diperbaiki manual', 'Ujian']);
    unlink($path);
});

it('rekap kelas per periode berisi matriks nilai, total, dan rata-rata', function () {
    $period = Period::factory()->create();
    $this->exam->update(['period_id' => $period->id]);
    $cohort = $this->exam->cohort;

    $export = new CohortPeriodRecapExport($cohort, $period);
    $rows = $export->array();

    expect($export->headings())->toBe(['No', 'Nomor Induk', 'Nama', $this->exam->title, 'Total', 'Rata-rata'])
        ->and($rows[0][3])->toBe(100.0)->and($rows[0][5])->toBe(100.0)
        ->and($rows[1][3])->toBe(25.0)
        ->and($rows[2][3])->toBeNull()->and($rows[2][5])->toBeNull();
});

it('halaman Hasil: pengampu memperbaiki nilai; pengawas hanya melihat', function () {
    Livewire::test(ExamResults::class, ['record' => $this->exam->getRouteKey()])
        ->assertSee('Dipaksa kumpul')
        ->assertSee('Tidak hadir')
        ->set('corrSessionId', $this->sB->id)
        ->set('corrQuestionId', $this->q2->id)
        ->set('corrPoints', '1.5')
        ->set('corrNote', 'Sebagian benar.')
        ->call('saveCorrection')
        ->assertHasNoErrors()
        ->assertSee('62,5 / 100');

    $pengawas = User::factory()->withMfa()->create();
    $this->exam->supervisors()->attach($pengawas);
    $this->actingAs($pengawas);
    $this->get(ExamResource::getUrl('results', ['record' => $this->exam]))->assertOk()->assertDontSee('Simpan perbaikan nilai');
    Livewire::test(ExamResults::class, ['record' => $this->exam->getRouteKey()])
        ->set('corrSessionId', $this->sB->id)->set('corrQuestionId', $this->q2->id)
        ->set('corrPoints', '3')->set('corrNote', 'Coba-coba saja')
        ->call('saveCorrection')->assertForbidden();
});

it('lembar jawaban siap cetak hanya untuk guru yang berhak, dan tercatat', function () {
    $url = route('filament.guru.exams.answer-sheets', $this->exam);

    $this->get($url)->assertOk()->assertSee('Abdullah')->assertDontSee('Bilal');
    expect(Activity::where('event', 'exam.results_exported')->count())->toBe(1);

    $this->actingAs(User::factory()->withMfa()->create());
    $this->get($url)->assertForbidden();
});
