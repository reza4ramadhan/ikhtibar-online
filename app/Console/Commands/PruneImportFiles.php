<?php

namespace App\Console\Commands;

use App\Services\QuestionImport\QuestionImporter;
use Illuminate\Console\Command;

/** SECURITY §6: PDF sumber impor dihapus paling lama 30 hari setelah diunggah. */
class PruneImportFiles extends Command
{
    protected $signature = 'imports:prune';

    protected $description = 'Hapus PDF sumber impor soal yang lebih tua dari 30 hari';

    public function handle(QuestionImporter $importer): int
    {
        $this->info($importer->prune().' file dihapus.');

        return self::SUCCESS;
    }
}
