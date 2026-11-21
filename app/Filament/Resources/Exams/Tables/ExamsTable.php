<?php

namespace App\Filament\Resources\Exams\Tables;

use App\Enums\ExamStatus;
use App\Enums\SessionStatus;
use App\Filament\Resources\Exams\ExamActions;
use App\Models\Exam;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** G-02 Daftar ujian. */
class ExamsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Catatan: Filament menyuntik parameter closure berdasarkan NAMA ($query, $record, $data, ...).
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['subject:id,name', 'cohort:id,name']))
            ->columns([
                TextColumn::make('title')->label('Judul')->searchable()->sortable()->weight('bold')
                    ->description(fn (Exam $r) => $r->status === ExamStatus::Ready
                        ? 'lobi terbuka · '.$r->sessions()->where('status', SessionStatus::Waiting)->count().' siswa menunggu'
                        : $r->subject?->name),
                TextColumn::make('cohort.name')->label('Kelas'),
                TextColumn::make('access_token')->label('Kode')->fontFamily('mono')->weight('bold')->copyable()
                    ->searchable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (ExamStatus $state) => $state->label())
                    ->color(fn (ExamStatus $state) => match ($state) {
                        ExamStatus::Draft => 'danger',
                        ExamStatus::Ready => 'success',
                        ExamStatus::Open => 'primary',
                        default => 'gray',
                    }),
                TextColumn::make('finished_count')->label('Sudah kumpul')
                    ->counts(['sessions as finished_count' => fn ($s) => $s->whereIn('status', [SessionStatus::Submitted, SessionStatus::Expired])])
                    ->formatStateUsing(fn (Exam $r, $state) => in_array($r->status, [ExamStatus::Draft, ExamStatus::Ready], true)
                        ? '—' : $state.' / '.$r->cohort?->students()->where('is_active', true)->count()),
                TextColumn::make('updated_at')->label('Diubah')->since(config('app.display_timezone'))->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Status')
                    ->options(collect(ExamStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()]))
                    ->placeholder('Semua (kecuali arsip)')
                    ->query(fn (Builder $query, array $data) => filled($data['value'])
                        ? $query->where('status', $data['value'])
                        : $query->where('status', '!=', ExamStatus::Archived)),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->searchPlaceholder('Judul atau kode…')
            ->recordActions([
                ExamActions::monitor()->button(),
                ExamActions::results()->button(),
                EditAction::make()->label('Edit')->button()->color('gray')->icon(null),
                ActionGroup::make([
                    ExamActions::openLobby(),
                    ExamActions::duplicate(),
                    ExamActions::archive(),
                    DeleteAction::make(),
                ])->color('gray')->tooltip('Menu lain'),
            ]);
    }
}
