<?php

namespace App\Enums;

enum QuestionSource: string
{
    case Manual = 'manual';
    case AiImport = 'ai_import';
}
