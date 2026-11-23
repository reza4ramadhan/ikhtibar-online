<?php

namespace App\Filament\Resources\Cohorts\RelationManagers;

use App\Exports\StudentRosterTemplate;
use App\Models\Cohort;
use App\Models\Student;
use App\Services\StudentRosterImporter;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

/** Daftar siswa satu kelas + "Perbarui daftar siswa" dari Excel (G-03). */
class StudentsRelationManager extends RelationManager
{
    protected static string $relationship = 'students';

    protected static ?string $title = 'Siswa';

    protected static ?string $modelLabel = 'siswa';

    public function form(Schema $schema): Schema
    {
        /** @var Cohort $cohort */
        $cohort = $this->getOwnerRecord();

        return $schema->components([
            TextInput::make('roll_number')->label('Nomor absen')->integer()->minValue(1)->maxValue(65535)->required()
                ->rule(fn (?Student $record) => Rule::unique('students', 'roll_number')
                    ->where('cohort_id', $cohort->id)->ignore($record?->id)),
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            TextInput::make('student_number')->label('Nomor induk')->maxLength(50)->unique(ignoreRecord: true)
                ->helperText('Opsional. Dipakai untuk ekspor nilai ke SIATA.'),
            Toggle::make('is_active')->label('Aktif')->default(true)
                ->helperText('Siswa nonaktif tidak muncul di daftar "Pilih nama".'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('roll_number')->label('No.')->sortable(),
                TextColumn::make('name')->label('Nama')->searchable(),
                TextColumn::make('student_number')->label('Nomor induk')->placeholder('—')->searchable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort('roll_number')
            ->filters([TernaryFilter::make('is_active')->label('Aktif')->default(true)])
            ->headerActions([
                Action::make('template')->label('Unduh template Excel')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                    ->action(fn () => Excel::download(new StudentRosterTemplate, 'template-daftar-siswa.xlsx')),
                $this->importAction(),
                CreateAction::make()->label('Tambah siswa'),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    private function importAction(): Action
    {
        return Action::make('import')->label('Perbarui daftar dari Excel')->icon(Heroicon::OutlinedArrowUpTray)
            ->modalDescription('Kolom: no, nama, nomor_induk (opsional). Nama dicocokkan dengan nomor absen. Siswa yang tidak ada di file dinonaktifkan. Kalau ada satu baris salah, seluruh file ditolak.')
            ->modalSubmitActionLabel('Simpan daftar')
            ->schema([
                FileUpload::make('file')->label('File (.xlsx / .csv)')->required()->storeFiles(false)
                    ->maxSize(2048)
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'text/csv', 'text/plain', 'application/csv',
                    ]),
            ])
            ->action(function (array $data, Action $action, StudentRosterImporter $importer) {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                /** @var Cohort $cohort */
                $cohort = $this->getOwnerRecord();

                $result = $importer->preview($cohort, $file->getRealPath());

                if (! $result['valid']) {
                    $bad = collect($result['rows'])->filter(fn ($r) => $r['errors'] !== []);
                    $lines = $bad->take(12)->map(fn ($r) => "Baris {$r['row']}: ".implode(', ', $r['errors']))->implode("\n");
                    Notification::make()->danger()->persistent()
                        ->title($result['rows'] === [] ? 'File kosong atau judul kolom tidak dikenali' : "{$bad->count()} baris ditolak. Tidak ada yang disimpan.")
                        ->body($lines.($bad->count() > 12 ? "\n…" : '')."\nPerbaiki file lalu unggah ulang.")
                        ->send();
                    $action->halt();
                }

                $stats = $importer->apply($cohort, $result['rows']);
                Notification::make()->success()->title('Daftar siswa diperbarui')
                    ->body("{$stats['created']} baru, {$stats['updated']} diubah, {$stats['deactivated']} dinonaktifkan.")
                    ->send();
            });
    }
}
