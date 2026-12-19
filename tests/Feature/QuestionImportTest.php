<?php

use App\Contracts\QuestionExtractor;
use App\Enums\ExamStatus;
use App\Enums\ImportStatus;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Jobs\ProcessImportBatch;
use App\Models\Exam;
use App\Models\ImportBatch;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamReadiness;
use App\Services\QuestionImport\DeepSeekQuestionExtractor;
use App\Services\QuestionImport\ExtractionFailed;
use App\Services\QuestionImport\ExtractionResult;
use App\Services\QuestionImport\ImportSchema;
use App\Services\QuestionImport\QuestionImporter;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/** Extractor palsu: mengembalikan JSON yang disiapkan test, tanpa memanggil API. */
class FakeQuestionExtractor implements QuestionExtractor
{
    public static mixed $next = null;

    public function provider(): string
    {
        return 'fake';
    }

    public function model(): string
    {
        return 'fake-model';
    }

    public function configured(): bool
    {
        return true;
    }

    public function extract(string $pdfPath, string $originalName): ExtractionResult
    {
        $next = self::$next;
        if ($next instanceof Throwable) {
            throw $next;
        }

        return new ExtractionResult(json_encode($next), $next);
    }
}

function aiItems(): array
{
    return ['questions' => [
        [
            'type' => 'mcq',
            'arabic' => 'إِنَّمَا الْأَعْمَالُ بِالنِّيَّاتِ',
            'body' => 'Hadits di atas tentang <b>apa</b>?',
            'options' => [
                ['body' => 'Niat', 'is_correct' => true],
                ['body' => 'Wudhu', 'is_correct' => false],
                ['body' => 'Shalat', 'is_correct' => false],
            ],
            'confidence' => 0.9,
            'notes' => '',
        ],
        [
            'type' => 'true_false',
            'arabic' => '',
            'body' => 'Wudhu batal karena tidur nyenyak.',
            'options' => [['body' => 'Benar', 'is_correct' => false], ['body' => 'Salah', 'is_correct' => true]],
            'confidence' => 0.55,
            'notes' => 'Kunci tidak tertera di PDF',
        ],
    ]];
}

function queuedBatch(Exam $exam, User $user): ImportBatch
{
    Storage::disk('local')->put('imports/abc.pdf', '%PDF-1.4 test');
    $batch = new ImportBatch;
    $batch->exam()->associate($exam);
    $batch->uploaded_by = $user->id;
    $batch->file_path = 'imports/abc.pdf';
    $batch->original_name = 'UTS Hadits.pdf';
    $batch->provider = 'fake';
    $batch->model = 'fake-model';
    $batch->save();

    return $batch;
}

beforeEach(function () {
    Storage::fake('local');
    app()->instance(QuestionExtractor::class, new FakeQuestionExtractor);
    FakeQuestionExtractor::$next = aiItems();

    Filament::setCurrentPanel(Filament::getPanel('guru'));
    $this->guru = User::factory()->withMfa()->create();
    $this->exam = Exam::factory()->create(['created_by' => $this->guru->id]);
    Student::factory()->create(['cohort_id' => $this->exam->cohort_id]);
});

describe('skema keluaran AI', function () {
    it('menerima keluaran yang valid', function () {
        $items = (new ImportSchema)->validate(aiItems());

        expect($items)->toHaveCount(2)
            ->and($items[0]['options'][0])->toBe(['body' => 'Niat', 'is_correct' => true])
            ->and($items[1]['confidence'])->toBe(0.55);
    });

    it('menolak field yang tidak dikenal, kunci ganda, dan bentuk yang salah', function (mixed $decoded, string $message) {
        $decoded = $decoded instanceof Closure ? $decoded() : $decoded;
        expect(fn () => (new ImportSchema)->validate($decoded))->toThrow(ExtractionFailed::class, $message);
    })->with([
        'field tak dikenal' => [fn () => aiItems() + ['extra' => 1], 'objek {"questions"'],
        'field soal tak dikenal' => [function () {
            $d = aiItems();
            $d['questions'][0]['action'] = 'publish';

            return $d;
        }, 'field tidak dikenal "action"'],
        'kunci ganda' => [function () {
            $d = aiItems();
            $d['questions'][0]['options'][1]['is_correct'] = true;

            return $d;
        }, 'kunci jawaban lebih dari satu'],
        'jenis esai' => [function () {
            $d = aiItems();
            $d['questions'][0]['type'] = 'essay';

            return $d;
        }, 'jenis soal tidak dikenal'],
        'is_correct bukan boolean' => [function () {
            $d = aiItems();
            $d['questions'][0]['options'][0]['is_correct'] = 'ya';

            return $d;
        }, 'is_correct harus true/false'],
        'daftar kosong' => [['questions' => []], 'tidak menemukan soal'],
        'array polos' => [[['body' => 'x']], 'objek {"questions"'],
    ]);
});

