<?php

namespace App\Services\Pdf;

/**
 * Leitor de texto de PDF em PHP puro — sem programas externos, sem
 * bibliotecas extras e sem nenhuma chamada de rede. Cobre o que fichas
 * técnicas geradas por editores de texto (Word, GemBox, LibreOffice,
 * geradores de relatório) usam na prática:
 *
 *  - objetos diretos e "object streams" (PDF 1.5+);
 *  - filtros FlateDecode (com preditor PNG) e ASCIIHexDecode;
 *  - fontes simples (WinAnsi/Standard/MacRoman + /Differences) e
 *    compostas (Type0/Identity-H) via CMap /ToUnicode;
 *  - posicionamento de texto (Tm, Td, TD, T*, cm, q/Q) para remontar as
 *    linhas na ordem visual, inclusive células de tabela lado a lado;
 *  - Form XObjects com texto.
 *
 * PDF só de imagem (digitalizado) devolve texto vazio: quem chama decide
 * a mensagem. PDF criptografado lança LeituraPdfException.
 */
class LeitorTextoPdf
{
    private const MAX_BYTES_DESCOMPRIMIDOS = 20 * 1024 * 1024;

    private const MAX_PAGINAS = 50;

    private const MAX_PROFUNDIDADE_XOBJECT = 5;

    /** @var array<int, mixed> objetos já resolvidos, por número */
    private array $objetos = [];

    /** @var array<int, array{inicio: int}> posição de cada objeto no arquivo */
    private array $posicoes = [];

    private string $dados = '';

    /** @var array<string, array<string, mixed>> fontes já preparadas, por chave do objeto */
    private array $cacheFontes = [];

    /** Texto corrido, uma linha visual por linha; colunas separadas por " | ". */
    public function extrair(string $conteudo): string
    {
        $paginas = [];
        foreach ($this->linhasPorPagina($conteudo) as $linhas) {
            $paginas[] = implode("\n", array_map(
                fn (array $celulas) => implode(' | ', array_column($celulas, 'texto')),
                $linhas
            ));
        }

        return trim(implode("\n\n", array_filter($paginas, fn (string $p) => trim($p) !== '')));
    }

    /**
     * Linhas visuais de todas as páginas, em ordem. Cada linha é uma lista
     * de células (trechos separados por um vão largo, como colunas de
     * tabela), com a posição horizontal de início de cada uma — útil para
     * casar o valor de uma tabela com o rótulo da coluna acima dele.
     *
     * @return array<int, array<int, array{x: float, texto: string}>>
     */
    public function linhas(string $conteudo): array
    {
        return array_merge([], ...$this->linhasPorPagina($conteudo));
    }

    /** @return array<int, array<int, array<int, array{x: float, texto: string}>>> */
    private function linhasPorPagina(string $conteudo): array
    {
        if (! str_contains(substr($conteudo, 0, 1024), '%PDF-')) {
            throw new LeituraPdfException('O arquivo não é um PDF válido.');
        }

        $this->dados = $conteudo;
        $this->objetos = [];
        $this->posicoes = [];
        $this->cacheFontes = [];

        $this->indexarObjetos();

        if (preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/', $conteudo) === 1 || preg_match('/\/Encrypt\s*<</', $conteudo) === 1) {
            throw new LeituraPdfException('O PDF está protegido e não pode ser lido.');
        }

        $paginas = [];
        foreach (array_slice($this->paginas(), 0, self::MAX_PAGINAS) as $pagina) {
            $paginas[] = $this->linhasDaPagina($pagina);
        }
        // Nada do arquivo fica retido na instância depois da leitura.
        $this->dados = '';
        $this->objetos = [];
        $this->posicoes = [];
        $this->cacheFontes = [];

        return $paginas;
    }

    // ------------------------------------------------------------------
    // Objetos
    // ------------------------------------------------------------------

