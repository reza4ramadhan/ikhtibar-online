<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/** Membaca lembar pertama template daftar siswa: kolom `no`, `nama`, `nomor_induk`. */
class StudentRosterSheet implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    /** @var Collection<int, Collection<array-key, mixed>> baris per siswa, kunci = judul kolom */
    public Collection $rows;

    /**
     * @param  Collection<int, Collection<array-key, mixed>>  $rows
     */
    public function collection(Collection $rows): void
    {
        $this->rows = $rows;
    }
}
