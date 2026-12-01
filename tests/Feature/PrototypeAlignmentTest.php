<?php

use App\Filament\Resources\Exams\Pages\CreateExam;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Filament\Resources\Exams\Pages\EditExamSettings;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Period;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\ExamLifecycle;
use App\Support\ExamDeviceCookie;
use App\Support\QuestionHtml;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('guru'));
    Storage::fake('local');
    $this->guru = User::factory()->withMfa()->create();
});

it('menyanitasi HTML berbahaya di isi soal (SECURITY §17)', function () {
    $q = Question::factory()->create([
        'body' => '<p onclick="x()">Soal <b>tebal</b><script>alert(1)</script></p><img src=x onerror=alert(1)><a href="javascript:alert(1)">klik</a><iframe src="//evil"></iframe>',
    ]);

    expect($q->fresh()->body)
        ->not->toContain('<script')->not->toContain('onerror')->not->toContain('onclick')
        ->not->toContain('javascript:')->not->toContain('<iframe')->not->toContain('src=x')
        ->toContain('<b>tebal</b>');
});

it('mempertahankan teks di dalam pembungkus inline dari browser (span style dari Chrome)', function () {
    $html = '<p dir="rtl"><span style="font-weight: 400;">بسم الله<img src="/media/soal/2/'.str_repeat('a', 40).'.jpg" alt=""></span></p><div><font color="red">Teks</font> <a href="javascript:x">tautan</a></div>';

    expect(QuestionHtml::sanitize($html))
        ->toContain('بسم الله')->toContain('<img src="/media/soal/2/')->toContain('Teks')->toContain('tautan')
        ->not->toContain('style=')->not->toContain('<span')->not->toContain('javascript');
});

it('memberi arah rtl untuk paragraf Arab dan mengubah teks biasa menjadi paragraf', function () {
    expect(QuestionHtml::sanitize("Baris satu\nإِنَّمَا الْأَعْمَالُ بِالنِّيَّاتِ"))
        ->toBe('<p dir="ltr">Baris satu</p><p dir="rtl">إِنَّمَا الْأَعْمَالُ بِالنِّيَّاتِ</p>')
        ->and(QuestionHtml::toPlainText('<p>a</p><p>b</p>'))->toBe("a\nb")
        ->and(QuestionHtml::hasContent('<p dir="ltr"></p>'))->toBeFalse();
});

it('judul ujian dibentuk dari mapel dan periode ujian, periode akademik otomatis', function () {
    $active = Period::factory()->create(['is_active' => true]);
    $exam = Exam::factory()->create(['subject_id' => Subject::factory()->create(['name' => 'Aqidah I'])->id, 'exam_label' => 'UTS']);

    expect($exam->title)->toBe('Aqidah I — UTS')->and($exam->period_id)->toBe($active->id);

    $exam->update(['exam_label' => 'Ujian Level 1']);
    expect($exam->fresh()->title)->toBe('Aqidah I — Ujian Level 1');
});

it('pengajar tidak bisa menetapkan pengampu lain; admin bisa (G-04)', function () {
    $cohort = Cohort::factory()->create();
    $subject = Subject::factory()->create();
    $other = User::factory()->withMfa()->create();
    $data = ['subject_id' => $subject->id, 'exam_label' => 'UTS', 'cohort_id' => $cohort->id, 'duration_minutes' => 60, 'created_by' => $other->id];

    $this->actingAs($this->guru);
    Livewire::test(CreateExam::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
    expect(Exam::latest('id')->first()->created_by)->toBe($this->guru->id);

    $this->actingAs(User::factory()->withMfa()->admin()->create());
    Livewire::test(CreateExam::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
    expect(Exam::latest('id')->first()->created_by)->toBe($other->id);
});

it('menyimpan pengawas lain dari langkah Setelan', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    $pengawas = User::factory()->withMfa()->create();
    $this->actingAs($this->guru);

    Livewire::test(EditExamSettings::class, ['record' => $exam->getRouteKey()])
        ->set('supervisorIds', [$pengawas->id])->call('saveDraft');

    expect($exam->supervisors()->pluck('users.id')->all())->toBe([$pengawas->id]);
});

it('G-05: teks Arab dan teks soal diedit terpisah tetapi disimpan sebagai satu body', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    $this->actingAs($this->guru);
    $page = Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()])->call('add', 'mcq');
    $key = $page->get('selected');

    $page->set("questions.{$key}.arabic", "وَمَا خَلَقْتُ الْجِنَّ\nوَالْإِنْسَ <b>x</b>")
        ->set("questions.{$key}.body", '<p>Ayat di atas <b>tebal</b> <i>miring</i> <u>garis</u></p>')
        ->call('saveDraft');

    $body = $exam->questions()->first()->body;
    expect($body)->toBe('<p dir="rtl">وَمَا خَلَقْتُ الْجِنَّ</p><p dir="rtl">وَالْإِنْسَ &lt;b&gt;x&lt;/b&gt;</p>'
        .'<p dir="ltr">Ayat di atas <b>tebal</b> <i>miring</i> <u>garis</u></p>');

    // Dibuka lagi: Arab kembali ke kolomnya sendiri, format teks soal tetap.
    $reloaded = Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()]);
    $q = collect($reloaded->get('questions'))->first();
    expect($q['arabic'])->toBe("وَمَا خَلَقْتُ الْجِنَّ\nوَالْإِنْسَ <b>x</b>")
        ->and($q['body'])->toBe('<p dir="ltr">Ayat di atas <b>tebal</b> <i>miring</i> <u>garis</u></p>');
});