    private function indexarObjetos(): void
    {
        preg_match_all('/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $this->dados, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as $i => $numero) {
            // Revisões incrementais: a última definição vence.
            $this->posicoes[(int) $numero[0]] = ['inicio' => $m[0][$i][1] + strlen($m[0][$i][0])];
        }

        // Object streams (PDF 1.5+): objetos comprimidos dentro de outros.
        foreach (array_keys($this->posicoes) as $numero) {
            $obj = $this->objetoBruto($numero);
            if (is_array($obj) && isset($obj['__stream']) && ($obj['dict']['Type'] ?? null) === '/ObjStm') {
                $this->expandirObjStm($obj);
            }
        }
    }

    /** @param  array<string, mixed>  $obj */
    private function expandirObjStm(array $obj): void
    {
        $conteudo = $this->decodificarStream($obj);
        if ($conteudo === null) {
            return;
        }
        $n = (int) $this->resolver($obj['dict']['N'] ?? 0);
        $primeiro = (int) $this->resolver($obj['dict']['First'] ?? 0);
        $cabecalho = preg_split('/\s+/', trim(substr($conteudo, 0, $primeiro))) ?: [];
        for ($i = 0; $i + 1 < count($cabecalho) && $i / 2 < $n; $i += 2) {
            $numero = (int) $cabecalho[$i];
            if (isset($this->objetos[$numero]) || isset($this->posicoes[$numero])) {
                continue;
            }
            $parser = new ParserObjetoPdf($conteudo, $primeiro + (int) $cabecalho[$i + 1]);
            $this->objetos[$numero] = $parser->ler();
        }
    }

    private function objetoBruto(int $numero): mixed
    {
        if (array_key_exists($numero, $this->objetos)) {
            return $this->objetos[$numero];
        }
        if (! isset($this->posicoes[$numero])) {
            return null;
        }

        $this->objetos[$numero] = null; // evita recursão infinita em referência circular
        $parser = new ParserObjetoPdf($this->dados, $this->posicoes[$numero]['inicio']);
        $valor = $parser->ler();
        $pos = $parser->posicao();

        if (is_array($valor) && ! array_is_list($valor) && preg_match('/\G\s*stream\r?\n?/', $this->dados, $s, 0, $pos) === 1) {
            $inicio = $pos + strlen($s[0]);
            $comprimento = $valor['Length'] ?? null;
            $comprimento = is_array($comprimento) && isset($comprimento['__ref']) ? $this->resolver($comprimento) : $comprimento;
            $bruto = null;
            if (is_int($comprimento) && $comprimento >= 0 && substr($this->dados, $inicio + $comprimento, 30) !== false
                && preg_match('/^\s*endstream/', (string) substr($this->dados, $inicio + $comprimento, 30)) === 1) {
                $bruto = substr($this->dados, $inicio, $comprimento);
            }
            if ($bruto === null) {
                $fim = strpos($this->dados, 'endstream', $inicio);
                $bruto = $fim === false ? '' : rtrim(substr($this->dados, $inicio, $fim - $inicio), "\r\n");
            }
            $valor = ['__stream' => true, 'dict' => $valor, 'bruto' => $bruto];
        }

        return $this->objetos[$numero] = $valor;
    }

    private function resolver(mixed $valor, int $profundidade = 0): mixed
    {
        while (is_array($valor) && isset($valor['__ref']) && $profundidade++ < 32) {
            $valor = $this->objetoBruto($valor['__ref']);
        }

        return $valor;
    }

    /** @return array<string, mixed> */
    private function dicionario(mixed $valor): array
    {
        $valor = $this->resolver($valor);
        if (is_array($valor) && isset($valor['__stream'])) {
            return $valor['dict'];
        }

        return is_array($valor) && ! array_is_list($valor) ? $valor : [];
    }

