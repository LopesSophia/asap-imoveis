<?php

namespace App\Support;

use Throwable;

/**
 * A GOOGLE_MAPS_API_KEY nunca pode aparecer em log nem em mensagem de erro.
 *
 * A Geocoding API recebe a chave na query string — e exceções de conexão
 * do cliente HTTP repetem a URL completa na mensagem. Por isso todo texto
 * vindo de uma falha das APIs do Google passa por ocultar() antes de ser
 * registrado ou exibido, e o objeto da exceção (cujo trace pode carregar
 * argumentos) nunca é registrado nesses pontos.
 */
final class ChaveGoogleMaps
{
    public const MASCARA = '[chave-oculta]';

    public static function ocultar(mixed $texto): string
    {
        $texto = is_string($texto) ? $texto : (string) json_encode($texto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $chave = (string) config('services.google_maps.key');
        if ($chave !== '') {
            $texto = str_replace([$chave, rawurlencode($chave)], self::MASCARA, $texto);
        }

        // Rede de segurança para qualquer chave em URL ou cabeçalho, mesmo
        // que a configuração tenha mudado desde a chamada.
        $texto = (string) preg_replace('/([?&]key=)[^&\s"\']+/i', '$1'.self::MASCARA, $texto);

        return (string) preg_replace('/(X-Goog-Api-Key["\']?\s*[:=]\s*["\']?)[^"\'\s,}]+/i', '$1'.self::MASCARA, $texto);
    }

    /**
     * Contexto de log seguro para uma falha: classe e mensagem sanitizada,
     * sem o objeto da exceção.
     *
     * @return array{excecao: string, mensagem: string}
     */
    public static function contexto(Throwable $e): array
    {
        return ['excecao' => $e::class, 'mensagem' => self::ocultar($e->getMessage())];
    }
}
