<?php

use App\Enums\ExamStatus;
use App\Filament\Pages\KelasSiswa;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Filament\Resources\Exams\Pages\EditExamSettings;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Support\QuestionHtml;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
    $this->actingAs($this->guru);
});

function editor(Exam $exam)
{
    return Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()]);
}

it('menambah soal pilihan ganda, menandai kunci, dan menyimpan draf (G-05)', function () {
    $page = editor($this->exam)->call('add', 'mcq');
    $key = $page->get('selected');
    $opts = array_keys($page->get("questions.{$key}.options"));

    $page->set("questions.{$key}.body", "وَمَا خَلَقْتُ الْجِنَّ\nDalil tauhid?")
        ->set("questions.{$key}.points", 5)
        ->set("questions.{$key}.options.{$opts[0]}.body", 'Rububiyah')
        ->set("questions.{$key}.options.{$opts[1]}.body", 'Uluhiyah')
        ->call('removeOption', $key, $opts[3])
        ->set("questions.{$key}.options.{$opts[2]}.body", 'Asma wa sifat')
        ->call('setKey', $key, $opts[0])
        ->call('setKey', $key, $opts[1])
        ->assertSet('dirty', true)
        ->call('saveDraft')
        ->assertSet('dirty', false);

    $q = $this->exam->questions()->with('options')->sole();
    expect((float) $q->points)->toBe(5.0)
        ->and($q->options)->toHaveCount(3)
        ->and($q->options->where('is_correct', true)->pluck('body')->all())->toBe(['Uluhiyah']);
});

it('menyimpan benar/salah dan blok info, lalu mengurutkan ulang', function () {
    $page = editor($this->exam)->call('add', 'true_false');
    $tf = $page->get('selected');
    $page->set("questions.{$tf}.body", 'Wudhu batal karena tidur.')->call('setTrueFalse', $tf, 'false');
    $page->call('add', 'info');
    $info = $page->get('selected');
    $page->set("questions.{$info}.body", 'Petunjuk umum')
        ->call('reorder', [$info, $tf])
        ->call('saveDraft');

    $qs = $this->exam->questions()->with('options')->get();
    expect($qs->pluck('type')->map->value->all())->toBe(['info', 'true_false'])
        ->and($qs[1]->correctOption()->body)->toBe('Salah');
});

it('editor soal hanya baca setelah ujian dimulai', function () {
    Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'body' => 'Asli']);
    $this->exam->status = ExamStatus::Open;
    $this->exam->save();

    $page = editor($this->exam)->assertSee('Soal terkunci');
    $key = $page->get('selected');
    $page->set("questions.{$key}.body", 'Diubah')->call('saveDraft')->assertForbidden();

    expect(QuestionHtml::toPlainText($this->exam->questions()->value('body')))->toBe('Asli');
});

it('pengajar lain tidak bisa membuka editor soal', function () {
    $this->actingAs(User::factory()->withMfa()->create());

    expect($this->get(ExamResource::getUrl('questions', ['record' => $this->exam]))->status())->toBeIn([403, 404]);
});

it('menyimpan setelan dan hanya mengizinkan buka lobi kalau lengkap (G-06)', function () {
    Livewire::test(EditExamSettings::class, ['record' => $this->exam->getRouteKey()])
        ->assertSee('Belum ada soal yang dinilai')
        ->set('shuffle_questions', false)
        ->set('result_visibility', 'score')
        ->call('saveDraft')
        ->assertActionDisabled('openLobby');

    expect($this->exam->fresh()->shuffle_questions)->toBeFalse()
        ->and($this->exam->fresh()->result_visibility->value)->toBe('score');

    Question::factory()->mcq()->create(['exam_id' => $this->exam->id]);
    Livewire::test(EditExamSettings::class, ['record' => $this->exam->getRouteKey()])
        ->assertActionEnabled('openLobby')
        ->callAction('openLobby');

    expect($this->exam->fresh()->status)->toBe(ExamStatus::Ready);
});

it('pratinjau (G-07) menampilkan soal tanpa kunci jawaban, dan butuh login + MFA', function () {
    Question::factory()->mcq()->create(['exam_id' => $this->exam->id, 'body' => 'Soal pratinjau', 'explanation' => 'RAHASIA']);
    $url = route('filament.guru.exams.preview', $this->exam);

    $html = $this->get($url)->assertOk()->assertSee('Mode pratinjau')->getContent();
    expect($html)->toContain('Soal pratinjau')->not->toContain('is_correct')->not->toContain('RAHASIA');

    $this->actingAs(User::factory()->create()) // tanpa MFA
        ->get($url)->assertRedirect(route('filament.guru.auth.multi-factor-authentication.set-up-required'));
    auth()->logout();
    $this->get($url)->assertRedirect('/guru/login');
});

it('mengunggah daftar siswa: menampilkan pratinjau, menolak file salah, lalu menyimpan (G-03)', function () {
    $cohort = Cohort::factory()->create();
    $bad = UploadedFile::fake()->createWithContent('kelas.csv', "no,nama\n1,Abdullah\n19,Hasan\n19,Husain\n");
    $good = UploadedFile::fake()->createWithContent('kelas.csv', "no,nama,nomor_induk\n1,Abdullah,SD-1\n2,Ahmad,\n");

    $page = Livewire::test(KelasSiswa::class)->call('selectCohort', $cohort->id)
        ->set('upload', $bad)
        ->assertSee('2 baris ditolak')
        ->assertSee('No. 19 ganda')
        ->call('saveRoster');
    expect($cohort->students()->count())->toBe(0);

    $page->set('upload', $good)->assertSee('Semua 2 baris valid')->call('saveRoster');
    expect($cohort->students()->orderBy('roll_number')->pluck('name')->all())->toBe(['Abdullah', 'Ahmad']);
});

it('pratinjau unggahan tidak bisa diubah dari browser', function () {
    $cohort = Cohort::factory()->create();

    expect(fn () => Livewire::test(KelasSiswa::class)->call('selectCohort', $cohort->id)
        ->set('preview', ['rows' => [['row' => 2, 'roll_number' => 1, 'name' => 'X', 'student_number' => null, 'errors' => []]], 'valid' => true]))
        ->toThrow(Exception::class);
    expect($cohort->students()->count())->toBe(0);
});

it('aksi ubah siswa menolak siswa dari kelas lain', function () {
    $cohort = Cohort::factory()->create();
    $other = Student::factory()->create(['name' => 'Asing']);

    expect(fn () => Livewire::test(KelasSiswa::class)->call('selectCohort', $cohort->id)
        ->callAction('student', ['name' => 'Diubah', 'roll_number' => 1, 'is_active' => true], ['studentId' => $other->id]))
        ->toThrow(Exception::class);
    expect($other->fresh()->name)->toBe('Asing');
});

it('mengubah data siswa di kelas yang sedang dibuka', function () {
    $cohort = Cohort::factory()->create();
    $own = Student::factory()->create(['cohort_id' => $cohort->id, 'roll_number' => 3]);

    Livewire::test(KelasSiswa::class)->call('selectCohort', $cohort->id)
        ->callAction('student', ['name' => 'Bilal', 'roll_number' => 3, 'is_active' => true], ['studentId' => $own->id])
        ->assertHasNoActionErrors();

    expect($own->fresh()->name)->toBe('Bilal');
});
