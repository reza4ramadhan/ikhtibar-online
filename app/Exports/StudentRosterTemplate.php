<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** Template daftar siswa (G-03 "Unduh template Excel"). */
class StudentRosterTemplate implements FromArray, WithHeadings
{
    public function headings(): array
    {
        return ['no', 'nama', 'nomor_induk'];
    }

    public function array(): array
    {
        return [[1, 'Contoh Nama Siswa', '']];
    }
}
