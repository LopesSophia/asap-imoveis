<?php

namespace App\Services\Pdf;

/**
 * Remonta, a partir de trechos de texto posicionados (x, y, fim, tamanho),
 * as linhas visuais de uma página e as células de cada linha (colunas de
 * tabela). Compartilhado pelos leitores de PDF (smalot e o leitor
 * interno), para que os dois entreguem exatamente o mesmo formato.
 */
final class MontadorLinhasPdf
{
    /**
     * Remonta as linhas na ordem visual: agrupa trechos pela altura (y),
     * ordena cada linha por x e abre uma nova célula quando o vão entre
     * dois trechos é largo (colunas de tabela).
     *
     * @param  array<int, array{x: float, y: float, fim: float, tamanho: float, texto: string}>  $trechos
     * @return array<int, array<int, array{x: float, texto: string}>>
     */
    public static function montar(array $trechos): array
    {
        usort($trechos, fn (array $a, array $b) => [-round($a['y'], 1), $a['x']] <=> [-round($b['y'], 1), $b['x']]);

        $linhas = [];
        foreach ($trechos as $trecho) {
            $ultima = array_key_last($linhas);
            $tolerancia = $trecho['tamanho'] * 0.45;
            if ($ultima !== null && abs($linhas[$ultima]['y'] - $trecho['y']) <= $tolerancia) {
                $linhas[$ultima]['trechos'][] = $trecho;
            } else {
                $linhas[] = ['y' => $trecho['y'], 'trechos' => [$trecho]];
            }
        }

        $saida = [];
        foreach ($linhas as $linha) {
            $itens = $linha['trechos'];
            usort($itens, fn (array $a, array $b) => $a['x'] <=> $b['x']);
            $celulas = [];
            $fimAnterior = null;
            foreach ($itens as $item) {
                $atual = array_key_last($celulas);
                $vao = $fimAnterior === null ? 0.0 : $item['x'] - $fimAnterior;
                if ($atual === null || $vao > $item['tamanho'] * 1.6) {
                    $celulas[] = ['x' => round($item['x'], 2), 'texto' => $item['texto']];
                } else {
                    if ($vao > $item['tamanho'] * 0.15 && ! str_ends_with($celulas[$atual]['texto'], ' ') && ! str_starts_with($item['texto'], ' ')) {
                        $celulas[$atual]['texto'] .= ' ';
                    }
                    $celulas[$atual]['texto'] .= $item['texto'];
                }
                $fimAnterior = max($fimAnterior ?? $item['fim'], $item['fim']);
            }

            $limpas = [];
            foreach ($celulas as $celula) {
                $celula['texto'] = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $celula['texto']) ?? $celula['texto']);
                if ($celula['texto'] !== '') {
                    $limpas[] = $celula;
                }
            }
            if ($limpas !== []) {
                $saida[] = $limpas;
            }
        }

        return $saida;
    }
}
