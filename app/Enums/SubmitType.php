<?php

namespace App\Enums;

enum SubmitType: string
{
    case Manual = 'manual';
    case Auto = 'auto';
    case Forced = 'forced';
}
