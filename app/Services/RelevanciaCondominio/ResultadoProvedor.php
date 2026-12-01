<?php

namespace App\Services\RelevanciaCondominio;

/**
 * Resultado de UM provedor. `executado = false` significa que a pesquisa
 * não pôde ser feita (sem chave, falha, resposta sem dado confiável) — nunca
 * equivale a "não relevante".
 *
 * Cada evidência: url, dominio, tipo, descricao, endereco_confere,
 * avaliacoes (?int), nota (?float), volume_buscas (?int, só de provedor
 * autorizado a fornecer esse dado).
 */
final class ResultadoProvedor
{
    /**
     * @param  array<int, array{url: string, dominio: string, tipo: string, descricao: string, endereco_confere: bool, avaliacoes: ?int, nota: ?float, volume_buscas: ?int}>  $evidencias
     */
    public function __construct(
        public readonly string $provedor,
        public readonly bool $executado,
        public readonly array $evidencias = [],
        public readonly ?string $erro = null,
        public readonly int $evidenciasDescartadas = 0,
    ) {}

    public static function naoExecutado(string $provedor, string $motivo): self
    {
        return new self($provedor, false, [], $motivo);
    }

    public static function dominioDe(string $url): string
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        return (string) preg_replace('/^www\./', '', $host);
    }
}
