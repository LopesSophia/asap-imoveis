<?php

namespace App\Exceptions;

use RuntimeException;

/** Regra de negócio violada no fluxo de dispositivo autorizado (resposta 422). */
class DispositivoCorretorException extends RuntimeException {}
