<?php

namespace App\Support;

use App\Models\ImovelStaging;

/**
 * Regras de fotos que dependem do tipo de imóvel confirmado no cadastro.
 * Não existe máximo de fotos: só o mínimo para a entrega.
 */
class RegraFotosImovel
{
    public const MINIMO_RESIDENCIAL = 25;

    public const MINIMO_COMPACTO = 13;

    /**
     * Subtipos aceitos para cada tipo (valor => rótulo). O tipo continua
     * sendo o campo principal; o subtipo refina o mínimo e a sugestão de
     * substituição.
     *
     * @var array<string, array<string, string>>
     */
    public const SUBTIPOS = [
        'casa' => ['sobrado' => 'Sobrado'],
        'apartamento' => ['studio' => 'Studio', 'kitnet' => 'Kitnet'],
        'comercial' => [
            'sala_comercial' => 'Sala comercial',
            'salao_comercial' => 'Salão comercial',
            'galpao' => 'Galpão',
        ],
    ];

    /** Subtipos residenciais compactos, com mínimo de 13. */
    private const SUBTIPOS_COMPACTOS = ['studio', 'kitnet'];

    /** Tipos com mínimo de 13 em qualquer subtipo. */
    private const TIPOS_COMPACTOS = ['comercial', 'terreno'];

    public static function minimo(?string $tipo, ?string $subtipo = null): int
    {
        if (in_array($tipo, self::TIPOS_COMPACTOS, true) || in_array($subtipo, self::SUBTIPOS_COMPACTOS, true)) {
            return self::MINIMO_COMPACTO;
        }

        // Casa, sobrado, apartamento, cobertura — e tipo ainda não informado.
        return self::MINIMO_RESIDENCIAL;
    }

    public static function minimoPara(ImovelStaging $imovel): int
    {
        return self::minimo($imovel->tipo_imovel, $imovel->subtipo_imovel);
    }

    /** @return array<int, string> */
    public static function todosSubtipos(): array
    {
        return array_keys(array_merge(...array_values(self::SUBTIPOS)));
    }

    public static function subtipoCombinaComTipo(?string $tipo, ?string $subtipo): bool
    {
        return $subtipo === null || $subtipo === '' || isset(self::SUBTIPOS[$tipo][$subtipo]);
    }

    public static function rotuloSubtipo(?string $subtipo): ?string
    {
        foreach (self::SUBTIPOS as $subtipos) {
            if (isset($subtipos[$subtipo])) {
                return $subtipos[$subtipo];
            }
        }

        return null;
    }

    /** Que foto pedir no lugar de uma duplicada. */
    public static function sugestaoSubstituicao(ImovelStaging $imovel): string
    {
        $casa = $imovel->tipo_imovel === 'casa';

        if ($casa && $imovel->em_condominio) {
            return 'Substitua por uma foto da fachada, da área externa ou das áreas comuns do condomínio.';
        }

        if ($casa || $imovel->tipo_imovel === 'terreno' || $imovel->subtipo_imovel === 'galpao') {
            return 'Substitua por uma foto da fachada ou da área externa.';
        }

        return 'Substitua por uma foto da fachada do prédio ou das áreas comuns do condomínio.';
    }
}
