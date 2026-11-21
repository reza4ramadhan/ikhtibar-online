<?php

namespace App\Filament\Resources\Exams\Schemas;

use App\Enums\ExamStatus;
use App\Enums\ResultVisibility;
use App\Models\Cohort;
use App\Models\Exam;
use App\Services\ExamReadiness;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Editor ujian: 1. Info (G-04), 2. Soal (G-05), 3. Setelan & cek (G-06). */
class ExamForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('editor')->persistTabInQueryString()->columnSpanFull()->tabs([
                Tab::make('1. Info')->schema(static::infoFields()),
                Tab::make('2. Soal')->schema([static::questionsRepeater()]),
                Tab::make('3. Setelan & cek')->schema([
                    Grid::make(['default' => 1, 'lg' => 2])->schema([
                        Section::make('Setelan')->schema(static::settingsFields()),
                        Section::make('Cek kelengkapan')->schema([static::readiness()]),
                    ]),
                ]),
            ]),
        ]);
    }

    /** Soal & info tidak bisa diubah setelah ujian dimulai (GUIDE §5 aturan 9). */
    public static function locked(?Exam $record): bool
    {
        return $record !== null && ! $record->status->questionsEditable();
    }

    private static function infoFields(): array
    {
        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('title')->label('Judul ujian')->placeholder('Aqidah I — UTS')
                    ->required()->maxLength(255)->columnSpanFull(),
                Select::make('subject_id')->label('Mata pelajaran')->relationship('subject', 'name')
                    ->searchable()->preload()->required(),
                Select::make('period_id')->label('Periode')->relationship('period', 'name')
                    ->getOptionLabelFromRecordUsing(fn ($r) => "{$r->name} ({$r->academic_year})")
                    ->preload(),
                Select::make('cohort_id')->label('Kelas peserta')->relationship('cohort', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Cohort $c) => $c->name.' · '.$c->students()->where('is_active', true)->count().' siswa')
                    ->searchable()->preload()->required(),
                TextInput::make('duration_minutes')->label('Durasi (menit)')->integer()->minValue(5)->maxValue(600)
                    ->default(90)->required(),
                DateTimePicker::make('ends_at')->label('Batas akhir mutlak (opsional)')
                    ->timezone(config('app.display_timezone'))->seconds(false)
                    ->helperText('Waktu siswa tidak akan melewati jam ini, walau ada tambahan waktu.'),
                Select::make('supervisors')->label('Pengawas lain')->multiple()
                    ->relationship('supervisors', 'name', fn ($query) => $query->where('is_active', true))
                    ->preload()
                    ->helperText('Pengampu (pembuat ujian) selalu bisa mengawasi.'),
            ])->disabled(fn (?Exam $record) => static::locked($record)),
        ];
    }

    private static function questionsRepeater(): Repeater
    {
        return Repeater::make('questions')->hiddenLabel()
            ->schema([
                Hidden::make('id'),
                Grid::make(['default' => 1, 'md' => 3])->schema([
                    ToggleButtons::make('type')->label('Jenis')->inline()->required()->live()
                        ->options(['mcq' => 'Pilihan ganda', 'true_false' => 'Benar/salah', 'info' => 'Blok info'])
                        ->default('mcq')->columnSpan(['md' => 2]),
                    TextInput::make('points')->label('Poin')->numeric()->minValue(0)->maxValue(999)->default(1)
                        ->helperText('Tanpa nilai minus')
                        ->visible(fn (Get $get) => $get('type') !== 'info'),
                ]),
                Textarea::make('body')->label(fn (Get $get) => $get('type') === 'info' ? 'Isi petunjuk' : 'Teks soal')
                    ->rows(4)->autosize()->maxLength(20000)
                    ->extraInputAttributes(['dir' => 'auto'])
                    ->helperText('Tempel dari Word: teks Arab dan harakat dipertahankan. Baris baru dipertahankan.'),
                Repeater::make('options')->label('Opsi (nyalakan "Kunci" pada jawaban yang benar)')
                    ->visible(fn (Get $get) => $get('type') === 'mcq')
                    ->table([
                        TableColumn::make('Teks opsi'),
                        TableColumn::make('Kunci')->width('90px'),
                    ])
                    ->schema([
                        TextInput::make('body')->hiddenLabel()->placeholder('Teks opsi')->maxLength(2000)
                            ->extraInputAttributes(['dir' => 'auto']),
                        Toggle::make('is_correct')->hiddenLabel()->live()
                            ->afterStateUpdated(fn ($state, Set $set, Get $get, Toggle $component) => static::onlyOneCorrect($state, $set, $get, $component)),
                        Hidden::make('id'),
                    ])
                    ->default(fn () => array_fill(0, 4, ['body' => '', 'is_correct' => false]))
                    ->minItems(2)->maxItems(8)->reorderableWithButtons()->addActionLabel('+ Opsi'),
                ToggleButtons::make('tf_answer')->label('Jawaban benar')->inline()
                    ->options(['true' => 'Benar', 'false' => 'Salah'])->default('true')
                    ->visible(fn (Get $get) => $get('type') === 'true_false'),
            ])
            ->itemLabel(fn (array $state) => static::itemLabel($state))
            ->default([])
            ->collapsible()->cloneable()->reorderableWithButtons()
            ->addActionLabel('+ Soal')
            ->disabled(fn (?Exam $record) => static::locked($record));
    }

    /** Toggle "Kunci" berperilaku seperti radio: menyalakan satu mematikan yang lain. */
    private static function onlyOneCorrect(mixed $state, Set $set, Get $get, Toggle $component): void
    {
        if (! $state) {
            return;
        }
        $current = Str::of($component->getContainer()->getStatePath())->afterLast('.')->toString();
        foreach (array_keys($get('../../options') ?? []) as $key) {
            if ((string) $key !== $current) {
                $set("../../options.{$key}.is_correct", false);
            }
        }
    }

    private static function itemLabel(array $state): string
    {
        $type = match ($state['type'] ?? 'mcq') {
            'info' => 'Info', 'true_false' => 'Benar/salah', default => 'Pilihan ganda',
        };
        $body = Str::limit(trim(preg_replace('/\s+/u', ' ', (string) ($state['body'] ?? ''))), 70);

        return $type.' · '.($body !== '' ? $body : '(belum ada teks)');
    }

    private static function settingsFields(): array
    {
        return [
            Grid::make(1)->schema([
                Toggle::make('shuffle_questions')->label('Acak urutan soal')->default(true)
                    ->helperText('Blok info tetap di posisinya.'),
                Toggle::make('shuffle_options')->label('Acak urutan opsi')->default(true)
                    ->helperText('Tidak berlaku untuk benar/salah.'),
                Toggle::make('lock_answered_questions')->label('Tutup soal yang sudah dijawab')
                    ->helperText('Saat siswa pindah soal, jawabannya tidak bisa diubah lagi.'),
            ])->disabled(fn (?Exam $record) => static::locked($record)),
            Select::make('result_visibility')->label('Hasil untuk siswa')->required()
                ->options([
                    ResultVisibility::None->value => 'Tidak ditampilkan',
                    ResultVisibility::Score->value => 'Skor saja, setelah hasil dirilis',
                ])
                ->default(ResultVisibility::None->value),
            Text::make('Kunci jawaban dan pembahasan tidak pernah tampil ke siswa.'),
        ];
    }

    private static function readiness(): Callout
    {
        $problems = fn (?Exam $record) => $record && $record->status === ExamStatus::Draft
            ? app(ExamReadiness::class)->problems($record)
            : [];

        return Callout::make(fn (?Exam $record) => match (true) {
            $record === null => 'Simpan ujian dulu untuk menjalankan cek kelengkapan.',
            $record->status !== ExamStatus::Draft => 'Ujian sudah '.$record->status->label().'.',
            $problems($record) === [] => 'Semua lengkap. Tombol "Buka lobi" siap dipakai.',
            default => count($problems($record)).' masalah harus diperbaiki',
        })
            ->description(fn (?Exam $record) => $problems($record) !== []
                ? new HtmlString(collect($problems($record))->map(fn ($p) => '✕ '.e($p))->implode('<br>'))
                : 'Syarat: kelas peserta punya siswa, semua soal punya teks, minimal 2 opsi, tepat 1 kunci, poin > 0. Cek ini memakai data yang sudah disimpan.')
            ->status(fn (?Exam $record) => $problems($record) !== [] ? 'danger' : 'success');
    }
}
