<?php

namespace App\Contracts;

use App\Services\QuestionImport\ExtractionFailed;
use App\Services\QuestionImport\ExtractionResult;

/**
 * Mengubah PDF soal menjadi JSON terstruktur lewat model AI (GUIDE §10). Dibungkus
 * interface supaya penyedia model bisa diganti. PDF dikirim utuh ke penyedia;
 * jangan mengekstrak teks dengan library PHP (teks Arab sering rusak).
 */
interface QuestionExtractor
{
    /** Nama penyedia, untuk import_batches.provider. */
    public function provider(): string;

    /** Nama model, untuk import_batches.model. */
    public function model(): string;

    /** Bisa dipakai (API key terisi). */
    public function configured(): bool;

    /**
     * @param  string  $pdfPath  path absolut PDF di disk privat
     *
     * @throws ExtractionFailed
     */
    public function extract(string $pdfPath, string $originalName): ExtractionResult;
}
