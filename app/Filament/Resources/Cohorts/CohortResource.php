<?php

namespace App\Filament\Resources\Cohorts;

use App\Filament\Resources\Cohorts\Pages\CreateCohort;
use App\Filament\Resources\Cohorts\Pages\EditCohort;
use App\Filament\Resources\Cohorts\Pages\ListCohorts;
use App\Filament\Resources\Cohorts\RelationManagers\StudentsRelationManager;
use App\Models\Cohort;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** G-03 Kelas & Siswa. */
class CohortResource extends Resource
{
    protected static ?string $model = Cohort::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $modelLabel = 'kelas';

    protected static ?string $pluralModelLabel = 'Kelas & Siswa';

    protected static ?int $navigationSort = 2;

    /** Navigasi memakai halaman kustom G-03 (App\Filament\Pages\KelasSiswa); resource ini cadangan. */
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama kelas')->placeholder('Kelas 12-A')->required()->maxLength(255),
            TextInput::make('academic_year')->label('Tahun ajaran')->placeholder('2026-2027')->maxLength(20),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Kelas')->searchable()->sortable(),
                TextColumn::make('academic_year')->label('Tahun ajaran'),
                TextColumn::make('students_count')->label('Siswa aktif')
                    ->counts(['students' => fn (Builder $query) => $query->where('is_active', true)]),
            ])
            ->defaultSort('name')
            ->recordActions([EditAction::make()->label('Kelola')]);
    }

    public static function getRelations(): array
    {
        return [StudentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCohorts::route('/'),
            'create' => CreateCohort::route('/create'),
            'edit' => EditCohort::route('/{record}/edit'),
        ];
    }
}
