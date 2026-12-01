<?php

namespace App\Services\Pdf;

/** String do PDF (bytes crus, ainda sem decodificar pela fonte). */
final class StringPdf
{
    public function __construct(public readonly string $bytes) {}

    public function __toString(): string
    {
        return $this->bytes;
    }
}
