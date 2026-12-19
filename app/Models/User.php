<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Admin, pengajar, atau Pengawas Umum (DECISIONS #32). Siswa tidak punya akun (DECISIONS #10), lihat Student.
 * `role`, `is_active`, dan `mfa_required` sengaja tidak fillable (SECURITY §4).
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected $attributes = ['is_active' => true, 'mfa_required' => true];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'mfa_required' => 'boolean',
        ];
    }

    /** Hanya admin/pengajar/pengawas aktif (SECURITY §3). Dicek di setiap request panel. */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active
            && in_array($this->role, [UserRole::Admin, UserRole::Pengajar, UserRole::Pengawas], true);
    }

    /**
     * MFA wajib untuk semua admin; untuk pengajar dan Pengawas Umum mengikuti `mfa_required`,
     * yang diatur admin (DECISIONS #24, #32).
     * Kolom `mfa_required` sengaja tidak fillable.
     */
    public function requiresMfa(): bool
    {
        return $this->isAdmin() || $this->mfa_required !== false;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isPengajar(): bool
    {
        return $this->role === UserRole::Pengajar;
    }

    public function isPengawas(): bool
    {
        return $this->role === UserRole::Pengawas;
    }

    /** @return HasMany<Exam, $this> */
    public function createdExams(): HasMany
    {
        return $this->hasMany(Exam::class, 'created_by');
    }

    /** @return BelongsToMany<Exam, $this> */
    public function supervisedExams(): BelongsToMany
    {
        return $this->belongsToMany(Exam::class, 'exam_supervisors')->withTimestamps();
    }
}