it('paragraf Arab berformat tidak dipindah ke kolom teks Arab (supaya formatnya tidak hilang)', function () {
    [$arabic, $rest] = QuestionHtml::splitArabic('<p dir="rtl"><b>بسم الله</b></p><p dir="ltr">Soal</p>');

    expect($arabic)->toBe('')->and($rest)->toBe('<p dir="rtl"><b>بسم الله</b></p><p dir="ltr">Soal</p>')
        ->and(QuestionHtml::splitArabic('<p dir="ltr">Soal</p><p dir="rtl">آية</p>'))->toBe(['', '<p dir="ltr">Soal</p><p dir="rtl">آية</p>']);
});

it('G-05: tombol naik/turun mengubah urutan soal', function () {
    $exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    $this->actingAs($this->guru);
    $page = Livewire::test(EditExamQuestions::class, ['record' => $exam->getRouteKey()])
        ->call('add', 'mcq')->call('add', 'true_false');
    [$first, $second] = array_keys($page->get('questions'));

    $page->call('move', $second, -1);
    expect(array_keys($page->get('questions')))->toBe([$second, $first]);

    $page->call('move', $second, -1); // sudah paling atas: tidak berubah
    expect(array_keys($page->get('questions')))->toBe([$second, $first]);
});

it('gambar soal hanya untuk guru ber-MFA yang berhak dan siswa dengan sesi aktif', function () {
    $exam = Exam::factory()->ready()->create(['created_by' => $this->guru->id]);
    $file = str_repeat('a', 40).'.png';
    Storage::disk('local')->put("soal/{$exam->id}/{$file}", 'PNGDATA');
    $url = "/media/soal/{$exam->id}/{$file}";

    $this->get($url)->assertNotFound();                                       // tanpa identitas
    $this->actingAs($this->guru)->get($url)->assertOk();                     // pengampu ber-MFA
    $this->actingAs(User::factory()->create(['id' => 9001]))->get($url)->assertNotFound(); // belum MFA
    $this->actingAs(User::factory()->withMfa()->create())->get($url)->assertNotFound();    // guru lain
    auth()->logout();

    $student = Student::factory()->create(['cohort_id' => $exam->cohort_id]);
    [$session, $token] = app(ExamLifecycle::class)->join($exam, $student);
    $cookie = [ExamDeviceCookie::name($exam->id), $session->id.'|'.$token];
    $this->withCookie(...$cookie)->get($url)->assertNotFound();             // masih di lobi
    app(ExamLifecycle::class)->start($exam);
    $this->withCookie(...$cookie)->get($url)->assertOk();                   // sesi aktif
    $this->withCookie($cookie[0], $session->id.'|salah')->get($url)->assertNotFound();
});

it('memuat Amiri dengan unicode-range supaya kurung pada teks Arab tidak terbalik (DECISIONS #38)', function () {
    // arabic-400.css tidak punya unicode-range, dan subset Arabnya hanya memuat "(" sehingga di
    // baris RTL "(" dan ")" tampil sebagai glyph yang sama. 400.css mengambil kurung dari subset Latin.
    foreach (['resources/css/exam.css', 'resources/css/filament/guru/theme.css'] as $file) {
        $css = file_get_contents(base_path($file));
        expect($css)->toContain('@fontsource/amiri/400.css')
            ->not->toContain('@fontsource/amiri/arabic-400.css');
    }
});
