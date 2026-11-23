<?php

namespace App\Enums;

enum ImportStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case NeedsReview = 'needs_review';
    case Done = 'done';
    case Failed = 'failed';

    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Processing;
    }
}
