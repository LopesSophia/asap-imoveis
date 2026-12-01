<?php

namespace Tests\Concerns;

/**
 * Gera, em memória, PDFs de ficha técnica no MESMO formato da ficha da
 * Lopes Premier (tabelas: linha de rótulos e, abaixo, linha de valores
 * alinhados pela coluna), para testar a importação sem arquivo real e sem
 * dado pessoal real. Os dados do proprietário aqui são FICTÍCIOS e servem
 * só para provar que nunca são importados.
 *
 * Duas formas de fonte, como no PDF real (exportado do Word):
 *  - "winansi": fonte simples TrueType/WinAnsi, strings literais;
 *  - "type0": fonte composta Identity-H com CMap /ToUnicode.
 */
trait GeraFichaTecnicaPdf
{
    /** Dados pessoais fictícios do proprietário (nunca podem ser importados). */
    public const PROPRIETARIO_NOME = 'Maria Exemplo Fictícia';

    public const PROPRIETARIO_CPF = '123.456.789-09';

    public const PROPRIETARIO_RG = '112223334';

    public const PROPRIETARIO_EMAIL = 'maria.exemplo@example.com';

    public const PROPRIETARIO_CELULAR = '11-91234-5678';

    /**
     * Ficha de referência do enunciado: locação residencial, apartamento,
     * Av. Vereador José Diniz, 2275, apto 32, Brooklin...
     *
     * @param  array<string, string>  $trocas  valor original => novo valor (células)
     * @return array<int, array<int, array{0: float, 1: string}>>
     */
    protected function linhasFichaReferencia(array $trocas = []): array
    {
        $linhas = [
            [[54, 'FICHA TÉCNICA DE IMÓVEL']],
            [[54, 'Bem vindo(a) à Lopes Premier!!!']],
            [[54, 'Obrigado por nos escolher para alugar ou vender seu imóvel!']],
            [[54, 'Dados do imóvel']],
            [[54, 'Transação'], [200.2, 'Finalidade'], [326.2, 'Tipo']],
            [[54, 'Locação'], [200.2, 'Residencial'], [326.2, 'Apartamento']],
            [[54, 'Logradouro'], [452.32, 'Nº']],
            [[54, 'Avenida Vereador José Diniz'], [452.32, '2275']],
            [[54, 'Apto'], [158.28, 'Bloco/Torre'], [305.22, 'Edifício/Condomínio']],
            [[54, '32']],
            [[54, 'Bairro'], [179.24, 'Cidade'], [389.27, 'UF'], [452.32, 'CEP']],
            [[54, 'Brooklin'], [179.24, 'São Paulo'], [389.27, 'SP'], [452.32, '04603-001']],
            [[54, 'Área útil (m²)'], [284.24, 'Ano de construção']],
            [[54, '66'], [284.24, '2022']],
            [[54, 'Descrição do imóvel']],
            [[54, 'Dormitórios'], [158.28, 'Suítes'], [263.27, 'Banheiro'], [368.28, 'Lavabo'], [473.29, 'Sala']],
            [[54, '2'], [158.28, '1'], [263.27, '2'], [368.28, 'Não possui'], [473.29, '1']],
            [[54, 'Cozinha'], [179.24, 'Área de serviço'], [284.24, 'Dependência de serviço'], [431.27, 'Banheiro de serviço']],
            [[54, 'Americana'], [179.24, 'Sim'], [284.24, 'Não possui'], [431.27, 'Não possui']],
            [[54, 'Vagas na garagem'], [179.24, 'Garagem coberta?'], [305.22, 'Vaga fixa?'], [431.27, 'Vaga presa?']],
            [[54, '1'], [179.24, 'Sim'], [305.22, 'Sim'], [431.27, 'Sim']],
            [[54, 'Valor da locação'], [221.25, 'Valor do IPTU'], [494.27, 'Sem título']],
            [[54, 'R$ 5.200,00'], [221.25, 'R$ 370,00']],
            [[54, 'Valor do condomínio'], [284.24, 'Aceita PET?']],
            [[54, 'R$ 1.000,00'], [284.24, 'Sim']],
            [[54, 'Informações complementares']],
            [[54, 'Imóvel reformado?']],
            [[54, 'Não']],
            [[54, 'Imóvel mobiliado?'], [179.24, 'Quais itens estão disponíveis?']],
            [[54, 'Semi mobiliado'], [179.24, 'Armários']],
            [[179.24, 'Armários planejados']],
            [[179.24, 'Guarda roupas']],
            [[54, 'Marque todas as amenidades existentes']],
            [[54, 'Academia']],
            [[54, 'Piscina']],
            [[54, 'Espaço Gourmet']],
            [[54, 'Pet ground']],
            [[54, 'Portaria 24hs']],
            [[54, 'Salão de festas']],
            [[54, 'DADOS DO']],
            [[54, 'PROPRIETÁRIO']],
            [[54, 'Personalidade']],
            [[54, 'Pessoa física']],
            [[54, 'Nome completo']],
            [[54, self::PROPRIETARIO_NOME]],
            [[54, 'CPF'], [221.25, 'RG'], [389.27, 'Email']],
            [[54, self::PROPRIETARIO_CPF], [221.25, self::PROPRIETARIO_RG], [389.27, self::PROPRIETARIO_EMAIL]],
            [[54, 'Celular'], [158.28, 'WhatsApp'], [263.27, 'Telefone'], [389.27, 'Como prefere ser contatado']],
            [[54, self::PROPRIETARIO_CELULAR], [389.27, 'WhatsApp']],
            [[54, 'Caso tenha, anexe aqui as fotos do imóvel']],
            [[54, 'Prefiro que a Lopes Premier faça o registro fotográfico']],
        ];

        if ($trocas !== []) {
            foreach ($linhas as &$linha) {
                foreach ($linha as &$celula) {
                    if (array_key_exists($celula[1], $trocas)) {
                        $celula[1] = $trocas[$celula[1]];
                    }
                }
            }
            unset($linha, $celula);
            $linhas = array_values(array_filter(array_map(
                fn (array $l) => array_values(array_filter($l, fn (array $c) => $c[1] !== '')),
                $linhas
            )));
        }

        return $linhas;
    }

