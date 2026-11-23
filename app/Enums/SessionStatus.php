<?php

namespace App\Enums;

enum SessionStatus: string
{
    case Waiting = 'waiting';
    case Active = 'active';
    case Locked = 'locked';
    case Submitted = 'submitted';
    case Expired = 'expired';

    public function isFinished(): bool
    {
        return in_array($this, [self::Submitted, self::Expired], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Di lobi',
            self::Active => 'Mengerjakan',
            self::Locked => 'Terkunci',
            self::Submitted => 'Selesai',
            self::Expired => 'Waktu habis',
        };
    }
}
