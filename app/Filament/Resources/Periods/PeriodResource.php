<?php

namespace App\Filament\Resources\Periods;

use App\Filament\Resources\Periods\Pages\ManagePeriods;
use App\Models\Period;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PeriodResource extends Resource
{
    protected static ?string $model = Period::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Master data';

    protected static ?string $modelLabel = 'periode';

    protected static ?string $pluralModelLabel = 'Periode';

    protected static ?int $navigationSort = 11;

    /** Prototype guru hanya menampilkan Ujian dan Kelas & Siswa; master data untuk admin. */
    public static function shouldRegisterNavigation(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama')->placeholder('KALDIK Periode 4')->required()->maxLength(255),
            TextInput::make('academic_year')->label('Tahun ajaran')->placeholder('2026-2027')->required()->maxLength(20),
            Toggle::make('is_active')->label('Periode aktif'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('academic_year')->label('Tahun ajaran')->sortable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePeriods::route('/')];
    }
}
