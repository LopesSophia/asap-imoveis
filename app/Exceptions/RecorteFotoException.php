<?php

namespace App\Exceptions;

use RuntimeException;

/** Recorte local não pôde ser feito (mensagem já é segura para o captador). */
class RecorteFotoException extends RuntimeException
{
    public function __construct(string $mensagem, public readonly bool $semRecorteAdequado = false)
    {
        parent::__construct($mensagem);
    }
}
