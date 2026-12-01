<?php

namespace App\Services\Pdf;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Leitor principal: smalot/pdfparser (PHP puro, sem programas externos e
 * sem rede). A biblioteca decodifica objetos, filtros e fontes (inclusive
 * Type0 com /ToUnicode); daqui saem os trechos posicionados de cada
 * página (getDataTm, com fonte e tamanho), e a largura de cada trecho vem
 * das larguras da própria fonte — o que permite separar as colunas das
 * tabelas da ficha exatamente como o leitor interno faz.
 */
class LeitorPdfSmalot
{
    private const MAX_PAGINAS = 50;

    /** Largura média de um caractere (em fração do tamanho da fonte) quando a fonte não traz /Widths. */
    private const LARGURA_MEDIA_CARACTERE = 0.5;

    /**
     * @return array<int, array<int, array{x: float, texto: string}>>
     *
     * @throws LeituraPdfException
     */
    public function linhas(string $conteudo): array
    {
        if (! str_contains(substr($conteudo, 0, 1024), '%PDF-')) {
            throw new LeituraPdfException('O arquivo não é um PDF válido.');
        }

        $config = new Config;
        $config->setDataTmFontInfoHasToBeIncluded(true);
        $config->setRetainImageContent(false);

        try {
            $documento = (new Parser([], $config))->parseContent($conteudo);
            $linhas = [];
            foreach (array_slice($documento->getPages(), 0, self::MAX_PAGINAS) as $pagina) {
                $trechos = [];
                foreach ($pagina->getDataTm() as $item) {
                    $trecho = $this->trecho($item, $pagina);
                    if ($trecho !== null) {
                        $trechos[] = $trecho;
                    }
                }
                array_push($linhas, ...MontadorLinhasPdf::montar($trechos));
            }

            return $linhas;
        } catch (LeituraPdfException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Só o tipo do erro: a mensagem da biblioteca pode citar conteúdo do arquivo.
            throw new LeituraPdfException('O PDF não pôde ser lido pelo smalot/pdfparser ('.$e::class.').', 0, $e);
        }
    }

    /**
     * @param  array<int, mixed>  $item  [Tm, texto, fontId, fontSize]
     * @return array{x: float, y: float, fim: float, tamanho: float, texto: string}|null
     */
    private function trecho(array $item, Page $pagina): ?array
    {
        [$tm, $texto] = $item;
        $texto = (string) $texto;
        if (trim($texto) === '' || ! is_array($tm) || count($tm) < 6) {
            return null;
        }

        $escalaVertical = abs((float) $tm[3]) ?: 1.0;
        $escalaHorizontal = abs((float) $tm[0]) ?: 1.0;
        $tamanho = abs((float) ($item[3] ?? 1)) * $escalaVertical;
        $tamanho = $tamanho > 0 ? $tamanho : 1.0;

        $x = (float) $tm[4];
        $fonte = isset($item[2]) ? $pagina->getFont((string) $item[2]) : null;
        $unidades = $fonte instanceof Font ? $this->larguraEmUnidades($fonte, $texto) : mb_strlen($texto) * 1000 * self::LARGURA_MEDIA_CARACTERE;
        $largura = $unidades / 1000 * abs((float) ($item[3] ?? 1)) * $escalaHorizontal;

        return ['x' => $x, 'y' => (float) $tm[5], 'fim' => $x + $largura, 'tamanho' => $tamanho, 'texto' => $texto];
    }

    /**
     * Largura do trecho em milésimos do tamanho da fonte, pelas larguras
     * declaradas na própria fonte. Font::calculateTextWidth do smalot não
     * serve aqui: em fontes WinAnsi sem /ToUnicode (as do Word) ele não
     * encontra nenhum caractere e devolve null — e uma largura estimada
     * faz o espaço entre palavras sumir ou aparecer no meio de palavras.
     */
    private function larguraEmUnidades(Font $fonte, string $texto): float
    {
        $padrao = 1000 * self::LARGURA_MEDIA_CARACTERE;
        try {
            $detalhes = $fonte->getDetails();
            $tabela = array_flip(array_map('strval', $fonte->loadTranslateTable()));
        } catch (Throwable) {
            return mb_strlen($texto) * $padrao;
        }

        if (($detalhes['Subtype'] ?? null) === 'Type0') {
            $descendente = $detalhes['DescendantFonts'][0] ?? [];
            $larguras = $this->largurasCid($descendente['W'] ?? []);
            $larguraPadrao = is_numeric($descendente['DW'] ?? null) ? (float) $descendente['DW'] : 1000.0;
            $total = 0.0;
            foreach (mb_str_split($texto) as $caractere) {
                $cid = $tabela[$caractere] ?? null;
                $total += $cid !== null ? ($larguras[(int) $cid] ?? $larguraPadrao) : $larguraPadrao;
            }

            return $total;
        }

        $primeiro = (int) ($detalhes['FirstChar'] ?? 0);
        $larguras = array_values((array) ($detalhes['Widths'] ?? []));
        $macRoman = ($detalhes['Encoding'] ?? null) === 'MacRomanEncoding';
        $total = 0.0;
        foreach (mb_str_split($texto) as $caractere) {
            $codigo = $tabela[$caractere] ?? null;
            if ($codigo === null) {
                $byte = $macRoman ? @iconv('UTF-8', 'MACINTOSH//IGNORE', $caractere) : @mb_convert_encoding($caractere, 'Windows-1252', 'UTF-8');
                $codigo = is_string($byte) && strlen($byte) === 1 && $byte !== '?' ? ord($byte) : null;
            }
            $indice = $codigo === null ? null : (int) $codigo - $primeiro;
            $total += $indice !== null && isset($larguras[$indice]) && is_numeric($larguras[$indice]) ? (float) $larguras[$indice] : $padrao;
        }

        return $total;
    }

    /**
     * Array /W de fonte CID: "c [w1 w2 ...]" ou "c1 c2 w".
     *
     * @return array<int, float>
     */
    private function largurasCid(mixed $w): array
    {
        $w = array_values((array) $w);
        $larguras = [];
        for ($i = 0; $i < count($w);) {
            $primeiro = (int) $w[$i];
            $proximo = $w[$i + 1] ?? null;
            if (is_array($proximo)) {
                foreach (array_values($proximo) as $k => $largura) {
                    $larguras[$primeiro + $k] = (float) $largura;
                }
                $i += 2;
            } elseif (is_numeric($proximo) && is_numeric($w[$i + 2] ?? null)) {
                for ($c = $primeiro; $c <= (int) $proximo && $c - $primeiro < 65536; $c++) {
                    $larguras[$c] = (float) $w[$i + 2];
                }
                $i += 3;
            } else {
                break;
            }
        }

        return $larguras;
    }
}
