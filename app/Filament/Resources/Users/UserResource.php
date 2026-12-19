<?php

namespace App\Filament\Resources\Users;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
 * Akun guru, Pengawas Umum, & admin (hanya admin). `role` dan `is_active` diset eksplisit,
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
                ->options(collect(UserRole::cases())->mapWithKeys(fn (UserRole $role) => [$role->value => $role->label()]))
                ->default(UserRole::Pengajar->value)
                ->live()
                ->disabled(fn (?User $record) => $record?->is(auth()->user()))
                ->helperText(fn (?User $record, $state) => match (true) {
                    (bool) $record?->is(auth()->user()) => 'Anda tidak bisa mengubah peran sendiri.',
                    ($state instanceof UserRole ? $state : UserRole::tryFrom((string) $state)) === UserRole::Pengawas => 'Pengawas Umum: melihat soal dan mengawasi semua ujian yang lobinya sudah dibuka, membuat ujian sendiri, tidak mengelola kelas. Login tanpa MFA (bisa diwajibkan dari daftar akun).',
                    default => null,
                }),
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
                    ->formatStateUsing(fn (UserRole $state) => $state->label()),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                TextColumn::make('mfa_status')->label('MFA')->badge()
                    ->getStateUsing(fn (User $record) => match (true) {
                        filled($record->app_authentication_secret) => 'Aktif',
                        ! $record->requiresMfa() => 'Tidak wajib',
                        default => 'Belum diatur',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Aktif' => 'success', 'Tidak wajib' => 'warning', default => 'gray',
                    }),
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
                        Audit::log('user.mfa_reset', $record);
                        Notification::make()->title('MFA direset')->success()->send();
                    }),
                // DECISIONS #24, #32: MFA opsional per akun pengajar/Pengawas Umum; admin selalu wajib MFA.
                Action::make('disableMfa')->label('Nonaktifkan MFA')->icon(Heroicon::OutlinedShieldExclamation)->color('warning')
                    ->visible(fn (User $record) => ! $record->isAdmin() && $record->mfa_required && ! $record->is(auth()->user()))
                    ->modalHeading('Nonaktifkan MFA untuk akun ini?')
                    ->modalDescription('Akun ini bisa login hanya dengan email dan kata sandi. Kalau kata sandinya bocor, orang lain bisa membuka soal, mengubah kunci, atau mengubah nilai ujian yang ia pegang. Aplikasi autentikator yang sudah diatur ikut dihapus. Tercatat di audit log.')
                    ->schema([Textarea::make('reason')->label('Alasan (wajib)')->required()->minLength(5)->maxLength(500)])
                    ->modalSubmitActionLabel('Nonaktifkan MFA')
                    ->action(function (User $record, array $data) {
                        $record->mfa_required = false;
                        $record->save();
                        $record->saveAppAuthenticationSecret(null);
                        $record->saveAppAuthenticationRecoveryCodes(null);
                        Audit::log('user.mfa_disabled', $record, [], $data['reason']);
                        Notification::make()->title('MFA dinonaktifkan untuk '.$record->name)->warning()->send();
                    }),
                Action::make('requireMfa')->label('Wajibkan MFA')->icon(Heroicon::OutlinedShieldCheck)->color('success')
                    ->visible(fn (User $record) => ! $record->isAdmin() && ! $record->mfa_required)
                    ->requiresConfirmation()
                    ->modalDescription('Akun ini wajib mengatur aplikasi autentikator saat login berikutnya.')
                    ->action(function (User $record) {
                        $record->mfa_required = true;
                        $record->save();
                        Audit::log('user.mfa_required', $record);
                        Notification::make()->title('MFA diwajibkan lagi untuk '.$record->name)->success()->send();
                    }),
            ]);
    }

    /**
     * Simpan termasuk kolom yang tidak fillable. Saat akun dibuat atau perannya diganti,
     * kewajiban MFA mengikuti bawaan peran (Pengawas Umum tanpa MFA, DECISIONS #32);
     * setelah itu admin bisa mengubahnya lewat Nonaktifkan/Wajibkan MFA.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(User $user, array $data): User
    {
        $isNew = ! $user->exists;
        $oldRole = $isNew ? null : $user->getOriginal('role');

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

        $roleChanged = $isNew || $oldRole !== $user->role;
        $mfaBefore = $user->mfa_required;
        if ($roleChanged) {
            $user->mfa_required = $user->role->mfaRequiredByDefault();
        }
        $user->save();

        if ($isNew) {
            Audit::log('user.created', $user, ['role' => $user->role->value]);
        } elseif ($roleChanged) {
            Audit::log('user.role_changed', $user, ['old' => $oldRole?->value, 'new' => $user->role->value]);
        }
        if ($roleChanged && $user->mfa_required === false && ($isNew || $mfaBefore !== false)) {
            // Sama dengan aksi Nonaktifkan MFA: autentikator dihapus supaya kode tidak diminta.
            if (filled($user->app_authentication_secret)) {
                $user->saveAppAuthenticationSecret(null);
                $user->saveAppAuthenticationRecoveryCodes(null);
            }
            Audit::log('user.mfa_disabled', $user, [], 'Bawaan peran '.$user->role->label().' (DECISIONS #32)');
        } elseif (! $isNew && $roleChanged && $user->mfa_required && $mfaBefore === false) {
            Audit::log('user.mfa_required', $user, [], 'Bawaan peran '.$user->role->label());
        }

        return $user;
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
