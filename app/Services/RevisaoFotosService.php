<?php

namespace App\Services;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Support\ImagemLocal;
use App\Support\MetadadosFoto;
use App\Support\RegraFotosImovel;
use Illuminate\Support\Collection;

/**
 * Situação das fotos de um imóvel para a entrega: quantas estão prontas
 * (JPG/PNG de pelo menos 800 × 600 px na horizontal ou 600 × 800 px na
 * vertical, ou a cópia no tamanho mínimo que o sistema gera para as menores), quantas faltam para
 * o mínimo do tipo, quais precisam de ajuste e quais parecem duplicadas.
 *
 * Tudo local, sem IA: duplicata exata pela assinatura do arquivo (SHA-256);
 * possível cópia redimensionada/recomprimida pela assinatura visual (dHash).
 * A duplicidade é só uma recomendação de revisão — o captador decide.
 */
class RevisaoFotosService
{
    /** Distância máxima (bits, de 64) para sinalizar cópia redimensionada ou recomprimida. */
    public const DISTANCIA_MAXIMA_SEMELHANTE = 6;

    /** Diferença máxima de proporção (largura/altura) entre as duas fotos do par. */
    private const DIFERENCA_MAXIMA_PROPORCAO = 0.03;

    /**
     * @return array{total: int, minimo: int, prontas: int, faltam: int, fora_do_padrao: array<int, array<string, mixed>>, ajustadas: array<int, array<string, mixed>>, duplicidades: array<int, array<string, mixed>>, sugestao_substituicao: string}
     */
    public function resumo(ImovelStaging $imovel): array
    {
        $fotos = $this->fotosComMetadados($imovel);
        $minimo = RegraFotosImovel::minimoPara($imovel);

        $foraDoPadrao = $fotos
            ->filter(fn (array $item) => $item['problema'] !== null)
            ->map(fn (array $item) => [
                'foto_id' => $item['foto']->id,
                'numero' => $item['numero'],
                'url' => $item['foto']->url,
                'mensagem' => "Foto {$item['numero']}: {$item['problema']}",
            ])
            ->values()
            ->all();

        $prontas = $fotos->count() - count($foraDoPadrao);

        // Menores que 800 × 600 px que o sistema já preparou em 800 × 600 px.
        $ajustadas = $fotos
            ->filter(fn (array $item) => $item['ajustada'])
            ->map(fn (array $item) => [
                'foto_id' => $item['foto']->id,
                'numero' => $item['numero'],
                'largura' => $item['entrega']['largura'],
                'altura' => $item['entrega']['altura'],
                'mensagem' => "Foto {$item['numero']}: {$item['meta']['largura']} × {$item['meta']['altura']} px — será entregue ampliada em "
                    ."{$item['entrega']['largura']} × {$item['entrega']['altura']} px (foto inteira, com borda neutra se a proporção for diferente).",
            ])
            ->values()
            ->all();

        return [
            'total' => $fotos->count(),
            'minimo' => $minimo,
            'prontas' => $prontas,
            'faltam' => max(0, $minimo - $prontas),
            'fora_do_padrao' => $foraDoPadrao,
            'ajustadas' => $ajustadas,
            'duplicidades' => $this->duplicidades($imovel, $fotos),
            'sugestao_substituicao' => RegraFotosImovel::sugestaoSubstituicao($imovel),
        ];
    }

    /** Quantas fotos estão prontas para o Prontos (versão ativa dentro do padrão). */
    public function contarProntas(ImovelStaging $imovel): int
    {
        return $this->fotosComMetadados($imovel)->filter(fn (array $item) => $item['problema'] === null)->count();
    }

