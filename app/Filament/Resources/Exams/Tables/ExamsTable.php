<?php

namespace App\Filament\Resources\Exams\Tables;

use App\Enums\ExamStatus;
use App\Enums\SessionStatus;
use App\Filament\Resources\Exams\ExamActions;
use App\Filament\Resources\Exams\ExamResource;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** G-02 Daftar ujian. */
class ExamsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Catatan: Filament menyuntik parameter closure berdasarkan NAMA ($query, $record, $data, ...).
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['subject:id,name', 'cohort:id,name']))
            ->columns([
                TextColumn::make('title')->label('Judul')->sortable()->weight('bold')->wrap()
                    ->extraCellAttributes(['data-card-title' => true])
                    ->description(fn (Exam $record) => $record->status === ExamStatus::Ready
                        ? 'lobi terbuka · '.$record->sessions()->where('status', SessionStatus::Waiting)->count().' siswa menunggu'
                        : $record->subject?->name),
                TextColumn::make('cohort.name')->label('Kelas')->wrap()->extraCellAttributes(['data-label' => 'Kelas']),
                TextColumn::make('access_token')->label('Kode')->fontFamily('mono')->weight('bold')->copyable()
                    ->extraAttributes(['class' => 'ik-code'])->extraCellAttributes(['data-label' => 'Kode']),
                TextColumn::make('status')->label('Status')->badge()->extraCellAttributes(['data-label' => 'Status'])
                    ->formatStateUsing(fn (ExamStatus $state) => $state->label())
                    ->color(fn (ExamStatus $state) => match ($state) {
                        ExamStatus::Draft => 'danger',
                        ExamStatus::Ready => 'success',
                        ExamStatus::Open => 'primary',
                        default => 'gray',
                    }),
                TextColumn::make('sessions_count')->label('Sudah kumpul')->extraCellAttributes(['data-label' => 'Sudah kumpul'])
                    // Satu hitungan per siswa: hanya ujian pertama (termasuk susulan). Sesi remedial
                    // (DECISIONS #41) tidak ikut, supaya angkanya tidak melebihi jumlah siswa.
                    ->counts(['sessions' => fn (Builder $query) => $query->where('attempt', ExamSession::ATTEMPT_MAIN)
                        ->whereIn('status', [SessionStatus::Submitted, SessionStatus::Expired])])
                    ->formatStateUsing(fn (Exam $record, $state) => in_array($record->status, [ExamStatus::Draft, ExamStatus::Ready], true)
                        ? '—' : $state.' / '.self::participantCount($record)),
                TextColumn::make('updated_at')->label('Diubah')->since(config('app.display_timezone'))->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                Filter::make('q')
                    ->schema([TextInput::make('q')->label('Cari ujian')->placeholder('Judul atau kode…')])
                    ->query(fn (Builder $query, array $data) => filled($data['q'] ?? null)
                        ? $query->where(fn (Builder $query) => $query
                            ->where('title', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $data['q']).'%')
                            ->orWhere('access_token', strtoupper(trim($data['q']))))
                        : $query),
                SelectFilter::make('status')->label('Status')
                    ->options(collect(ExamStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()]))
                    ->placeholder('Semua (kecuali arsip)')
                    ->query(fn (Builder $query, array $data) => filled($data['value'])
                        ? $query->where('status', $data['value'])
                        : $query->where('status', '!=', ExamStatus::Archived)),
            ])
            // G-02: "Cari ujian" dan "Status" di atas tabel (bukan pencarian di toolbar tabel).
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(['default' => 1, 'sm' => 2])
            ->filtersFormWidth('2xl')
            ->deferFilters(false)
            // Tombol per status persis prototype: Dibuka → Monitor + ⋯, Ditutup → Hasil + ⋯,
            // Siap → Edit + Lobi, Draf → Edit + ⋯. Menu ⋯: Edit, Monitor, Hasil, Duplikat, Arsipkan.
            // Kolom aksi berlabel; di layar < 768px baris tampil sebagai kartu (data-label, theme.css).
            // Klik baris mengikuti status: Draf → editor, Siap/Dibuka → Lobi/Monitor, Ditutup/Arsip → Hasil.
            // Kalau pengguna tidak berhak atas tujuan itu (mis. bukan pengawas), jatuh ke editor.
            ->recordUrl(fn (Exam $record) => self::recordUrl($record))
            ->recordActionsColumnLabel('Aksi')
            ->recordActions([
                EditAction::make('editInline')->label('Edit')->button()->color('gray')->icon(null)
                    ->visible(fn (Exam $record) => in_array($record->status, [ExamStatus::Draft, ExamStatus::Ready], true)),
                ExamActions::monitor()->button()
                    ->visible(fn (Exam $record) => in_array($record->status, [ExamStatus::Ready, ExamStatus::Open], true)),
                ExamActions::results()->button()
                    ->visible(fn (Exam $record) => in_array($record->status, [ExamStatus::Closed, ExamStatus::Archived], true)),
                ActionGroup::make([
                    EditAction::make()->label('Edit')->icon(null),
                    ExamActions::monitor()->icon(null),
                    ExamActions::results()->icon(null),
                    ExamActions::duplicate()->icon(null),
                    ExamActions::archive()->icon(null),
                    DeleteAction::make()->icon(null),
                ])->color('gray')->tooltip('Menu lain')
                    ->hidden(fn (Exam $record) => $record->status === ExamStatus::Ready),
            ]);
    }

    /**
     * Penyebut "Sudah kumpul", sama dengan rekap G-10 (ExamResultsQuery::recap): siswa aktif di
     * kelas peserta, plus siswa nonaktif yang ikut ujian ini.
     */
    private static function participantCount(Exam $exam): int
    {
        return Student::query()
            ->where('cohort_id', $exam->cohort_id)
            ->where(fn (Builder $query) => $query->where('is_active', true)
                ->orWhereIn('id', $exam->sessions()->select('student_id')))
            ->count();
    }

    public static function recordUrl(Exam $record): ?string
    {
        $page = match ($record->status) {
            ExamStatus::Ready, ExamStatus::Open => Gate::allows('supervise', $record) ? 'monitor' : null,
            ExamStatus::Closed, ExamStatus::Archived => Gate::allows('view', $record) ? 'results' : null,
            default => null,
        };

        if ($page === null) {
            return Gate::allows('update', $record) ? ExamResource::getUrl('edit', ['record' => $record]) : null;
        }

        return ExamResource::getUrl($page, ['record' => $record]);
    }
}
