<?php

namespace App\Services;

use App\Exceptions\RecorteFotoException;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Support\ArmazenamentoFotos;
use App\Support\ImagemLocal;
use App\Support\MetadadosFoto;
use GdImage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recorte local (GD, sem IA) usado para diferenciar uma foto duplicada.
 *
 * O motor escolhe um enquadramento que destaca outra área da foto (com
 * detalhe, longe do centro e, se a outra foto do par já foi recortada, longe
 * do recorte dela), sempre com pelo menos 800 × 600 px na horizontal ou
 * 600 × 800 px na vertical (mesma orientação da foto). O recorte vira a
 * versão ativa na hora; o captador pode reajustar (sempre a partir da mesma
 * base, nunca recortando o recorte) ou desfazer (volta à versão anterior).
 * O arquivo original nunca é alterado. Não há limite de recortes.
 */
class RecorteFotoService
{
    /** Frações do lado da foto testadas como tamanho do recorte (mantendo a proporção). */
    private const ESCALAS = [0.55, 0.65, 0.75, 0.85];

    /** Recorte precisa tirar pelo menos 10% de cada lado para mudar o enquadramento. */
    private const ESCALA_MAXIMA = 0.9;

    private const ESCALA_PREFERIDA = 0.7;

    private const POSICOES_POR_EIXO = 5;

    private const MAXIMO_SUGESTOES = 6;

    /**
     * @param  array{x: int, y: int, largura: int, altura: int}|null  $recorteManual  null = automático
     * @param  array{x: float, y: float, largura: float, altura: float}|null  $evitar  área (fração 0–1) a evitar, ex.: recorte do par
     *
     * @throws RecorteFotoException
     */
    public function aplicar(ImovelStagingFoto $foto, ?array $recorteManual = null, int $sugestao = 0, ?array $evitar = null): ImovelStagingFotoEdicao
    {
        [$caminhoBase, $anteriorId] = $this->base($foto);

        $bytes = ArmazenamentoFotos::ler($caminhoBase);
        $imagem = $bytes ? ImagemLocal::carregar($bytes) : null;
        if (! $imagem instanceof GdImage) {
            throw new RecorteFotoException('Não foi possível abrir a foto para recortar.');
        }

        $largura = imagesx($imagem);
        $altura = imagesy($imagem);

        if ($recorteManual !== null) {
            $janela = $this->validarManual($recorteManual, $largura, $altura);
            $totalSugestoes = null;
        } else {
            $sugestoes = $this->sugestoes($imagem, $evitar);
            if ($sugestoes === []) {
                throw new RecorteFotoException(
                    "A foto tem {$largura} × {$altura} px: não cabe um recorte diferente com pelo menos ".MetadadosFoto::rotuloMinimo($largura, $altura).'. Mantivemos a foto como está; o melhor é substituí-la.',
                    semRecorteAdequado: true,
                );
            }
            $totalSugestoes = count($sugestoes);
            $janela = $sugestoes[abs($sugestao) % $totalSugestoes];
        }

        $formato = ImagemLocal::formatoReal((string) $bytes) === ImagemLocal::FORMATO_PNG ? ImagemLocal::FORMATO_PNG : ImagemLocal::FORMATO_JPG;
        $conteudo = ImagemLocal::recortar($imagem, $janela['x'], $janela['y'], $janela['largura'], $janela['altura'], $formato);
        $destino = "imoveis/{$foto->imovel_staging_id}/edicoes/{$foto->id}/recorte-".Str::random(24).".{$formato}";

        if (! ArmazenamentoFotos::gravar($destino, $conteudo)) {
            throw new RecorteFotoException('Não foi possível gravar o recorte.');
        }

        $edicao = DB::transaction(function () use ($foto, $caminhoBase, $anteriorId, $janela, $largura, $altura, $destino, $conteudo, $totalSugestoes, $sugestao) {
            ImovelStagingFoto::query()->whereKey($foto->id)->lockForUpdate()->first();

            $edicao = $foto->edicoes()->create([
                'tipo' => ImovelStagingFotoEdicao::TIPO_RECORTE,
                'solicitado_por_user_id' => Auth::id(),
                'decidido_por_user_id' => Auth::id(),
                'itens_solicitados' => [],
                'prompt_enviado' => '',
                'provider' => 'local',
                'modelo' => 'recorte',
                'status' => ImovelStagingFotoEdicao::APROVADA,
                'caminho_base' => $caminhoBase,
                'edicao_anterior_id' => $anteriorId,
                'recorte' => [
                    ...$janela,
                    'base_largura' => $largura,
                    'base_altura' => $altura,
                    'automatico' => $totalSugestoes !== null,
                    'sugestao' => $totalSugestoes !== null ? abs($sugestao) % $totalSugestoes : null,
                    'total_sugestoes' => $totalSugestoes,
                ],
                'caminho_arquivo_editado' => $destino,
                ...MetadadosFoto::calcularDeBytes($conteudo),
                'iniciada_em' => now(),
                'concluida_em' => now(),
                'decidida_em' => now(),
            ]);

            $foto->update(['edicao_ativa_id' => $edicao->id]);

            return $edicao;
        });

        $foto->unsetRelation('edicaoAtiva');

        return $edicao;
    }