    /**
     * @param  array<int, array<int, array{0: float, 1: string}>>  $linhas
     */
    protected function gerarPdf(array $linhas, string $fonte = 'winansi'): string
    {
        $porPagina = 30;
        $paginas = array_chunk($linhas, $porPagina);
        $cids = [];

        $conteudos = [];
        foreach ($paginas as $linhasPagina) {
            $ops = '';
            $y = 790;
            foreach ($linhasPagina as $linha) {
                foreach ($linha as [$x, $texto]) {
                    // Word posiciona cada trecho com Tm dentro de BT/ET.
                    $ops .= sprintf("BT\n/F1 10 Tf\n1 0 0 1 %.2f %.2f Tm\n%s Tj\nET\n", $x, $y, $this->stringPdf($texto, $fonte, $cids));
                }
                $y -= 18;
            }
            $conteudos[] = $ops;
        }

        $objetos = [];
        $objetos[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $proximo = 5;
        $paginasObj = [];
        foreach ($conteudos as $ops) {
            $comprimido = gzcompress($ops);
            $paginaId = $proximo++;
            $conteudoId = $proximo++;
            $kids[] = "{$paginaId} 0 R";
            $paginasObj[$paginaId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$conteudoId} 0 R >>";
            $paginasObj[$conteudoId] = '<< /Length '.strlen($comprimido)." /Filter /FlateDecode >>\nstream\n{$comprimido}\nendstream";
        }
        $objetos[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';

        if ($fonte === 'type0') {
            $objetos[3] = '<< /Type /Font /Subtype /Type0 /BaseFont /Calibri /Encoding /Identity-H /DescendantFonts [4 0 R] /ToUnicode '.$proximo.' 0 R >>';
            $objetos[4] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Calibri /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 500 >>';
            $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
            foreach (array_chunk($cids, 100, true) as $bloco) {
                $cmap .= count($bloco)." beginbfchar\n";
                foreach ($bloco as $caractere => $cid) {
                    $cmap .= sprintf("<%04X> <%s>\n", $cid, strtoupper(bin2hex(mb_convert_encoding($caractere, 'UTF-16BE', 'UTF-8'))));
                }
                $cmap .= "endbfchar\n";
            }
            $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
            $cmapComprimido = gzcompress($cmap);
            $paginasObj[$proximo] = '<< /Length '.strlen($cmapComprimido)." /Filter /FlateDecode >>\nstream\n{$cmapComprimido}\nendstream";
        } else {
            $objetos[3] = '<< /Type /Font /Subtype /TrueType /BaseFont /Calibri /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 255 >>';
            $objetos[4] = '<< /Producer (Teste) >>';
        }

        return $this->montarArquivo($objetos + $paginasObj);
    }

    /**
     * Reproduz a ESTRUTURA do PDF real da ficha (exportado do Word pelo
     * GemBox), que quebrou a importação na tela:
     *  - cada PALAVRA é um trecho posicionado à parte (Tm próprio), sem o
     *    caractere de espaço — o espaço só existe como distância;
     *  - palavras acentuadas são partidas depois do acento ("Transaçã" +
     *    "o"), como o Word faz;
     *  - fonte TrueType WinAnsi com /FirstChar 33, /Widths e SEM /ToUnicode
     *    (Font::calculateTextWidth do smalot não acha nenhum caractere);
     *  - marcadores de lista numa fonte Type0 SymbolMT (Identity-H,
     *    /ToUnicode para U+F0B7, só /DW, sem /W).
     * Sem nenhum dado pessoal real.
     *
     * @param  array<int, array<int, array{0: float, 1: string}>>  $linhas
     */
    protected function gerarPdfEstiloWord(array $linhas): string
    {
        $tamanho = 10.5;
        $larguraGlifo = 500;  // /Widths uniforme da fonte de teste
        $larguraEspaco = 250; // espaço: só a distância entre as palavras
        $marcador = "\u{F0B7}";

        $paginas = [];
        foreach (array_chunk($linhas, 34) as $linhasPagina) {
            $ops = '';
            $y = 780.0;
            foreach ($linhasPagina as $linha) {
                foreach ($linha as [$x, $texto]) {
                    if ($texto === $marcador) {
                        $ops .= sprintf("BT\n/F2 %.1f Tf\n1 0 0 1 %.2f %.2f Tm\n<0078> Tj\nET\n", $tamanho, $x, $y);

                        continue;
                    }
                    $cursor = (float) $x;
                    foreach (explode(' ', $texto) as $palavra) {
                        // Word parte a palavra logo depois da letra acentuada.
                        $pedacos = preg_split('/(?<=[^\x00-\x7F])(?=[\x00-\x7F])/u', $palavra) ?: [$palavra];
                        foreach ($pedacos as $pedaco) {
                            if ($pedaco === '') {
                                continue;
                            }
                            $bytes = mb_convert_encoding($pedaco, 'Windows-1252', 'UTF-8');
                            $ops .= sprintf("BT\n/F0 %.1f Tf\n1 0 0 1 %.2f %.2f Tm\n(%s) Tj\nET\n", $tamanho, $cursor, $y, strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
                            $cursor += strlen($bytes) * $larguraGlifo / 1000 * $tamanho;
                        }
                        $cursor += $larguraEspaco / 1000 * $tamanho;
                    }
                }
                $y -= 12.1;
            }
            $paginas[] = $ops;
        }

        $objetos = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /TrueType /Name /F0 /BaseFont /Calibri /Encoding /WinAnsiEncoding /FirstChar 33 /LastChar 255 /Widths ['
                .implode(' ', array_fill(0, 223, $larguraGlifo)).'] >>',
            4 => '<< /Type /Font /Subtype /Type0 /Name /F2 /BaseFont /AAAAEQ+SymbolMT /Encoding /Identity-H /DescendantFonts [5 0 R] /ToUnicode 6 0 R >>',
            5 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /AAAAEQ+SymbolMT /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 460 >>',
        ];
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n1 beginbfchar\n<0078> <F0B7>\nendbfchar\nendcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $cmapComprimido = gzcompress($cmap);
        $objetos[6] = '<< /Length '.strlen($cmapComprimido)." /Filter /FlateDecode >>\nstream\n{$cmapComprimido}\nendstream";

        $kids = [];
        $proximo = 7;
        foreach ($paginas as $ops) {
            $comprimido = gzcompress($ops);
            $paginaId = $proximo++;
            $conteudoId = $proximo++;
            $kids[] = "{$paginaId} 0 R";
            $objetos[$paginaId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F0 3 0 R /F2 4 0 R >> >> /Contents {$conteudoId} 0 R >>";
            $objetos[$conteudoId] = '<< /Length '.strlen($comprimido)." /Filter /FlateDecode >>\nstream\n{$comprimido}\nendstream";
        }
        $objetos[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';

        return $this->montarArquivo($objetos);
    }

    /**
     * Linhas com a introdução e os marcadores de lista do PDF real, antes
     * da ficha de referência.
     *
     * @return array<int, array<int, array{0: float, 1: string}>>
     */
    protected function linhasFichaEstiloWord(): array
    {
        $marcador = "\u{F0B7}";
        $intro = [
            [[54, 'FICHA TÉCNICA DE IMÓVEL']],
            [[54, 'Obrigado por nos escolher para alugar ou vender seu imóvel!']],
            [[54, 'O preenchimento completo e correto desta ficha nos permite:']],
            [[72, $marcador], [90, 'avaliar o imóvel com precisão']],
            [[72, $marcador], [90, 'agilizar visitas, análises e propostas']],
        ];

        return [...$intro, ...array_slice($this->linhasFichaReferencia(), 3)];
    }

    /** PDF digitalizado: uma página só com imagem, sem nenhum texto. */
    protected function gerarPdfSoImagem(): string
    {
        $pixel = "\xFF\xFF\xFF";
        $objetos = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >>',
            4 => "<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Length 3 >>\nstream\n{$pixel}\nendstream",
        ];
        $ops = "q\n595 0 0 842 0 0 cm\n/Im1 Do\nQ\n";
        $objetos[5] = '<< /Length '.strlen($ops)." >>\nstream\n{$ops}\nendstream";

        return $this->montarArquivo($objetos);
    }

    /** @param  array<int, string>  $cids */
    private function stringPdf(string $texto, string $fonte, array &$cids): string
    {
        if ($fonte === 'type0') {
            $hex = '';
            foreach (mb_str_split($texto) as $caractere) {
                $cids[$caractere] ??= count($cids) + 3;
                $hex .= sprintf('%04X', $cids[$caractere]);
            }

            return "<{$hex}>";
        }

        $bytes = mb_convert_encoding($texto, 'Windows-1252', 'UTF-8');

        return '('.strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).')';
    }

    /** @param  array<int, string>  $objetos */
    private function montarArquivo(array $objetos): string
    {
        ksort($objetos);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objetos as $id => $corpo) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$corpo}\nendobj\n";
        }
        $xref = strlen($pdf);
        $total = max(array_keys($objetos)) + 1;
        $pdf .= "xref\n0 {$total}\n0000000000 65535 f \n";
        for ($i = 1; $i < $total; $i++) {
            $pdf .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }

        return $pdf."trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
