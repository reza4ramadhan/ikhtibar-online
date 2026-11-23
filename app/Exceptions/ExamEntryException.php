<?php

namespace App\Exceptions;

use DomainException;

/** Pesan aman untuk ditampilkan ke siswa; tidak membocorkan detail internal. */
class ExamEntryException extends DomainException
{
    public static function closed(): self
    {
        return new self('Kode ujian tidak berlaku atau pintu masuk sudah ditutup.');
    }

    public static function notInCohort(): self
    {
        return new self('Nama tidak terdaftar di kelas peserta ujian ini.');
    }

    public static function nameTaken(): self
    {
        return new self('Nama ini sedang dipakai di perangkat lain. Hubungi pengawas.');
    }
}