    /** @param  array<string, mixed>  $stream */
    private function decodificarStream(array $stream): ?string
    {
        $dados = $stream['bruto'];
        $filtros = $this->resolver($stream['dict']['Filter'] ?? []);
        $filtros = is_array($filtros) ? array_map(fn ($f) => $this->resolver($f), $filtros) : [$filtros];
        $parametros = $this->resolver($stream['dict']['DecodeParms'] ?? []);
        $parametros = is_array($parametros) && array_is_list($parametros) ? $parametros : [$parametros];

        foreach (array_values($filtros) as $i => $filtro) {
            $dados = match ($filtro) {
                '/FlateDecode', '/Fl' => $this->inflar($dados, $this->dicionario($parametros[$i] ?? [])),
                '/ASCIIHexDecode', '/AHx' => @hex2bin(preg_replace('/[^0-9A-Fa-f]/', '', rtrim($dados, ">\r\n ")).(strlen(preg_replace('/[^0-9A-Fa-f]/', '', rtrim($dados, ">\r\n "))) % 2 ? '0' : '')) ?: null,
                default => null, // imagens (DCT, JBIG2, CCITT…) não têm texto
            };
            if ($dados === null) {
                return null;
            }
        }

        return $dados;
    }

    /** @param  array<string, mixed>  $parametros */
    private function inflar(string $dados, array $parametros): ?string
    {
        $saida = @gzuncompress($dados, self::MAX_BYTES_DESCOMPRIMIDOS);
        if ($saida === false) {
            $saida = @gzinflate($dados, self::MAX_BYTES_DESCOMPRIMIDOS);
        }
        if ($saida === false) {
            $saida = @gzinflate(substr($dados, 2), self::MAX_BYTES_DESCOMPRIMIDOS);
        }
        if ($saida === false) {
            return null;
        }

        $preditor = (int) ($parametros['Predictor'] ?? 1);
        if ($preditor >= 10) {
            $saida = $this->desfazerPreditorPng($saida, (int) ($parametros['Columns'] ?? 1) * (int) ($parametros['Colors'] ?? 1) * max(1, (int) ($parametros['BitsPerComponent'] ?? 8)) / 8);
        }

        return $saida;
    }

    private function desfazerPreditorPng(string $dados, float $colunas): string
    {
        $largura = max(1, (int) ceil($colunas));
        $saida = '';
        $anterior = str_repeat("\0", $largura);
        for ($pos = 0; $pos + $largura < strlen($dados) + 1; $pos += $largura + 1) {
            $tipo = ord($dados[$pos]);
            $linha = substr($dados, $pos + 1, $largura);
            $nova = '';
            for ($i = 0; $i < strlen($linha); $i++) {
                $esquerda = $i > 0 ? ord($nova[$i - 1]) : 0;
                $cima = ord($anterior[$i] ?? "\0");
                $diag = $i > 0 ? ord($anterior[$i - 1] ?? "\0") : 0;
                $b = ord($linha[$i]);
                $b = match ($tipo) {
                    1 => $b + $esquerda,
                    2 => $b + $cima,
                    3 => $b + intdiv($esquerda + $cima, 2),
                    4 => $b + $this->paeth($esquerda, $cima, $diag),
                    default => $b,
                };
                $nova .= chr($b & 0xFF);
            }
            $saida .= $nova;
            $anterior = str_pad($nova, $largura, "\0");
        }

        return $saida;
    }

    private function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    // ------------------------------------------------------------------
    // Páginas
    // ------------------------------------------------------------------

    /** @return array<int, array{dict: array<string, mixed>, recursos: array<string, mixed>}> */
    private function paginas(): array
    {
        $raiz = null;
        if (preg_match_all('/\/Root\s+(\d+)\s+\d+\s+R/', $this->dados, $m) > 0) {
            $raiz = $this->dicionario(['__ref' => (int) end($m[1])]);
        }
        if ($raiz === null || $raiz === []) {
            foreach (array_keys($this->posicoes + $this->objetos) as $numero) {
                $d = $this->dicionario(['__ref' => $numero]);
                if (($d['Type'] ?? null) === '/Catalog') {
                    $raiz = $d;
                    break;
                }
            }
        }

        $paginas = [];
        if (isset($raiz['Pages'])) {
            $this->percorrerArvore($raiz['Pages'], [], $paginas, 0);
        }

        return $paginas;
    }

