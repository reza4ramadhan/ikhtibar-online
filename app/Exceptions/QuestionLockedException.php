<?php

namespace App\Exceptions;

use DomainException;

/** Soal milik ujian yang sudah dimulai tidak boleh diubah (GUIDE §5 aturan 9). */
class QuestionLockedException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Soal tidak bisa diubah karena ujian sudah dimulai atau ditutup.');
    }
}
