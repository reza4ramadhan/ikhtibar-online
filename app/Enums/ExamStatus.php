<?php

namespace App\Enums;

enum ExamStatus: string
{
    case Draft = 'draft';
    case Ready = 'ready';
    case Open = 'open';
    case Closed = 'closed';
    case Archived = 'archived';

    /** Soal boleh diedit hanya sebelum ujian dimulai (GUIDE §5 aturan 9). */
    public function questionsEditable(): bool
    {
        return in_array($this, [self::Draft, self::Ready], true);
    }

    /** Kode ujian hanya berlaku di lobi atau saat ujian berjalan. */
    public function acceptsEntry(): bool
    {
        return in_array($this, [self::Ready, self::Open], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::Ready => 'Siap',
            self::Open => 'Dibuka',
            self::Closed => 'Ditutup',
            self::Archived => 'Diarsipkan',
        };
    }
}
