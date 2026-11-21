<?php

namespace App\Enums;

enum QuestionType: string
{
    case Mcq = 'mcq';
    case TrueFalse = 'true_false';
    case Info = 'info';

    /** Blok info tidak dinilai dan tidak punya opsi. */
    public function isScored(): bool
    {
        return $this !== self::Info;
    }
}
