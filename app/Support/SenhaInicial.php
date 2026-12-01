<?php

namespace App\Support;

/**
 * Senha inicial aleatória para contas criadas pelo administrador.
 * Sem caracteres ambíguos (0/O, 1/l/I), para ditar ou digitar sem erro.
 */
class SenhaInicial
{
    private const MINUSCULAS = 'abcdefghijkmnpqrstuvwxyz';

    private const MAIUSCULAS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const DIGITOS = '23456789';

    private const SIMBOLOS = '-_.!@#';

    public static function gerar(int $tamanho = 14): string
    {
        $grupos = [self::MINUSCULAS, self::MAIUSCULAS, self::DIGITOS, self::SIMBOLOS];
        $todos = implode('', $grupos);

        // Pelo menos um de cada grupo; o resto de qualquer grupo (random_int = CSPRNG).
        $chars = array_map(fn (string $g) => $g[random_int(0, strlen($g) - 1)], $grupos);
        while (count($chars) < $tamanho) {
            $chars[] = $todos[random_int(0, strlen($todos) - 1)];
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