    /**
     * @param  array<string, mixed>  $recursosHerdados
     * @param  array<int, array{dict: array<string, mixed>, recursos: array<string, mixed>}>  $paginas
     */
    private function percorrerArvore(mixed $no, array $recursosHerdados, array &$paginas, int $profundidade): void
    {
        if ($profundidade > 32 || count($paginas) >= self::MAX_PAGINAS) {
            return;
        }
        $dict = $this->dicionario($no);
        $recursos = isset($dict['Resources']) ? $this->dicionario($dict['Resources']) : $recursosHerdados;

        if (($dict['Type'] ?? null) === '/Pages' || isset($dict['Kids'])) {
            foreach ((array) $this->resolver($dict['Kids'] ?? []) as $filho) {
                $this->percorrerArvore($filho, $recursos, $paginas, $profundidade + 1);
            }

            return;
        }

        $paginas[] = ['dict' => $dict, 'recursos' => $recursos];
    }

    /**
     * @param  array{dict: array<string, mixed>, recursos: array<string, mixed>}  $pagina
     * @return array<int, array<int, array{x: float, texto: string}>>
     */
    private function linhasDaPagina(array $pagina): array
    {
        $conteudos = $this->resolver($pagina['dict']['Contents'] ?? null);
        $partes = [];
        foreach (is_array($conteudos) && array_is_list($conteudos) ? $conteudos : [$pagina['dict']['Contents'] ?? null] as $ref) {
            $stream = $this->resolver($ref);
            if (is_array($stream) && isset($stream['__stream'])) {
                $partes[] = (string) $this->decodificarStream($stream);
            }
        }

        $trechos = [];
        $this->interpretar(implode("\n", $partes), $pagina['recursos'], [1, 0, 0, 1, 0, 0], $trechos, 0);

        return MontadorLinhasPdf::montar($trechos);
    }

    // ------------------------------------------------------------------
    // Interpretação do conteúdo
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $recursos
     * @param  array<int, float>  $ctmInicial
     * @param  array<int, array{x: float, y: float, fim: float, tamanho: float, texto: string}>  $trechos
     */
    private function interpretar(string $conteudo, array $recursos, array $ctmInicial, array &$trechos, int $profundidade): void
    {
        $fontes = $this->dicionario($recursos['Font'] ?? []);
        $xobjects = $this->dicionario($recursos['XObject'] ?? []);

        $ctm = $ctmInicial;
        $pilha = [];
        $tm = $tlm = [1, 0, 0, 1, 0, 0];
        $fonte = null;
        $tamanho = 1.0;
        $entrelinha = 0.0;
        $espacoCaractere = 0.0;
        $espacoPalavra = 0.0;
        $escalaH = 1.0;
        $operandos = [];

        $tokens = new ParserObjetoPdf($conteudo, 0);
        while (($token = $tokens->proximoToken()) !== null) {
            if (! ($token instanceof OperadorPdf)) {
                $operandos[] = $token;

                continue;
            }

            $op = $token->nome;
            switch ($op) {
                case 'q':
                    $pilha[] = $ctm;
                    break;
                case 'Q':
                    $ctm = array_pop($pilha) ?? $ctm;
                    break;
                case 'cm':
                    if (count($operandos) >= 6) {
                        $ctm = $this->multiplicar(array_map('floatval', array_slice($operandos, -6)), $ctm);
                    }
                    break;
                case 'BT':
                    $tm = $tlm = [1, 0, 0, 1, 0, 0];
                    break;
                case 'Tf':
                    $nomeFonte = ltrim((string) ($operandos[count($operandos) - 2] ?? ''), '/');
                    $tamanho = (float) ($operandos[count($operandos) - 1] ?? 1);
                    $fonte = $this->fonte($fontes[$nomeFonte] ?? null);
                    break;
                case 'Tc':
                    $espacoCaractere = (float) end($operandos);
                    break;
                case 'Tw':
                    $espacoPalavra = (float) end($operandos);
                    break;
                case 'Tz':
                    $escalaH = (float) end($operandos) / 100;
                    break;
                case 'TL':
                    $entrelinha = (float) end($operandos);
                    break;
                case 'Td':
                case 'TD':
                    $tx = (float) ($operandos[count($operandos) - 2] ?? 0);
                    $ty = (float) ($operandos[count($operandos) - 1] ?? 0);
                    if ($op === 'TD') {
                        $entrelinha = -$ty;
                    }
                    $tlm = $this->multiplicar([1, 0, 0, 1, $tx, $ty], $tlm);
                    $tm = $tlm;
                    break;
                case 'Tm':
                    if (count($operandos) >= 6) {
                        $tlm = $tm = array_map('floatval', array_slice($operandos, -6));
                    }
                    break;
                case 'T*':
                    $tlm = $this->multiplicar([1, 0, 0, 1, 0, -$entrelinha], $tlm);
                    $tm = $tlm;
                    break;
                case "'":
                case '"':
                case 'Tj':
                case 'TJ':
                    if ($op === "'" || $op === '"') {
                        $tlm = $this->multiplicar([1, 0, 0, 1, 0, -$entrelinha], $tlm);
                        $tm = $tlm;
                    }
                    $argumento = end($operandos);
                    $itens = $op === 'TJ' && is_array($argumento) ? $argumento : [$argumento];
                    $this->mostrarTexto($itens, $fonte, $tamanho, $espacoCaractere, $espacoPalavra, $escalaH, $tm, $ctm, $trechos);
                    break;
                case 'Do':
                    $xobject = $this->resolver($xobjects[ltrim((string) end($operandos), '/')] ?? null);
                    if ($profundidade < self::MAX_PROFUNDIDADE_XOBJECT && is_array($xobject) && isset($xobject['__stream'])
                        && ($xobject['dict']['Subtype'] ?? null) === '/Form') {
                        $matriz = $this->resolver($xobject['dict']['Matrix'] ?? null);
                        $ctmForm = is_array($matriz) && count($matriz) === 6 ? $this->multiplicar(array_map('floatval', $matriz), $ctm) : $ctm;
                        $recursosForm = isset($xobject['dict']['Resources']) ? $this->dicionario($xobject['dict']['Resources']) : $recursos;
                        $this->interpretar((string) $this->decodificarStream($xobject), $recursosForm, $ctmForm, $trechos, $profundidade + 1);
                    }
                    break;
                case 'BI':
                    $tokens->pularImagemEmbutida();
                    break;
            }
            $operandos = [];
        }
    }

