<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;

/** G-01 Masuk Guru. Tampilan diatur di tema (resources/css/filament/guru/theme.css). */
class Login extends BaseLogin
{
    /** Label seperti prototype G-01. */
    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()->label('Email');
    }

    /** Prototype tidak punya "Ingat saya"; sesi guru tetap 120 menit idle (SECURITY §3). */
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden();
    }

    public function getHeading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication) ? parent::getHeading() : 'Masuk Guru';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication)
            ? parent::getSubheading()
            : 'Ikhtibar · Ujian Online Sekolah Dai';
    }
}
