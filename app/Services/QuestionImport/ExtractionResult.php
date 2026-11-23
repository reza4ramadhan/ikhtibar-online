<?php

namespace App\Services\QuestionImport;

/** Respons mentah dari model (disimpan untuk debugging) dan JSON-nya yang sudah di-decode. */
final readonly class ExtractionResult
{
    public function __construct(
        public string $raw,
        public mixed $decoded,
    ) {}
}
