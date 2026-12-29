<?php

use App\Exports\ExamResultsExport;
use App\Filament\Resources\Exams\Pages\ExamResults;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Services\ItemAnalysis;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Activitylog\Models\Activity;

/**
 * 4 siswa mengumpulkan, 1 tidak hadir. Kunci semua soal = A (indeks 0).
 *            q1 (3 poin)  q2 (1)  q3 (1)   skor poin   benar
 *   S1       A ✓          B ✗     A ✓      4/5         2
 *   S2       A ✓          B ✗     A ✓      4/5         2
 *   S3       B ✗          A ✓     A ✓      2/5         2
 *   S4       kosong       A ✓     B ✗      1/5         1
 * Kelompok atas/bawah = round(4 × 0,27) = 1 siswa: S1 (atas) dan S4 (bawah).
 */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    $q = fn (int $points, int $order) => Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'points' => $points, 'sort_order' => $order])->load('options');
    [$q1, $q2, $q3] = [$q(3, 1), $q(1, 2), $q(1, 3)];

    $lifecycle = app(ExamLifecycle::class);
    $students = Student::factory()->count(5)->sequence(fn ($s) => ['cohort_id' => $this->exam->cohort_id, 'roll_number' => $s->index + 1])->create();
    $sessions = $students->take(4)->map(fn ($st) => $lifecycle->join($this->exam, $st)[0]);
    $lifecycle->start($this->exam);

    foreach ([[0, 1, 0], [0, 1, 0], [1, 0, 0], [null, 0, 1]] as $i => [$a1, $a2, $a3]) {
        $s = $sessions[$i]->refresh();
        if ($a1 !== null) {
            answer($s, $q1, $a1);
        }
        answer($s, $q2, $a2);
        answer($s, $q3, $a3);
    }
    $lifecycle->close($this->exam->fresh());
    $this->exam->refresh();
});

it('menghitung tingkat kesulitan, daya beda, sebaran jawaban, dan KR-20', function () {
    $result = app(ItemAnalysis::class)->analyze($this->exam);
    [$i1, $i2, $i3] = $result['items'];

    expect($result['participants'])->toBe(4)
        ->and($result['group_size'])->toBe(1)
        ->and($result['reliability'])->toBe(-4.0);

    // q1: 2 dari 4 benar, atas benar & bawah salah; C dan D tidak dipilih siapa pun.
    expect($i1['p'])->toBe(0.5)->and($i1['difficulty'])->toBe('Sedang')
        ->and($i1['d'])->toBe(1.0)->and($i1['discrimination'])->toBe('Sangat baik')
        ->and(array_column($i1['options'], 'count'))->toBe([2, 1, 0, 0])
        ->and($i1['blank'])->toBe(1)
        ->and($i1['weak_distractors'])->toBe(['C', 'D'])
        ->and($i1['advice']['text'])->toBe('Ada pengecoh yang hampir tidak dipilih');

    // q2: siswa berskor rendah yang benar → daya beda negatif → periksa kunci.
    expect($i2['d'])->toBe(-1.0)->and($i2['discrimination'])->toBe('Negatif')
        ->and($i2['advice']['level'])->toBe('bad')
        ->and($i2['advice']['text'])->toStartWith('Periksa kunci');

    expect($i3['p'])->toBe(0.75)->and($i3['difficulty'])->toBe('Mudah');
});

it('memberi saran sesuai ambang', function (?float $p, ?float $d, int $weak, ?string $level, ?string $starts) {
    $advice = ItemAnalysis::advice($p, $d, $weak);

    expect($advice['level'] ?? null)->toBe($level)
        ->and($advice === null ? null : mb_substr($advice['text'], 0, mb_strlen($starts)))->toBe($starts);
})->with([
    'belum ada peserta' => [null, null, 0, null, null],
    'semua benar' => [1.0, 0.0, 0, 'warn', 'Hampir semua benar'],
    'semua salah' => [0.05, 0.0, 0, 'bad', 'Hampir semua salah'],
    'daya beda jelek' => [0.5, 0.1, 0, 'bad', 'Revisi soal'],
    'baik' => [0.6, 0.45, 0, 'ok', 'Baik'],
]);

it('label kesulitan dan daya beda di batas kategori', function () {
    expect(ItemAnalysis::difficultyLabel(0.29))->toBe('Sukar')
        ->and(ItemAnalysis::difficultyLabel(0.30))->toBe('Sedang')
        ->and(ItemAnalysis::difficultyLabel(0.70))->toBe('Sedang')
        ->and(ItemAnalysis::difficultyLabel(0.71))->toBe('Mudah')
        ->and(ItemAnalysis::discriminationLabel(0.19))->toBe('Jelek')
        ->and(ItemAnalysis::discriminationLabel(0.20))->toBe('Cukup')
        ->and(ItemAnalysis::discriminationLabel(0.30))->toBe('Baik')
        ->and(ItemAnalysis::discriminationLabel(0.40))->toBe('Sangat baik');
});

it('menampilkan tab Analisis butir di halaman Hasil dan membuka Perbaiki kunci dari sana', function () {
    $this->actingAs($this->guru);
    $q2 = $this->exam->questions()->orderBy('sort_order')->get()[1];

    Livewire::test(ExamResults::class, ['record' => $this->exam->getRouteKey()])
        ->set('tab', 'analisis')
        ->assertSee('Analisis butir soal')
        ->assertSee('Periksa kunci')
        ->assertSee('Peserta kurang dari 20')
        ->call('openKey', $q2->id)
        ->assertSet('tab', 'kunci')
        ->assertSet('keyQuestionId', $q2->id);
});

it('halaman cetak analisis hanya untuk guru yang berhak, dan tercatat', function () {
    $url = route('filament.guru.exams.item-analysis', $this->exam);
    $this->get($url)->assertRedirect();

    $this->actingAs($this->guru);
    Livewire::test(ExamResults::class, ['record' => $this->exam->getRouteKey()])
        ->set('tab', 'analisis')
        ->assertSee('Cetak analisis')
        ->assertSee($url);

    $this->get($url)->assertOk()
        ->assertSee($this->exam->title)
        ->assertSee('A: 2 ✓ kunci')
        ->assertSee('C: 0 (jarang dipilih)')
        ->assertSee('Kosong: 1')
        ->assertSee('Periksa kunci')
        ->assertSee('Peserta kurang dari 20');
    expect(Activity::where('event', 'exam.results_exported')->sole()->properties['format'])->toBe('print_analysis');

    $this->actingAs(User::factory()->withMfa()->create());
    $this->get($url)->assertForbidden();
});

it('halaman cetak analisis tanpa peserta menampilkan keterangan', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);

    $this->actingAs($this->guru)->get(route('filament.guru.exams.item-analysis', $exam))
        ->assertOk()->assertSee('Belum ada siswa yang mengumpulkan');
});

it('ekspor Excel berisi lembar Analisis butir', function () {
    $raw = Excel::raw(new ExamResultsExport($this->exam), ExcelFormat::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $raw);
    $sheet = IOFactory::load($path)->getSheetByName('Analisis butir');
    unlink($path);

    expect($sheet)->not->toBeNull()
        ->and($sheet->getCell('C2')->getValue())->toBe(50)
        ->and($sheet->getCell('G2')->getValue())->toBe('A*: 2 · B: 1 · C: 0 · D: 0 · Kosong: 1')
        ->and($sheet->getCell('E3')->getValue())->toEqual(-1);
});
