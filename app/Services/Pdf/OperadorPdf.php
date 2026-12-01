<?php

namespace App\Services\Pdf;

/** Operador de um fluxo de conteúdo (Tj, TJ, Tf, cm…). */
final class OperadorPdf
{
    public function __construct(public readonly string $nome) {}
}