    /**
     * @param  array<int, mixed>  $itens
     * @param  array<string, mixed>|null  $fonte
     * @param  array<int, float>  $tm
     * @param  array<int, float>  $ctm
     * @param  array<int, array{x: float, y: float, fim: float, tamanho: float, texto: string}>  $trechos
     */
    private function mostrarTexto(array $itens, ?array $fonte, float $tamanho, float $tc, float $tw, float $th, array &$tm, array $ctm, array &$trechos): void
    {
        foreach ($itens as $item) {
            if (is_int($item) || is_float($item)) {
                $tm = $this->multiplicar([1, 0, 0, 1, -$item / 1000 * $tamanho * $th, 0], $tm);

                continue;
            }
            if (! ($item instanceof StringPdf)) {
                continue;
            }

            $inicio = $this->multiplicar($tm, $ctm);
            $texto = '';
            foreach ($this->codigos($item->bytes, $fonte) as [$codigo, $bytes]) {
                $caractere = $this->unicode($codigo, $bytes, $fonte);
                $largura = $this->largura($codigo, $fonte);
                $avanco = ($largura / 1000 * $tamanho + $tc + ($bytes === ' ' ? $tw : 0)) * $th;
                $tm = $this->multiplicar([1, 0, 0, 1, $avanco, 0], $tm);
                $texto .= $caractere;
            }
            if ($texto === '') {
                continue;
            }
            $fim = $this->multiplicar($tm, $ctm);
            $escala = sqrt($inicio[2] ** 2 + $inicio[3] ** 2);
            $trechos[] = [
                'x' => $inicio[4],
                'y' => $inicio[5],
                'fim' => $fim[4],
                'tamanho' => max(0.1, abs($tamanho * ($escala ?: 1))),
                'texto' => $texto,
            ];
        }
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     * @return array<int, float>
     */
    private function multiplicar(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    // ------------------------------------------------------------------
    // Fontes
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function fonte(mixed $ref): ?array
    {
        if ($ref === null) {
            return null;
        }
        $chave = is_array($ref) && isset($ref['__ref']) ? 'r'.$ref['__ref'] : md5(serialize($ref));
        if (isset($this->cacheFontes[$chave])) {
            return $this->cacheFontes[$chave];
        }

        $dict = $this->dicionario($ref);
        $composta = ($dict['Subtype'] ?? null) === '/Type0';
        $fonte = [
            'composta' => $composta,
            'tamanhoCodigo' => $composta ? 2 : 1,
            'faixas' => [],
            'mapa' => [],
            'diferencas' => [],
            'codificacao' => 'WinAnsi',
            'larguras' => [],
            'larguraPadrao' => $composta ? 1000 : 500,
        ];

        if (isset($dict['ToUnicode'])) {
            $cmap = $this->resolver($dict['ToUnicode']);
            if (is_array($cmap) && isset($cmap['__stream'])) {
                $this->lerCmap((string) $this->decodificarStream($cmap), $fonte);
            }
        }

        if ($composta) {
            $descendentes = (array) $this->resolver($dict['DescendantFonts'] ?? []);
            $cid = $this->dicionario($descendentes[0] ?? []);
            $fonte['larguraPadrao'] = (float) $this->resolver($cid['DW'] ?? 1000);
            $w = (array) $this->resolver($cid['W'] ?? []);
            for ($i = 0; $i < count($w);) {
                $primeiro = (int) $this->resolver($w[$i]);
                $proximo = $this->resolver($w[$i + 1] ?? null);
                if (is_array($proximo)) {
                    foreach (array_values($proximo) as $k => $largura) {
                        $fonte['larguras'][$primeiro + $k] = (float) $this->resolver($largura);
                    }
                    $i += 2;
                } else {
                    $ultimo = (int) $proximo;
                    $largura = (float) $this->resolver($w[$i + 2] ?? 0);
                    for ($c = $primeiro; $c <= $ultimo && $c - $primeiro < 65536; $c++) {
                        $fonte['larguras'][$c] = $largura;
                    }
                    $i += 3;
                }
            }
        } else {
            $primeiro = (int) $this->resolver($dict['FirstChar'] ?? 0);
            foreach (array_values((array) $this->resolver($dict['Widths'] ?? [])) as $k => $largura) {
                $fonte['larguras'][$primeiro + $k] = (float) $this->resolver($largura);
            }
            $codificacao = $this->resolver($dict['Encoding'] ?? null);
            if (is_string($codificacao)) {
                $fonte['codificacao'] = $codificacao === '/MacRomanEncoding' ? 'MacRoman' : 'WinAnsi';
            } elseif (is_array($codificacao)) {
                $codificacao = $this->dicionario($codificacao);
                $fonte['codificacao'] = ($codificacao['BaseEncoding'] ?? null) === '/MacRomanEncoding' ? 'MacRoman' : 'WinAnsi';
                $codigo = 0;
                foreach ((array) $this->resolver($codificacao['Differences'] ?? []) as $item) {
                    $item = $this->resolver($item);
                    if (is_int($item) || is_float($item)) {
                        $codigo = (int) $item;
                    } elseif (is_string($item)) {
                        $fonte['diferencas'][$codigo++] = ltrim($item, '/');
                    }
                }
            }
        }

        return $this->cacheFontes[$chave] = $fonte;
    }

    /** @param  array<string, mixed>  $fonte */
    private function lerCmap(string $cmap, array &$fonte): void
    {
        if (preg_match_all('/begincodespacerange(.*?)endcodespacerange/s', $cmap, $blocos)) {
            foreach ($blocos[1] as $bloco) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $bloco, $faixas, PREG_SET_ORDER);
                foreach ($faixas as $faixa) {
                    $fonte['faixas'][] = [strlen($faixa[1]) / 2, hexdec($faixa[1]), hexdec($faixa[2])];
                }
            }
        }
        if ($fonte['faixas'] !== []) {
            $fonte['tamanhoCodigo'] = (int) max(array_column($fonte['faixas'], 0));
        }

        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocos);
        foreach ($blocos[1] as $bloco) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $bloco, $pares, PREG_SET_ORDER);
            foreach ($pares as $par) {
                $fonte['mapa'][hexdec($par[1])] = $this->utf16($par[2]);
            }
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocos);
        foreach ($blocos[1] as $bloco) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]*>|\[[^\]]*\])/', $bloco, $faixas, PREG_SET_ORDER);
            foreach ($faixas as $faixa) {
                $inicio = hexdec($faixa[1]);
                $fim = min(hexdec($faixa[2]), $inicio + 65535);
                if ($faixa[3][0] === '[') {
                    preg_match_all('/<([0-9A-Fa-f]*)>/', $faixa[3], $destinos);
                    foreach ($destinos[1] as $k => $destino) {
                        $fonte['mapa'][$inicio + $k] = $this->utf16($destino);
                    }
                } else {
                    $base = trim($faixa[3], '<>');
                    $prefixo = substr($base, 0, -4);
                    $ultimo = hexdec(substr($base, -4) ?: '0');
                    for ($c = $inicio; $c <= $fim; $c++) {
                        $fonte['mapa'][$c] = $this->utf16($prefixo.str_pad(dechex($ultimo + $c - $inicio), 4, '0', STR_PAD_LEFT));
                    }
                }
            }
        }
    }

    private function utf16(string $hex): string
    {
        if ($hex === '' || strlen($hex) % 2 !== 0) {
            return '';
        }
        $texto = @mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE');

        return is_string($texto) ? $texto : '';
    }

    /**
     * @param  array<string, mixed>|null  $fonte
     * @return array<int, array{0: int, 1: string}>
     */
    private function codigos(string $bytes, ?array $fonte): array
    {
        $codigos = [];
        $tamanho = strlen($bytes);
        for ($i = 0; $i < $tamanho;) {
            $n = $fonte['tamanhoCodigo'] ?? 1;
            if (! empty($fonte['faixas']) && count(array_unique(array_column($fonte['faixas'], 0))) > 1) {
                // Codespace de tamanho variável: menor tamanho que casar.
                foreach ([1, 2, 3, 4] as $tentativa) {
                    $valor = hexdec(bin2hex(substr($bytes, $i, $tentativa)));
                    foreach ($fonte['faixas'] as [$len, $min, $max]) {
                        if ($len === $tentativa && $valor >= $min && $valor <= $max) {
                            $n = $tentativa;
                            break 2;
                        }
                    }
                }
            }
            $pedaco = substr($bytes, $i, $n);
            $codigos[] = [(int) hexdec(bin2hex($pedaco)), $pedaco];
            $i += $n;
        }

        return $codigos;
    }

    /** @param  array<string, mixed>|null  $fonte */
    private function unicode(int $codigo, string $bytes, ?array $fonte): string
    {
        if (isset($fonte['mapa'][$codigo])) {
            return $fonte['mapa'][$codigo];
        }
        if ($fonte !== null && $fonte['composta']) {
            return '';
        }
        if (isset($fonte['diferencas'][$codigo])) {
            $caractere = NomesGlifos::paraUnicode($fonte['diferencas'][$codigo]);
            if ($caractere !== null) {
                return $caractere;
            }
        }
        $origem = ($fonte['codificacao'] ?? 'WinAnsi') === 'MacRoman' ? 'MACINTOSH' : 'Windows-1252';
        $texto = @mb_convert_encoding($bytes, 'UTF-8', $origem === 'MACINTOSH' ? 'UTF-8' : $origem);
        if ($origem === 'MACINTOSH' && function_exists('iconv')) {
            $texto = @iconv('MACINTOSH', 'UTF-8//IGNORE', $bytes);
        }

        return is_string($texto) ? $texto : '';
    }

    /** @param  array<string, mixed>|null  $fonte */
    private function largura(int $codigo, ?array $fonte): float
    {
        if ($fonte === null) {
            return 500;
        }

        return (float) ($fonte['larguras'][$codigo] ?? $fonte['larguraPadrao']);
    }
}
