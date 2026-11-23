<?php

namespace App\Filament\Resources\Users;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use UnitEnum;

/**
 * Akun guru & admin (hanya admin). `role` dan `is_active` diset eksplisit,
 * tidak lewat mass assignment (SECURITY §4). Akun dinonaktifkan, tidak dihapus.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Master data';

    protected static ?string $modelLabel = 'akun guru';

    protected static ?string $pluralModelLabel = 'Akun guru';

    protected static ?int $navigationSort = 12;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            TextInput::make('email')->label('Email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            Select::make('role')->label('Peran')->required()
                ->options([UserRole::Pengajar->value => 'Pengajar', UserRole::Admin->value => 'Admin'])
                ->default(UserRole::Pengajar->value)
                ->disabled(fn (?User $record) => $record?->is(auth()->user()))
                ->helperText(fn (?User $record) => $record?->is(auth()->user()) ? 'Anda tidak bisa mengubah peran sendiri.' : null),
            Toggle::make('is_active')->label('Aktif')->default(true)
                ->disabled(fn (?User $record) => $record?->is(auth()->user())),
            TextInput::make('password')->label('Kata sandi')->password()->revealable()
                ->rule(Password::defaults())
                ->required(fn (string $operation) => $operation === 'create')
                ->dehydrated(fn (?string $state) => filled($state))
                ->helperText(fn (string $operation) => $operation === 'edit' ? 'Kosongkan kalau tidak diganti.' : 'Minimal 10 karakter.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('role')->label('Peran')->badge()
                    ->formatStateUsing(fn (UserRole $state) => $state === UserRole::Admin ? 'Admin' : 'Pengajar'),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                IconColumn::make('app_authentication_secret')->label('MFA')->boolean()
                    ->getStateUsing(fn (User $record) => filled($record->app_authentication_secret)),
                TextColumn::make('last_login_at')->label('Login terakhir')
                    ->dateTime('d M Y H.i', config('app.display_timezone'))->placeholder('—'),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()->using(fn (User $record, array $data) => static::save($record, $data)),
                Action::make('resetMfa')->label('Reset MFA')->icon(Heroicon::OutlinedKey)->color('danger')
                    ->visible(fn (User $record) => filled($record->app_authentication_secret) && ! $record->is(auth()->user()))
                    ->requiresConfirmation()
                    ->modalDescription('Pengguna harus mengatur ulang aplikasi autentikator saat login berikutnya.')
                    ->action(function (User $record) {
                        $record->saveAppAuthenticationSecret(null);
                        $record->saveAppAuthenticationRecoveryCodes(null);
                        Notification::make()->title('MFA direset')->success()->send();
                    }),
            ]);
    }

    /** Simpan termasuk kolom yang tidak fillable. */
    public static function save(User $user, array $data): User
    {
        $user->fill(collect($data)->only(['name', 'email'])->all());
        if (filled($data['password'] ?? null)) {
            $user->password = Hash::make($data['password']);
        }
        if (! $user->is(auth()->user())) {
            if (isset($data['role'])) {
                $user->role = UserRole::from($data['role'] instanceof UserRole ? $data['role']->value : $data['role']);
            }
            if (array_key_exists('is_active', $data)) {
                $user->is_active = (bool) $data['is_active'];
            }
        }
        $user->save();

        return $user;
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
