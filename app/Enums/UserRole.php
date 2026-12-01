<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Pengajar = 'pengajar';
    /** Pengawas Umum (DECISIONS #32): awasi semua ujian, edit hanya ujian sendiri, tanpa kelola kelas. */
    case Pengawas = 'pengawas';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Pengajar => 'Pengajar',
            self::Pengawas => 'Pengawas Umum',
        };
    }

    /** MFA bawaan saat akun dibuat atau perannya diganti; admin tetap bisa mengubahnya (kecuali admin). */
    public function mfaRequiredByDefault(): bool
    {
        return $this !== self::Pengawas;
    }
}