    /**
     * Volta à versão que estava ativa antes do recorte (original ou remoção aprovada).
     *
     * @throws RecorteFotoException
     */
    public function desfazer(ImovelStagingFoto $foto): void
    {
        $ativa = $foto->edicaoAtiva;
        if ($ativa === null || $ativa->tipo !== ImovelStagingFotoEdicao::TIPO_RECORTE) {
            throw new RecorteFotoException('Esta foto não está recortada.');
        }

        $anterior = $ativa->edicao_anterior_id !== null
            ? $foto->edicoes()->whereKey($ativa->edicao_anterior_id)->where('status', ImovelStagingFotoEdicao::APROVADA)->first()
            : null;

        $foto->update(['edicao_ativa_id' => $anterior?->id]);
        $foto->unsetRelation('edicaoAtiva');
    }

    /**
     * Base do recorte: a versão ativa — exceto quando ela já é um recorte;
     * aí reaproveita a base dele (reajustar nunca recorta o recorte).
     *
     * @return array{0: string, 1: ?int}
     */
    public function base(ImovelStagingFoto $foto): array
    {
        $ativa = $foto->edicaoAtiva;

        if ($ativa?->tipo === ImovelStagingFotoEdicao::TIPO_RECORTE && $ativa->caminho_base) {
            return [$ativa->caminho_base, $ativa->edicao_anterior_id];
        }

        return [$foto->caminhoAtivo(), $foto->edicao_ativa_id];
    }

    /**
     * Enquadramentos candidatos, do melhor para o pior, sem repetir áreas
     * quase iguais. Vazio quando a foto é pequena demais para recortar
     * mantendo o mínimo da orientação (800 × 600 ou 600 × 800 px).
     *
     * @param  array{x: float, y: float, largura: float, altura: float}|null  $evitar
     * @return array<int, array{x: int, y: int, largura: int, altura: int}>
     */
    public function sugestoes(GdImage $imagem, ?array $evitar = null): array
    {
        $largura = imagesx($imagem);
        $altura = imagesy($imagem);
        // Sugestões mantêm a orientação da foto: 800 × 600 na horizontal, 600 × 800 na vertical.
        $minimo = MetadadosFoto::minimoPara($largura, $altura);
        $escalaMinima = max($minimo['largura'] / $largura, $minimo['altura'] / $altura);

        if ($escalaMinima > self::ESCALA_MAXIMA) {
            return [];
        }

        // Tamanhos padrão que cabem; o mínimo exato (800 × 600) só quando
        // nenhum deles cabe — recorte maior preserva mais qualidade.
        $escalas = array_values(array_filter(self::ESCALAS, fn (float $e) => $e >= $escalaMinima));
        if ($escalas === []) {
            $escalas = [$escalaMinima];
        }

        $detalhe = ImagemLocal::mapaDetalhe($imagem);
        $integral = $this->integral($detalhe['mapa'], $detalhe['largura'], $detalhe['altura']);
        $mediaGlobal = max(1e-6, $integral[$detalhe['altura']][$detalhe['largura']] / ($detalhe['largura'] * $detalhe['altura']));

        $candidatos = [];
        foreach ($escalas as $escala) {
            $w = max($minimo['largura'], (int) ceil($largura * $escala));
            $h = max($minimo['altura'], (int) ceil($altura * $escala));
            $w = min($w, $largura);
            $h = min($h, $altura);

            for ($i = 0; $i < self::POSICOES_POR_EIXO; $i++) {
                for ($j = 0; $j < self::POSICOES_POR_EIXO; $j++) {
                    $x = (int) round(($largura - $w) * $i / (self::POSICOES_POR_EIXO - 1));
                    $y = (int) round(($altura - $h) * $j / (self::POSICOES_POR_EIXO - 1));
                    $janela = ['x' => $x, 'y' => $y, 'largura' => $w, 'altura' => $h];

                    $candidatos[] = [
                        'janela' => $janela,
                        'nota' => $this->nota($janela, $largura, $altura, $detalhe, $integral, $mediaGlobal, $evitar),
                    ];
                }
            }
        }

        usort($candidatos, fn ($a, $b) => $b['nota'] <=> $a['nota']);

        $escolhidos = [];
        foreach ($candidatos as $candidato) {
            foreach ($escolhidos as $ja) {
                if ($this->iou($candidato['janela'], $ja) > 0.6) {
                    continue 2;
                }
            }
            $escolhidos[] = $candidato['janela'];
            if (count($escolhidos) >= self::MAXIMO_SUGESTOES) {
                break;
            }
        }

        return $escolhidos;
    }

