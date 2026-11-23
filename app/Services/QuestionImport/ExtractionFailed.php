<?php

namespace App\Services\QuestionImport;

use RuntimeException;
use Throwable;

/**
 * Impor gagal. Pesan (Bahasa Indonesia) ditampilkan ke pengajar, jadi jangan memasukkan
 * API key atau isi request. `retryable` = gangguan sementara (429/5xx/timeout).
 */
class ExtractionFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $raw = null, public readonly bool $retryable = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