it('memproses PDF menjadi draf soal yang wajib ditinjau (GUIDE §10)', function () {
    $batch = queuedBatch($this->exam, $this->guru);

    ProcessImportBatch::dispatchSync($batch->id);

    $batch->refresh();
    expect($batch->status)->toBe(ImportStatus::NeedsReview)
        ->and($batch->question_count)->toBe(2)
        ->and($batch->raw_response)->toContain('Niat');

    $questions = $this->exam->questions()->with('options')->get();
    expect($questions)->toHaveCount(2)
        ->and($questions->pluck('status')->unique()->all())->toBe([QuestionStatus::Draft])
        ->and($questions->pluck('source')->unique()->all())->toBe([QuestionSource::AiImport])
        // Teks Arab jadi paragraf RTL; HTML dari AI di-escape (bukan dirender).
        ->and($questions[0]->body)->toBe('<p dir="rtl">إِنَّمَا الْأَعْمَالُ بِالنِّيَّاتِ</p><p dir="ltr">Hadits di atas tentang &lt;b&gt;apa&lt;/b&gt;?</p>')
        ->and($questions[0]->correctOption()->body)->toBe('Niat')
        ->and($questions[1]->options->pluck('body')->all())->toBe(['Benar', 'Salah'])
        ->and($questions[1]->correctOption()->body)->toBe('Salah')
        ->and($questions[1]->ai_notes)->toBe('Kunci tidak tertera di PDF');

    // Lobi tidak bisa dibuka selama ada draf.
    expect(app(ExamReadiness::class)->problems($this->exam))->toContain('Soal 1 — draf impor AI belum disetujui');
});

it('menandai batch gagal kalau keluaran AI tidak lolos skema, tanpa membuat soal', function () {
    FakeQuestionExtractor::$next = ['questions' => [['type' => 'mcq', 'body' => 'x', 'options' => [], 'confidence' => 2]]];
    $batch = queuedBatch($this->exam, $this->guru);

    ProcessImportBatch::dispatchSync($batch->id);

    $batch->refresh();
    expect($batch->status)->toBe(ImportStatus::Failed)
        ->and($batch->error)->toContain('tidak lolos pemeriksaan')
        ->and($batch->raw_response)->not->toBeNull()
        ->and($batch->file_deleted_at)->not->toBeNull()
        ->and($this->exam->questions()->count())->toBe(0);
    Storage::disk('local')->assertMissing('imports/abc.pdf');
});

it('tidak menambah soal ke ujian yang sudah dimulai', function () {
    $batch = queuedBatch($this->exam, $this->guru);
    $this->exam->forceFill(['status' => ExamStatus::Open])->save();

    ProcessImportBatch::dispatchSync($batch->id);

    expect($batch->refresh()->status)->toBe(ImportStatus::Failed)
        ->and($this->exam->questions()->count())->toBe(0);
});

it('mencoba lagi saat gangguan sementara, lalu gagal dengan pesan yang jelas', function () {
    FakeQuestionExtractor::$next = new ExtractionFailed('Server DeepSeek sedang bermasalah.', retryable: true);
    $batch = queuedBatch($this->exam, $this->guru);
    $importer = app(QuestionImporter::class);

    expect($importer->process($batch, canRetry: true))->toBeTrue()
        ->and($batch->refresh()->status)->toBe(ImportStatus::Queued);

    expect($importer->process($batch, canRetry: false))->toBeFalse()
        ->and($batch->refresh()->status)->toBe(ImportStatus::Failed)
        ->and($batch->error)->toBe('Server DeepSeek sedang bermasalah.');
});

