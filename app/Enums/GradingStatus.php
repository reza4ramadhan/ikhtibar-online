<?php

namespace App\Enums;

enum GradingStatus: string
{
    case Pending = 'pending';
    case AutoGraded = 'auto_graded';
    case Final = 'final';
}
