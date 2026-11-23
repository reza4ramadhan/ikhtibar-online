<?php

namespace App\Exports\Support;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * Cegah formula/CSV injection (SECURITY §8): semua teks ditulis eksplisit sebagai string,
 * jadi "=HYPERLINK(...)" di nama siswa tidak pernah menjadi formula. Angka tetap angka.
 */
class SafeStringBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
