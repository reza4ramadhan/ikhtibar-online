<?php

namespace App\Filament\Pages;

use App\Exports\CohortPeriodRecapExport;
use App\Exports\StudentRosterTemplate;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Period;
use App\Models\Student;
use App\Services\StudentRosterImporter;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Maatwebsite\Excel\Facades\Excel;

/**
 * G-03 Kelas & Siswa: daftar kelas di kiri, daftar siswa + "Perbarui daftar siswa" di kanan.
 * Pratinjau unggahan dikunci (#[Locked]) dan divalidasi ulang di server saat disimpan.
 */
class KelasSiswa extends Page implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationLabel = 'Kelas & Siswa';

    protected static ?string $title = 'Kelas & Siswa';

    protected static ?string $slug = 'kelas-siswa';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.kelas-siswa';

    #[Url(as: 'kelas')]
    public ?int $cohortId = null;

    /** @var TemporaryUploadedFile|null */
    public $upload = null;

    /** @var array{rows: list<array<string, mixed>>, valid: bool}|null */
    #[Locked]
    public ?array $preview = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Cohort::class);
    }

    public function getSubheading(): ?string
    {
        return 'Persiapan kelas';
    }

    public function mount(): void
    {
        if (! Cohort::whereKey($this->cohortId)->exists()) {
            $this->cohortId = Cohort::orderBy('name')->value('id');
        }
    }

    public function cohort(): ?Cohort
    {
        return $this->cohortId ? Cohort::find($this->cohortId) : null;
    }

    public function selectCohort(int $id): void
    {
        abort_unless(Cohort::whereKey($id)->exists(), 404);
        $this->cohortId = $id;
        $this->cancelPreview();
    }

    public function updatedUpload(): void
    {
        $this->validate(['upload' => ['required', 'file', 'max:2048', 'mimes:xlsx,csv,txt']], [
            'upload.mimes' => 'File harus .xlsx atau .csv.',
            'upload.max' => 'File maksimal 2 MB.',
        ]);
        $cohort = $this->cohort();
        abort_if($cohort === null, 403);
        $this->authorize('update', $cohort);

        $path = $this->upload->getRealPath();
        if ($this->upload->getClientOriginalExtension() === 'csv' && ! str_ends_with($path, '.csv')) {
            // PhpSpreadsheet memilih pembaca dari ekstensi.
            copy($path, $path .= '.csv');
        }

        try {
            $this->preview = app(StudentRosterImporter::class)->preview($cohort, $path);
        } catch (\Throwable $e) {
            report($e);
            $this->preview = null;
            Notification::make()->danger()->title('File tidak bisa dibaca')->body('Pastikan memakai template Excel dari halaman ini.')->send();
        }
        $this->upload = null;
    }

    public function cancelPreview(): void
    {
        $this->preview = null;
        $this->upload = null;
    }

    public function saveRoster(): void
    {
        $cohort = $this->cohort();
        abort_if($cohort === null || $this->preview === null, 403);
        $this->authorize('update', $cohort);

        // Validasi ulang dari data pratinjau (jangan percaya state klien).
        $raw = collect($this->preview['rows'])->sortBy('row')->map(fn ($r) => [
            'no' => $r['roll_number'], 'nama' => $r['name'], 'nomor_induk' => $r['student_number'],
        ]);
        $importer = app(StudentRosterImporter::class);
        $result = $importer->validate($cohort, $raw);
        if (! $result['valid']) {
            $this->preview = $result;
            Notification::make()->danger()->title('Daftar belum valid')->send();

            return;
        }

        $stats = $importer->apply($cohort, $result['rows']);
        $this->preview = null;
        Notification::make()->success()->title('Daftar siswa diperbarui')
            ->body("{$stats['created']} baru, {$stats['updated']} diubah, {$stats['deactivated']} dinonaktifkan.")->send();
    }

    public function templateAction(): Action
    {
        return Action::make('template')->label('Unduh template Excel')->color('gray')
            ->action(fn () => Excel::download(new StudentRosterTemplate, 'template-daftar-siswa.xlsx'));
    }

    /** Rekap nilai kelas per periode (GUIDE §9): matriks siswa × ujian, Total, Rata-rata. */
    public function recapAction(): Action
    {
        return Action::make('recap')->label('Unduh rekap nilai')->color('gray')
            ->modalHeading('Rekap nilai per periode')
            ->modalDescription('Berisi ujian kelas ini yang sudah ditutup pada periode terpilih.')
            ->schema([
                Select::make('period_id')->label('Periode')->required()
                    ->options(fn () => Period::query()
                        ->whereIn('id', Exam::query()->where('cohort_id', $this->cohortId)->whereNotNull('period_id')->select('period_id'))
                        ->orderByDesc('id')->get()->mapWithKeys(fn (Period $p) => [$p->id => "{$p->name} ({$p->academic_year})"])),
            ])
            ->modalSubmitActionLabel('Unduh Excel')
            ->action(function (array $data) {
                $cohort = $this->cohort();
                abort_if($cohort === null, 403);
                $this->authorize('view', $cohort);
                $period = Period::findOrFail($data['period_id']);
                Audit::log('cohort.recap_exported', $cohort, ['period_id' => $period->id]);

                return Excel::download(new CohortPeriodRecapExport($cohort, $period),
                    'rekap-'.Str::slug($cohort->name.'-'.$period->name).'.xlsx');
            });
    }

    public function newCohortAction(): Action
    {
        return Action::make('newCohort')->label('+ Kelas baru')->color('gray')
            ->authorize(fn () => Gate::allows('create', Cohort::class))
            ->schema([
                TextInput::make('name')->label('Nama kelas')->placeholder('Kelas 12-A')->required()->maxLength(255),
                TextInput::make('academic_year')->label('Tahun ajaran')->placeholder('2026-2027')->maxLength(20),
            ])
            ->action(function (array $data) {
                $cohort = new Cohort($data);
                $cohort->created_by = auth()->id();
                $cohort->save();
                $this->selectCohort($cohort->id);
                Notification::make()->success()->title('Kelas dibuat')->send();
            });
    }

    public function editCohortAction(): Action
    {
        return Action::make('editCohort')->label('Ubah kelas')->color('gray')->size('sm')
            ->fillForm(fn () => $this->cohort()?->only(['name', 'academic_year']))
            ->schema([
                TextInput::make('name')->label('Nama kelas')->required()->maxLength(255),
                TextInput::make('academic_year')->label('Tahun ajaran')->maxLength(20),
            ])
            ->action(function (array $data) {
                $cohort = $this->cohort();
                abort_if($cohort === null, 403);
                $this->authorize('update', $cohort);
                $cohort->update($data);
            });
    }

    public function studentAction(): Action
    {
        return Action::make('student')
            ->label(fn (array $arguments) => isset($arguments['studentId']) ? 'Ubah' : '+ Tambah siswa')
            ->color('gray')->size('sm')
            ->modalHeading(fn (array $arguments) => isset($arguments['studentId']) ? 'Ubah siswa' : 'Tambah siswa')
            ->fillForm(fn (array $arguments) => isset($arguments['studentId'])
                ? $this->ownStudent($arguments['studentId'])->only(['roll_number', 'name', 'student_number', 'is_active'])
                : ['is_active' => true, 'roll_number' => ($this->cohort()?->students()->max('roll_number') ?? 0) + 1])
            ->schema(fn (array $arguments) => [
                TextInput::make('roll_number')->label('Nomor absen')->integer()->minValue(1)->maxValue(65535)->required()
                    ->rule(Rule::unique('students', 'roll_number')->where('cohort_id', $this->cohortId)->ignore($arguments['studentId'] ?? null)),
                TextInput::make('name')->label('Nama')->required()->maxLength(255),
                TextInput::make('student_number')->label('Nomor induk (opsional)')->maxLength(50)
                    ->rule(Rule::unique('students', 'student_number')->ignore($arguments['studentId'] ?? null)),
                Toggle::make('is_active')->label('Aktif')->helperText('Siswa nonaktif tidak muncul di daftar "Pilih nama".'),
            ])
            ->action(function (array $data, array $arguments) {
                $cohort = $this->cohort();
                abort_if($cohort === null, 403);
                $this->authorize('update', $cohort);
                $student = isset($arguments['studentId']) ? $this->ownStudent($arguments['studentId']) : new Student;
                $student->fill($data);
                $student->cohort()->associate($cohort);
                $student->save();
                Notification::make()->success()->title('Data siswa disimpan')->send();
            });
    }

    /** Siswa harus milik kelas yang sedang dibuka (cegah IDOR lewat argumen aksi). */
    private function ownStudent(mixed $id): Student
    {
        return Student::query()->where('cohort_id', $this->cohortId)->findOrFail($id);
    }

    protected function getViewData(): array
    {
        $cohort = $this->cohort();

        return [
            'cohorts' => Cohort::query()->orderBy('name')
                ->withCount(['students as active_count' => fn ($q) => $q->where('is_active', true)])->get(),
            'cohort' => $cohort,
            'students' => $cohort?->students()->orderBy('is_active', 'desc')->orderBy('roll_number')->get() ?? collect(),
        ];
    }
}
