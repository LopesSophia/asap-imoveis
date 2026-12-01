<?php

namespace App\Exceptions;

use RuntimeException;

/** A ficha em PDF não pôde ser lida (só imagem, protegida ou sem campos reconhecíveis). */
class FichaTecnicaIlegivelException extends RuntimeException
{
    //
}
