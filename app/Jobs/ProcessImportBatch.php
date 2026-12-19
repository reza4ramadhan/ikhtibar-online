<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\QuestionImport\QuestionImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Panggilan AI bisa lebih dari 120 detik, jadi lewat queue (GUIDE §3), yang diproses
 * oleh scheduler tiap menit. Gangguan sementara (429/5xx) dicoba lagi.
 */
#[Tries(self::MAX_TRIES)]
#[Timeout(600)]
class ProcessImportBatch implements ShouldQueue
{
    use Queueable;

    /** Dipakai #[Tries] dan handle(): percobaan terakhir tidak dijadwalkan ulang. */
    public const MAX_TRIES = 3;

    public function __construct(public readonly int $batchId) {}

    public function handle(QuestionImporter $importer): void
    {
        $batch = ImportBatch::find($this->batchId);
        if ($batch === null) {
            return;
        }

        if ($importer->process($batch, canRetry: $this->attempts() < self::MAX_TRIES)) {
            $this->release(60);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Impor soal gagal', ['import_batch_id' => $this->batchId, 'error' => $e?->getMessage()]);

        $batch = ImportBatch::find($this->batchId);
        if ($batch !== null && $batch->status->isPending()) {
            app(QuestionImporter::class)->fail($batch, 'Terjadi kesalahan di server saat memproses impor. Coba unggah ulang.');
        }
    }
}