describe('editor G-05', function () {
    beforeEach(function () {
        $this->actingAs($this->guru);
        $this->batch = queuedBatch($this->exam, $this->guru);
        ProcessImportBatch::dispatchSync($this->batch->id);
    });

    it('menampilkan draf dengan catatan AI dan menolak persetujuan soal yang belum lengkap', function () {
        $page = Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()])
            ->assertSee('Draf AI')
            ->assertSee('2 dari 2 soal belum ditinjau');
        $keys = array_keys($page->get('questions'));

        $page->call('select', $keys[1])->assertSee('Kunci tidak tertera di PDF')->assertSee('55%');

        // Kosongkan opsi soal 1 → belum lengkap → tidak bisa disetujui.
        $opt = array_key_first($page->get("questions.{$keys[0]}.options"));
        $page->set("questions.{$keys[0]}.options.{$opt}.body", '')
            ->call('approve', $keys[0])
            ->assertSet('saveError', 'Soal 1: lengkapi dulu (opsi) sebelum disetujui.');

        expect(Question::where('status', QuestionStatus::Draft)->count())->toBe(2);
    });

    it('menyetujui draf satu per satu, mencatat audit, dan menuntaskan batch', function () {
        $page = Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()]);
        // Kunci lokal dibuat ulang setiap kali state dimuat dari DB (setelah simpan).
        $page->call('approve', array_keys($page->get('questions'))[0]);
        expect($this->batch->refresh()->status)->toBe(ImportStatus::NeedsReview);

        $page->call('approve', array_keys($page->get('questions'))[1])->assertSet('saveError', null);

        $questions = $this->exam->questions()->get();
        expect($questions->pluck('status')->unique()->all())->toBe([QuestionStatus::Approved])
            ->and($questions->pluck('approved_by')->unique()->all())->toBe([$this->guru->id])
            ->and(Activity::where('event', 'question.approved')->count())->toBe(2);

        $this->batch->refresh();
        expect($this->batch->status)->toBe(ImportStatus::Done)
            ->and($this->batch->file_deleted_at)->not->toBeNull();
        Storage::disk('local')->assertMissing('imports/abc.pdf');
    });

    it('tidak bisa menyetujui lewat state palsu tanpa tercatat', function () {
        // "Simpan draf" biasa tidak mengubah status draf.
        $page = Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()]);
        $page->call('saveDraft');

        expect(Question::where('status', QuestionStatus::Draft)->count())->toBe(2);
    });

    it('tidak menghapus soal hasil impor yang selesai saat guru sedang mengedit', function () {
        $page = Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()]);

        // Impor kedua selesai setelah halaman dibuka.
        FakeQuestionExtractor::$next = ['questions' => [aiItems()['questions'][1]]];
        $second = queuedBatch($this->exam, $this->guru);
        ProcessImportBatch::dispatchSync($second->id);

        $page->call('add', 'info')->set('questions.'.$page->get('selected').'.body', 'Petunjuk')->call('saveDraft');

        expect($this->exam->questions()->count())->toBe(4)
            ->and($page->get('questions'))->toHaveCount(4)
            ->and($this->exam->questions()->orderBy('sort_order')->get()->last()->import_batch_id)->toBe($second->id);
    });
});

describe('unggah PDF', function () {
    beforeEach(function () {
        $this->actingAs($this->guru);
        Queue::fake();
    });

    it('menyimpan PDF di disk privat dengan nama acak lalu mengantrekan job', function () {
        $pdf = UploadedFile::fake()->createWithContent('UTS Fiqih.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

        Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()])
            ->callAction('importPdf', data: ['pdf' => $pdf])
            ->assertHasNoActionErrors();

        $batch = ImportBatch::sole();
        expect($batch->status)->toBe(ImportStatus::Queued)
            ->and($batch->original_name)->toBe('UTS Fiqih.pdf')
            ->and($batch->file_path)->toStartWith('imports/')
            ->and($batch->file_path)->not->toContain('UTS');
        Storage::disk('local')->assertExists($batch->file_path);
        Queue::assertPushed(ProcessImportBatch::class, fn ($job) => $job->batchId === $batch->id);
        expect(Activity::where('event', 'import.uploaded')->count())->toBe(1);
    });

    it('menolak file yang bukan PDF walau namanya .pdf', function () {
        // Di test, Livewire memakai MIME yang dideklarasikan; di produksi MIME dideteksi dari isi file.
        $fake = UploadedFile::fake()->create('soal.pdf', 1, 'text/x-php');

        Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()])
            ->callAction('importPdf', data: ['pdf' => $fake])
            ->assertHasActionErrors(['pdf']);

        expect(ImportBatch::count())->toBe(0);
    });

    it('membatasi 10 impor per jam per pengguna', function () {
        foreach (range(1, 11) as $i) {
            $pdf = UploadedFile::fake()->createWithContent("s{$i}.pdf", "%PDF-1.4\n%%EOF");
            Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()])
                ->callAction('importPdf', data: ['pdf' => $pdf]);
        }

        expect(ImportBatch::count())->toBe(10);
    });

    it('tidak menampilkan tombol impor di ujian yang sudah dimulai', function () {
        $this->exam->forceFill(['status' => ExamStatus::Closed])->save();

        Livewire::test(EditExamQuestions::class, ['record' => $this->exam->getRouteKey()])
            ->assertActionHidden('importPdf');
    });
});