    /**
     * @param  array{x: mixed, y: mixed, largura: mixed, altura: mixed}  $recorte
     * @return array{x: int, y: int, largura: int, altura: int}
     *
     * @throws RecorteFotoException
     */
    private function validarManual(array $recorte, int $largura, int $altura): array
    {
        $janela = [
            'x' => (int) round((float) $recorte['x']),
            'y' => (int) round((float) $recorte['y']),
            'largura' => (int) round((float) $recorte['largura']),
            'altura' => (int) round((float) $recorte['altura']),
        ];

        // Tolerância de arredondamento da tela (px fracionários no celular).
        $janela['x'] = max(0, min($janela['x'], $largura - 1));
        $janela['y'] = max(0, min($janela['y'], $altura - 1));
        $janela['largura'] = min($janela['largura'], $largura - $janela['x']);
        $janela['altura'] = min($janela['altura'], $altura - $janela['y']);

        if (! MetadadosFoto::atendeMinimo($janela['largura'], $janela['altura'])) {
            throw new RecorteFotoException(
                "O recorte ficou com {$janela['largura']} × {$janela['altura']} px. Ele precisa ter pelo menos ".MetadadosFoto::LARGURA_MINIMA.' × '.MetadadosFoto::ALTURA_MINIMA.' px na horizontal ou '
                .MetadadosFoto::ALTURA_MINIMA.' × '.MetadadosFoto::LARGURA_MINIMA.' px na vertical.'
            );
        }

        return $janela;
    }

    /**
     * Nota de um enquadramento: detalhe (evita parede/teto liso) +
     * deslocamento do centro (destaca outra área) + tamanho perto de 70%,
     * menos sobreposição com a área a evitar.
     */
    private function nota(array $janela, int $largura, int $altura, array $detalhe, array $integral, float $mediaGlobal, ?array $evitar): float
    {
        $fx = $detalhe['largura'] / $largura;
        $fy = $detalhe['altura'] / $altura;
        $x1 = max(0, min($detalhe['largura'], (int) floor($janela['x'] * $fx)));
        $y1 = max(0, min($detalhe['altura'], (int) floor($janela['y'] * $fy)));
        $x2 = max($x1 + 1, min($detalhe['largura'], (int) ceil(($janela['x'] + $janela['largura']) * $fx)));
        $y2 = max($y1 + 1, min($detalhe['altura'], (int) ceil(($janela['y'] + $janela['altura']) * $fy)));

        $soma = $integral[$y2][$x2] - $integral[$y1][$x2] - $integral[$y2][$x1] + $integral[$y1][$x1];
        $detalheRelativo = min(2.0, ($soma / (($x2 - $x1) * ($y2 - $y1))) / $mediaGlobal);

        $cx = ($janela['x'] + $janela['largura'] / 2) / $largura - 0.5;
        $cy = ($janela['y'] + $janela['altura'] / 2) / $altura - 0.5;
        $deslocamento = min(1.0, sqrt($cx * $cx + $cy * $cy) / 0.35);

        // Preferência por manter cerca de 70% de cada lado: muda o
        // enquadramento sem perder demais da foto.
        $escala = $janela['largura'] / $largura;
        $tamanho = 1 - min(1.0, abs($escala - self::ESCALA_PREFERIDA) / 0.3);

        $penalidade = 0.0;
        if ($evitar !== null) {
            $penalidade = $this->iou($janela, [
                'x' => $evitar['x'] * $largura,
                'y' => $evitar['y'] * $altura,
                'largura' => $evitar['largura'] * $largura,
                'altura' => $evitar['altura'] * $altura,
            ]);
        }

        return $detalheRelativo + 0.6 * $deslocamento + 0.5 * $tamanho - 1.5 * $penalidade;
    }

    private function iou(array $a, array $b): float
    {
        $x1 = max($a['x'], $b['x']);
        $y1 = max($a['y'], $b['y']);
        $x2 = min($a['x'] + $a['largura'], $b['x'] + $b['largura']);
        $y2 = min($a['y'] + $a['altura'], $b['y'] + $b['altura']);
        $intersecao = max(0, $x2 - $x1) * max(0, $y2 - $y1);
        $uniao = $a['largura'] * $a['altura'] + $b['largura'] * $b['altura'] - $intersecao;

        return $uniao > 0 ? $intersecao / $uniao : 0.0;
    }

    /** Imagem integral (soma acumulada) para somar o detalhe de qualquer janela em O(1). */
    private function integral(array $mapa, int $largura, int $altura): array
    {
        $integral = array_fill(0, $altura + 1, array_fill(0, $largura + 1, 0.0));
        for ($y = 1; $y <= $altura; $y++) {
            $linha = 0.0;
            for ($x = 1; $x <= $largura; $x++) {
                $linha += $mapa[$y - 1][$x - 1];
                $integral[$y][$x] = $integral[$y - 1][$x] + $linha;
            }
        }

        return $integral;
    }
}