    public static function chavePar(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    /**
     * @return Collection<int, array{foto: ImovelStagingFoto, numero: int, meta: ?array, problema: ?string, ajustada: bool}>
     */
    private function fotosComMetadados(ImovelStaging $imovel): Collection
    {
        return $imovel->fotos()->with(['edicaoAtiva', 'imovelStaging'])->get()
            ->values()
            ->map(function (ImovelStagingFoto $foto, int $indice) {
                // Pronta = versão ativa no padrão OU cópia 800 × 600 px gerada
                // e conferida pelo sistema (EntregaFotoService).
                $entrega = $foto->entrega();

                return [
                    'foto' => $foto,
                    'numero' => $indice + 1,
                    'meta' => $foto->metadadosAtivos(),
                    'problema' => $entrega['problema'],
                    'ajustada' => $entrega['ajustada'],
                    'entrega' => $entrega,
                ];
            });
    }

    /**
     * Pares de fotos do mesmo imóvel (de qualquer lote) com a mesma
     * assinatura de arquivo ou assinatura visual muito próxima.
     *
     * @param  Collection<int, array{foto: ImovelStagingFoto, numero: int, meta: ?array, problema: ?string, ajustada: bool}>  $fotos
     * @return array<int, array<string, mixed>>
     */
    private function duplicidades(ImovelStaging $imovel, Collection $fotos): array
    {
        $ignoradas = array_flip($imovel->duplicidades_ignoradas ?? []);
        $comMeta = $fotos->filter(fn (array $item) => $item['meta'] !== null)->values();
        $pares = [];

        for ($i = 0; $i < $comMeta->count(); $i++) {
            for ($j = $i + 1; $j < $comMeta->count(); $j++) {
                $a = $comMeta[$i];
                $b = $comMeta[$j];

                if (isset($ignoradas[self::chavePar($a['foto']->id, $b['foto']->id)])) {
                    continue;
                }

                $tipo = $this->compararPar($a['meta'], $b['meta']);
                if ($tipo === null) {
                    continue;
                }

                $pares[] = [
                    'chave' => self::chavePar($a['foto']->id, $b['foto']->id),
                    'tipo' => $tipo['tipo'],
                    'distancia' => $tipo['distancia'],
                    'mensagem' => $tipo['tipo'] === 'identica'
                        ? "Fotos {$a['numero']} e {$b['numero']}: arquivos idênticos."
                        : "Fotos {$a['numero']} e {$b['numero']}: parecem a mesma foto redimensionada ou recomprimida. Compare antes de decidir.",
                    'fotos' => [$this->resumoFoto($a), $this->resumoFoto($b)],
                ];
            }
        }

        return $pares;
    }

    /**
     * @return array{tipo: string, distancia: int}|null
     */
    private function compararPar(array $a, array $b): ?array
    {
        if ($a['hash_arquivo'] === $b['hash_arquivo']) {
            return ['tipo' => 'identica', 'distancia' => 0];
        }

        if ($a['hash_visual'] === null || $b['hash_visual'] === null) {
            return null;
        }

        $distancia = ImagemLocal::distanciaHash($a['hash_visual'], $b['hash_visual']);
        if ($distancia > self::DISTANCIA_MAXIMA_SEMELHANTE) {
            return null;
        }

        // Cópia redimensionada mantém a proporção; um recorte ou outro
        // enquadramento, não.
        $proporcaoA = ($a['largura'] ?? 0) > 0 && ($a['altura'] ?? 0) > 0 ? $a['largura'] / $a['altura'] : null;
        $proporcaoB = ($b['largura'] ?? 0) > 0 && ($b['altura'] ?? 0) > 0 ? $b['largura'] / $b['altura'] : null;
        if ($proporcaoA !== null && $proporcaoB !== null && abs($proporcaoA - $proporcaoB) > self::DIFERENCA_MAXIMA_PROPORCAO * $proporcaoA) {
            return null;
        }

        return ['tipo' => 'semelhante', 'distancia' => $distancia];
    }

    private function resumoFoto(array $item): array
    {
        /** @var ImovelStagingFoto $foto */
        $foto = $item['foto'];

        return [
            'id' => $foto->id,
            'numero' => $item['numero'],
            'url' => $foto->url,
            'largura' => $item['meta']['largura'] ?? null,
            'altura' => $item['meta']['altura'] ?? null,
            'recortada' => $foto->edicaoAtiva?->tipo === ImovelStagingFotoEdicao::TIPO_RECORTE,
        ];
    }
}