describe('DeepSeek', function () {
    function deepseek(): DeepSeekQuestionExtractor
    {
        return new DeepSeekQuestionExtractor([
            'key' => 'sk-test', 'base_url' => 'https://api.deepseek.com', 'model' => 'deepseek-flash',
            'reasoning_effort' => 'low', 'max_tokens' => 32000, 'timeout' => 30,
        ]);
    }

    it('mengunggah PDF ke Files API lalu meminta JSON dengan file_id, dan menghapus filenya', function () {
        Storage::disk('local')->put('imports/x.pdf', '%PDF-1.4');
        Http::fake([
            'api.deepseek.com/files' => Http::response(['id' => 'file-api-123', 'object' => 'file']),
            'api.deepseek.com/chat/completions' => Http::response(['choices' => [[
                'finish_reason' => 'stop', 'message' => ['content' => json_encode(aiItems())],
            ]]]),
            'api.deepseek.com/files/*' => Http::response(['id' => 'file-api-123', 'deleted' => true]),
        ]);

        $result = deepseek()->extract(Storage::disk('local')->path('imports/x.pdf'), 'x.pdf');

        expect($result->decoded)->toBe(aiItems());
        Http::assertSent(function (HttpRequest $r) {
            if ($r->url() !== 'https://api.deepseek.com/files') {
                return false;
            }
            $names = array_column($r->data(), 'name');

            return $r->hasHeader('Authorization', 'Bearer sk-test')
                && $names[0] === 'purpose' && end($names) === 'file'
                && $r->data()[0]['contents'] === 'text_recognition';
        });
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.deepseek.com/chat/completions'
            && $r['model'] === 'deepseek-flash'
            && $r['response_format'] === ['type' => 'json_object']
            && $r['messages'][1]['content'][0] === ['type' => 'file', 'file_id' => 'file-api-123']
            && str_contains($r['messages'][0]['content'], 'json'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === 'https://api.deepseek.com/files/file-api-123');
    });

    it('memberi pesan jelas saat saldo habis', function () {
        Storage::disk('local')->put('imports/x.pdf', '%PDF-1.4');
        Http::fake(['api.deepseek.com/files' => Http::response(['error' => ['message' => 'Insufficient Balance']], 402)]);

        expect(fn () => deepseek()->extract(Storage::disk('local')->path('imports/x.pdf'), 'x.pdf'))
            ->toThrow(ExtractionFailed::class, 'Saldo DeepSeek habis');
    });

    it('menolak jawaban yang terpotong dan tetap menghapus file di DeepSeek', function () {
        Storage::disk('local')->put('imports/x.pdf', '%PDF-1.4');
        Http::fake([
            'api.deepseek.com/files' => Http::response(['id' => 'file-api-9']),
            'api.deepseek.com/chat/completions' => Http::response(['choices' => [['finish_reason' => 'length', 'message' => ['content' => '{"questions": [']]]]),
            'api.deepseek.com/files/*' => Http::response(['deleted' => true]),
        ]);

        expect(fn () => deepseek()->extract(Storage::disk('local')->path('imports/x.pdf'), 'x.pdf'))
            ->toThrow(ExtractionFailed::class, 'terpotong');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
    });

    it('tidak memanggil API tanpa API key', function () {
        Http::fake();
        $extractor = new DeepSeekQuestionExtractor(['key' => null]);

        expect($extractor->configured())->toBeFalse()
            ->and(fn () => $extractor->extract('/tmp/x.pdf', 'x.pdf'))->toThrow(ExtractionFailed::class, 'DEEPSEEK_API_KEY');
        Http::assertNothingSent();
    });
});

it('menghapus PDF sumber yang lebih tua dari 30 hari', function () {
    $batch = queuedBatch($this->exam, $this->guru);
    $batch->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->artisan('imports:prune')->assertSuccessful();

    expect($batch->refresh()->file_deleted_at)->not->toBeNull();
    Storage::disk('local')->assertMissing('imports/abc.pdf');
});

it('tidak pernah mengirim catatan atau keyakinan AI ke siswa', function () {
    $batch = queuedBatch($this->exam, $this->guru);
    ProcessImportBatch::dispatchSync($batch->id);

    expect(Question::first()->toArray())->not->toHaveKeys(['ai_notes', 'ai_confidence', 'explanation']);
});

it('job impor membawa batas percobaan dan waktu ke antrean database (atribut #[Tries]/#[Timeout])', function () {
    Queue::connection('database')->push(new ProcessImportBatch(1));

    $payload = json_decode((string) DB::table('jobs')->value('payload'), true);

    expect($payload['maxTries'])->toBe(ProcessImportBatch::MAX_TRIES)
        ->and($payload['maxTries'])->toBe(3)
        ->and($payload['timeout'])->toBe(600);
});
