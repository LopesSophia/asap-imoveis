<?php

namespace App\Services;

use App\Models\ImovelStaging;

/**
 * Fatos AUTORIZADOS para redação — montados antes da geração a partir da
 * consolidação (ConsolidacaoFatosImovelService), que já filtrou
 * permissões, lazer do condomínio e notas internas.
 *
 * A IA nunca recebe frases brutas do corretor ou das fotos: cada fato vai
 * normalizado, com
 *  - "fato": o fato confirmado, sem o trecho de localização;
 *  - "origem": cadastro, corretor, fotos ou fotos (apoio);
 *  - "escopo": imovel, condominio ou localizacao;
 *  - "ambiente": cômodo específico, só quando confirmado (senão null);
 *  - "abrangencia": um_ambiente, alguns_ambientes, todos, nao_informada
 *    (item da unidade sem cômodo/abrangência informados) ou nao_aplicavel
 *    (fato que não se refere a cômodo: área, bairro, lazer, entorno);
 *  - "abertura": se pode aparecer no primeiro parágrafo.
 *
 * Também define os fatos OBRIGATÓRIOS da abertura (script §4) e as
 * checagens usadas pelo validador e pela etapa de revisão: fato
 * obrigatório ausente da abertura, DIFERENCIAIS repetindo o restante do
 * texto e fato introduzido pela revisão.
 */
class FatosAutorizadosService
{
    public const ORIGEM_CADASTRO = 'cadastro';

    public const ORIGEM_CORRETOR = 'corretor';

    public const ORIGEM_FOTOS = 'fotos';

    public const ORIGEM_FOTOS_APOIO = 'fotos (apoio)';

    public const ABRANGENCIAS = ['um_ambiente', 'alguns_ambientes', 'todos', 'nao_informada', 'nao_aplicavel'];

    /** Campos estruturados que só situam o anúncio (não contam como repetição). */
    private const CAMPOS_CONTEXTO = ['tipo', 'finalidade', 'bairro'];

    /** Campos que podem compor "abertura_obrigatoria" (ver aberturaObrigatoria()). */
    private const CAMPOS_ABERTURA = ['tipo', 'metragem', 'estado', 'mobilia', 'finalidade', 'bairro', 'dormitorios', 'suites', 'vagas'];

    private const ROTULOS_TIPO = [
        'apartamento' => 'apartamento',
        'casa' => 'casa',
        'cobertura' => 'cobertura',
        'terreno' => 'terreno',
        'comercial' => 'imóvel comercial',
    ];

    private const PADROES_TIPO = [
        'apartamento' => '/\b(apartamento|apto)\b/iu',
        'casa' => '/\b(casa|sobrado)\b/iu',
        'cobertura' => '/\bcobertura\b/iu',
        'terreno' => '/\b(terreno|lote)\b/iu',
    ];

    /** Cômodos reconhecidos → nome canônico. */
    private const AMBIENTES = [
        '/^(quartos?|dormit[oó]rios?)$/iu' => 'dormitório',
        '/^su[ií]tes?$/iu' => 'suíte',
        '/^cozinhas?$/iu' => 'cozinha',
        '/^salas?(\s+de\s+estar)?$/iu' => 'sala',
        '/^(sacadas?|varandas?)$/iu' => 'sacada',
        '/^banheiros?$/iu' => 'banheiro',
        '/^([aá]reas?\s+de\s+servi[cç]os?|lavanderias?)$/iu' => 'área de serviço',
    ];

    private const TERMO_AMBIENTE = '(?:quartos?|dormit[oó]rios?|su[ií]tes?|cozinhas?|salas?(?:\s+de\s+estar)?|sacadas?|varandas?|banheiros?|[aá]reas?\s+de\s+servi[cç]os?|lavanderias?)';

    /** Item que fala do condomínio (além do lazer). */
    private const PADRAO_CONDOMINIO = '/\b(portaria|porteiro|seguran[cç]a|elevador(es)?|zelador|vigil[aâ]ncia|condom[ií]nio|biciclet[aá]rio|gerador|[aá]reas?\s+comu(m|ns))\b/iu';

    /** Cláusula que só repete um dado estruturado (já enviado pelo cadastro). */
    private const PADRAO_ESTRUTURADO = '/\b(semi[\s-]?mobiliad\p{L}*|mobiliad\p{L}*|sem\s+mob[ií]lia|reformad\p{L}*|\d+\s*m(²|2)\b|(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco)\s+(dormit[oó]rios?|quartos?|su[ií]tes?|banheiros?|vagas?)|loca[cç][aã]o|venda)\b/iu';

    private const PALAVRAS_VAZIAS = ['para', 'sendo', 'todos', 'todas', 'como', 'mais', 'este', 'esta', 'pelo', 'pela', 'cada', 'muito', 'tambem', 'conta', 'contam', 'possui', 'oferece', 'imovel', 'unidade', 'apartamento', 'boa', 'bom', 'entre'];

    public function __construct(private readonly ConsolidacaoFatosImovelService $consolidacao) {}

    /**
     * @param  array<string, mixed>  $fatos  resultado de ConsolidacaoFatosImovelService::consolidar
     * @return array{abertura_obrigatoria: array<int, array{campo: string, fato: string}>, fatos_autorizados: array<int, array{fato: string, origem: string[], escopo: string, ambiente: ?string, abrangencia: string, abertura: bool, campo: ?string}>}
     */
    public function montar(ImovelStaging $imovel, array $fatos): array
    {
        $obrigatorios = self::aberturaObrigatoria($imovel, $fatos);
        $autorizados = [];

        foreach ($obrigatorios as $o) {
            $escopo = $o['campo'] === 'bairro' ? 'localizacao' : 'imovel';
            $autorizados[] = $this->fato($o['fato'], [self::ORIGEM_CADASTRO], $escopo, null, 'nao_aplicavel', true, $o['campo']);
        }
        $dados = $fatos['imovel'] ?? [];
        if (is_numeric($dados['banheiros'] ?? null)) {
            $n = (int) $dados['banheiros'];
            $autorizados[] = $this->fato("{$n} ".($n === 1 ? 'banheiro' : 'banheiros').' no total (já inclui o(s) da(s) suíte(s))', [self::ORIGEM_CADASTRO], 'imovel', null, 'nao_aplicavel', false, 'banheiros');
        }
        if (($fatos['permissoes']['mencionar_andar_alto'] ?? false) && is_numeric($dados['andar'] ?? null)) {
            $autorizados[] = $this->fato("{$dados['andar']}º andar", [self::ORIGEM_CADASTRO], 'imovel', null, 'nao_aplicavel', true, 'andar');
        }
        $nome = $fatos['condominio']['nome'] ?? null;
        if (($fatos['condominio']['nome_na_abertura'] ?? false) && is_string($nome) && $nome !== '') {
            $autorizados[] = $this->fato($nome, [self::ORIGEM_CADASTRO], 'condominio', null, 'nao_aplicavel', true, 'nome_condominio');
        }

        // Diferenciais marcados (rótulos consolidados) e itens livres.
        foreach ($fatos['diferenciais'] ?? [] as $d) {
            array_push($autorizados, ...$this->classificar($d['item'], $d['fonte'] === 'corretor' ? self::ORIGEM_CORRETOR : self::ORIGEM_FOTOS, $fatos));
        }
        foreach ($fatos['diferenciais_outros'] ?? [] as $d) {
            array_push($autorizados, ...$this->classificar($d['item'], $d['fonte'] === 'corretor' ? self::ORIGEM_CORRETOR : self::ORIGEM_FOTOS, $fatos));
        }
        // Observações do corretor: cláusula a cláusula, sem notas internas
        // e sem o que só repete o cadastro.
        $observacoes = (string) ($fatos['observacoes_corretor'] ?? '');
        foreach ($this->consolidacao->clausulasSemNotaInterna([$observacoes]) as $clausula) {
            array_push($autorizados, ...$this->classificar($clausula, self::ORIGEM_CORRETOR, $fatos));
        }
        foreach ($fatos['observacoes_fotograficas_auxiliares'] ?? [] as $obs) {
            array_push($autorizados, ...$this->classificar($obs, self::ORIGEM_FOTOS_APOIO, $fatos));
        }
        foreach ($fatos['localizacao_corretor'] ?? [] as $trecho) {
            $autorizados[] = $this->fato($this->limpar($trecho), [self::ORIGEM_CORRETOR], 'localizacao', null, 'nao_aplicavel', true);
        }
        // Lazer confirmado/adicional sem cláusula própria (ex.: checkbox).
        $lazer = $fatos['lazer_condominio'] ?? [];
        foreach (array_keys($lazer['confirmados'] ?? []) as $item) {
            $autorizados[] = $this->fato($item, [($lazer['confirmados'][$item] ?? '') === 'corretor' ? self::ORIGEM_CORRETOR : self::ORIGEM_CADASTRO], 'condominio', null, 'nao_aplicavel', true);
        }
        foreach ($lazer['adicionais'] ?? [] as $item) {
            $autorizados[] = $this->fato($item, [self::ORIGEM_CORRETOR], 'condominio', null, 'nao_aplicavel', true);
        }

        return [
            'abertura_obrigatoria' => $obrigatorios,
            // "campo" = dado do cadastro de onde o fato veio (null nos demais).
            'fatos_autorizados' => $this->deduplicar($autorizados),
        ];
    }

    /**
     * Fatos obrigatórios do primeiro parágrafo (script §4): tipo, área
     * (quando vai à descrição), estado novo/reformado, mobília, finalidade,
     * bairro, dormitórios, suítes e vagas (com cobertura, se informada).
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array{campo: string, fato: string}>
     */
    public static function aberturaObrigatoria(ImovelStaging $imovel, array $fatos): array
    {
        $dados = $fatos['imovel'] ?? [];
        $comercial = $imovel->utilizacao === 'comercial' || ($imovel->utilizacao === null && $imovel->tipo_imovel === 'comercial');
        $o = [];

        if (isset(self::ROTULOS_TIPO[$imovel->tipo_imovel])) {
            $o[] = ['campo' => 'tipo', 'fato' => self::ROTULOS_TIPO[$imovel->tipo_imovel]];
        }
        if (($dados['metragem_na_descricao'] ?? false) && is_numeric($dados['metragem'] ?? null)) {
            $o[] = ['campo' => 'metragem', 'fato' => self::numero((float) $dados['metragem']).' m²'];
        }
        $estado = $dados['estado_conservacao'] ?? null;
        if ($estado === 'reformado' && ($fatos['permissoes']['mencionar_reformado'] ?? false)) {
            $o[] = ['campo' => 'estado', 'fato' => 'reformado'];
        } elseif ($estado === 'novo' && ($fatos['permissoes']['mencionar_novo'] ?? false)) {
            $o[] = ['campo' => 'estado', 'fato' => 'novo'];
        }
        $mobilia = $dados['condicao_mobilia'] ?? null;
        if (in_array($mobilia, ['mobiliado', 'semimobiliado'], true)) {
            $o[] = ['campo' => 'mobilia', 'fato' => $mobilia];
        }
        $finalidade = match ($imovel->negociacao) {
            'venda' => 'venda',
            'locacao' => 'locação',
            'venda_e_locacao' => 'venda e locação',
            default => null,
        };
        if ($finalidade !== null) {
            $o[] = ['campo' => 'finalidade', 'fato' => $finalidade];
        }
        if (trim((string) $imovel->bairro) !== '') {
            $o[] = ['campo' => 'bairro', 'fato' => trim((string) $imovel->bairro)];
        }
        if (! $comercial && is_numeric($dados['dormitorios'] ?? null) && (int) $dados['dormitorios'] > 0) {
            $n = (int) $dados['dormitorios'];
            $o[] = ['campo' => 'dormitorios', 'fato' => "{$n} ".($n === 1 ? 'dormitório' : 'dormitórios')];
        }
        if (! $comercial && is_numeric($dados['suites'] ?? null) && (int) $dados['suites'] > 0) {
            $n = (int) $dados['suites'];
            $o[] = ['campo' => 'suites', 'fato' => "{$n} ".($n === 1 ? 'suíte' : 'suítes')];
        }
        if (is_numeric($dados['vagas'] ?? null) && (int) $dados['vagas'] > 0) {
            $n = (int) $dados['vagas'];
            $cobertura = in_array($dados['vagas_cobertura'] ?? null, ['coberta', 'descoberta'], true) ? $dados['vagas_cobertura'] : null;
            $o[] = ['campo' => 'vagas', 'fato' => "{$n} ".($n === 1 ? 'vaga' : 'vagas').($cobertura !== null ? ' '.($n === 1 ? $cobertura : $cobertura.'s') : '')];
        }

        return $o;
    }

    /**
     * Fatos obrigatórios que NÃO aparecem no primeiro parágrafo.
     *
     * @param  array<int, array{campo: string, fato: string}>  $obrigatorios
     * @param  array<string, mixed>  $fatos
     * @return string[]
     */
    public static function faltantesNaAbertura(ImovelStaging $imovel, array $obrigatorios, array $fatos, string $abertura): array
    {
        $dados = $fatos['imovel'] ?? [];
        $numero = '(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco|seis)';
        $faltando = [];

        foreach ($obrigatorios as $o) {
            $presente = match ($o['campo']) {
                'tipo' => isset(self::PADROES_TIPO[$imovel->tipo_imovel]) ? (bool) preg_match(self::PADROES_TIPO[$imovel->tipo_imovel], $abertura) : true,
                'metragem' => (bool) preg_match('/(?<![\d.,])'.preg_quote(self::numero((float) $dados['metragem']), '/').'(?:,0+)?\s*(m²|m2(?![\p{L}\p{N}])|metros)/iu', $abertura),
                'estado' => $o['fato'] === 'reformado'
                    ? (bool) preg_match('/\b(reformad[oa]s?|passou\s+por\s+(uma\s+)?reforma|rec[eé]m[- ]reformad[oa])\b/iu', $abertura)
                    : (bool) preg_match('/\b(nov[oa]|nunca\s+habitad[oa])\b/iu', $abertura),
                'mobilia' => $o['fato'] === 'semimobiliado'
                    ? (bool) preg_match('/\bsemi[\s-]?mobiliad[oa]s?\b/iu', $abertura)
                    : (bool) preg_match('/(?<!semi)(?<!semi-)(?<!semi )\bmobiliad[oa]s?\b/iu', $abertura),
                'finalidade' => self::citaFinalidade($imovel->negociacao, $abertura),
                'bairro' => mb_stripos($abertura, $o['fato']) !== false,
                'dormitorios' => in_array((int) $dados['dormitorios'], ConsolidacaoFatosImovelService::numerosCitados('/\b'.$numero.'\s+(?:dormit[oó]rios?|quartos?)\b/iu', $abertura), true),
                'suites' => (int) $dados['suites'] === 1
                    ? (bool) preg_match('/\bsu[ií]te\b/iu', $abertura)
                    : in_array((int) $dados['suites'], ConsolidacaoFatosImovelService::numerosCitados('/\b'.$numero.'\s+(?:delas\s+|deles\s+)?su[ií]tes\b/iu', $abertura), true),
                'vagas' => self::citaVagas((int) $dados['vagas'], $dados['vagas_cobertura'] ?? null, $abertura),
                default => true,
            };
            if (! $presente) {
                $faltando[] = $o['fato'];
            }
        }

        return $faltando;
    }

    /**
     * Fatos (não meramente de contexto) citados em DIFERENCIAIS que já
     * aparecem na abertura ou em outra seção.
     *
     * @param  array<string, string>  $secoes
     * @param  array<int, array<string, mixed>>  $autorizados
     * @return string[]
     */
    public static function repetidosEmDiferenciais(string $abertura, array $secoes, array $autorizados): array
    {
        $diferenciais = $secoes['DIFERENCIAIS'] ?? null;
        if ($diferenciais === null) {
            return [];
        }
        $outros = [$abertura, ...array_values(array_diff_key($secoes, ['DIFERENCIAIS' => 0]))];
        $repetidos = [];
        foreach ($autorizados as $f) {
            if (in_array($f['campo'] ?? null, self::CAMPOS_CONTEXTO, true) || ! self::mencionado($f['fato'], $diferenciais)) {
                continue;
            }
            foreach ($outros as $bloco) {
                if (self::mencionado($f['fato'], $bloco)) {
                    $repetidos[] = $f['fato'];
                    break;
                }
            }
        }

        return array_values(array_unique($repetidos));
    }

    /**
     * O que a revisão acrescentou e o rascunho não tinha: fato autorizado
     * novo, número novo ou conceito novo (ValidadorDescricaoService::CONCEITOS).
     * A revisão só pode reescrever o que já estava no rascunho.
     *
     * Exceção única: fatos que o contrato EXIGE no primeiro parágrafo
     * ("abertura_obrigatoria" e o nome do condomínio relevante) — vêm do
     * cadastro e completar a abertura com eles não é acrescentar fato.
     *
     * @param  array<int, array<string, mixed>>  $autorizados
     * @return string[]
     */
    public static function fatosIntroduzidos(string $rascunho, string $revisada, array $autorizados): array
    {
        $exigidos = array_filter($autorizados, fn (array $f) => ($f['campo'] ?? null) !== null && $f['abertura'] && ($f['escopo'] !== 'imovel' || in_array($f['campo'], self::CAMPOS_ABERTURA, true)));
        $numerosExigidos = self::numeros(implode(' ', array_column($exigidos, 'fato')));
        $novos = [];
        foreach ($autorizados as $f) {
            if (in_array($f, $exigidos, true)) {
                continue;
            }
            if (self::mencionado($f['fato'], $revisada) && ! self::mencionado($f['fato'], $rascunho)) {
                $novos[] = $f['fato'];
            }
        }
        foreach (array_diff(self::numeros($revisada), self::numeros($rascunho), $numerosExigidos) as $n) {
            $novos[] = "número {$n}";
        }
        foreach (ValidadorDescricaoService::CONCEITOS as $conceito => $padrao) {
            if (preg_match($padrao, $revisada) && ! preg_match($padrao, $rascunho)) {
                $novos[] = $conceito;
            }
        }

        return array_values(array_unique($novos));
    }

    /**
     * O fato aparece no texto: todas as palavras-núcleo do fato (radicais
     * de 6 letras, sem acento) estão presentes.
     */
    public static function mencionado(string $fato, string $texto): bool
    {
        $nucleo = self::radicais($fato);
        if ($nucleo === []) {
            return false;
        }

        return array_diff($nucleo, self::radicais($texto)) === [];
    }

    /** @return string[] */
    private static function radicais(string $texto): array
    {
        $normalizado = mb_strtolower(strtr($texto, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ç' => 'c']));
        $radicais = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $normalizado) ?: [] as $palavra) {
            if (mb_strlen($palavra) < 4 || in_array($palavra, self::PALAVRAS_VAZIAS, true) || ctype_digit($palavra)) {
                continue;
            }
            $palavra = preg_replace('/(oes|aes|es|s)$/u', '', $palavra) ?? $palavra;
            $radicais[] = mb_substr($palavra, 0, 6);
        }

        return array_values(array_unique($radicais));
    }

    /** @return int[] números ≥ 2 citados (dígitos ou por extenso) */
    private static function numeros(string $texto): array
    {
        $achados = [];
        if (preg_match_all('/(?<![\p{L}\d])(\d+(?:[.,]\d+)?|dois|duas|tr[eê]s|quatro|cinco|seis|sete|oito|nove|dez)(?![\p{L}\d])/iu', $texto, $m)) {
            foreach ($m[1] as $n) {
                $valor = ConsolidacaoFatosImovelService::paraInteiro(str_replace(['.', ','], '', $n)) ?? null;
                if ($valor !== null && $valor >= 2) {
                    $achados[] = $valor;
                }
            }
        }

        return array_values(array_unique($achados));
    }

    /**
     * Uma cláusula/item → zero ou mais fatos normalizados. Descarta o que
     * já é dado estruturado, o que não tem permissão e lazer sem
     * confirmação como área comum ou da unidade.
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function classificar(string $texto, string $origem, array $fatos): array
    {
        $texto = ConsolidacaoFatosImovelService::semIdDeFoto($texto);
        // "Semi mobiliado (armários planejados e guarda-roupas)": o
        // parêntese é um fato próprio; o resto, dado estruturado.
        $partes = [];
        $texto = (string) preg_replace_callback('/\(([^)]*)\)/u', function (array $m) use (&$partes) {
            $partes[] = $m[1];

            return ' ';
        }, $texto);
        $partes[] = $texto;

        $resultado = [];
        foreach ($partes as $parte) {
            $parte = $this->limpar($parte);
            if ($parte === '' || ($origem !== self::ORIGEM_FOTOS_APOIO && preg_match(self::PADRAO_ESTRUTURADO, $parte) && mb_strlen((string) preg_replace(self::PADRAO_ESTRUTURADO, '', $parte)) < 4)) {
                continue;
            }
            $fato = $this->fatoDeTexto($parte, $origem, $fatos);
            if ($fato !== null) {
                $resultado[] = $fato;
            }
        }

        return $resultado;
    }

    /**
     * @param  array<string, mixed>  $fatos
     * @return array<string, mixed>|null
     */
    private function fatoDeTexto(string $texto, string $origem, array $fatos): ?array
    {
        $p = $fatos['permissoes'] ?? [];
        $lazer = $fatos['lazer_condominio'] ?? [];
        $restricoes = [
            'mencionar_lavabo' => '/\blavabos?\b/iu',
            'mencionar_area_servico' => '/\b[aá]rea\s+de\s+servi[cç]os?\b/iu',
            'mencionar_cozinha_equipada' => '/\b'.ConsolidacaoFatosImovelService::TERMO_EQUIPAMENTOS_COZINHA.'/iu',
            'mencionar_ar_condicionado' => '/\bar[- ]condicionado\b/iu',
            'mencionar_metro' => ConsolidacaoFatosImovelService::PADRAO_METRO,
            'mencionar_andar_alto' => '/\bandar(es)?\s+(alto|elevado)s?\b/iu',
            'mencionar_lazer_completo' => ConsolidacaoFatosImovelService::PADRAO_LAZER_COMPLETO,
            'mencionar_banheiro_alem_suites' => '/\b'.ConsolidacaoFatosImovelService::TERMO_BANHEIRO_ALEM_SUITES.'/iu',
        ];
        foreach ($restricoes as $permissao => $padrao) {
            if (! ($p[$permissao] ?? false) && preg_match($padrao, $texto)) {
                return null;
            }
        }
        if (! ($p['mencionar_material_piso'] ?? true) && preg_match('/\b(laminad|vin[ií]lic)\p{L}*/iu', $texto)) {
            return null;
        }

        // Lazer essencial: só confirmado como área comum ou informado pelo
        // corretor como da unidade.
        $escopo = null;
        foreach (ConsolidacaoFatosImovelService::PADROES_LAZER_ESSENCIAL as $item => $termo) {
            if (! preg_match('/'.$termo.'/iu', $texto)) {
                continue;
            }
            if (isset($lazer['confirmados'][$item])) {
                $escopo = 'condominio';
            } elseif (in_array($item, $lazer['privativos_corretor'] ?? [], true)) {
                $escopo = 'imovel';
            } elseif ($origem === self::ORIGEM_CORRETOR && in_array($item, $lazer['externos'] ?? [], true)) {
                $escopo = 'localizacao';
            } else {
                return null;
            }
        }
        if ($escopo === null) {
            foreach (ConsolidacaoFatosImovelService::PADROES_LAZER_ADICIONAL as $padrao) {
                if (preg_match($padrao, $texto)) {
                    $escopo = 'condominio';
                }
            }
        }
        if ($escopo === null && preg_match(self::PADRAO_CONDOMINIO, $texto)) {
            $escopo = 'condominio';
        }
        if ($escopo === null && preg_match(ConsolidacaoFatosImovelService::PADRAO_LOCALIZACAO_CORRETOR, $texto)) {
            $escopo = 'localizacao';
        }
        $escopo ??= 'imovel';

        if ($escopo !== 'imovel') {
            return $this->fato($texto, [$origem], $escopo, null, 'nao_aplicavel', $origem !== self::ORIGEM_FOTOS_APOIO);
        }

        // Cômodo e abrangência só quando o texto os informa.
        $ambiente = null;
        $abrangencia = 'nao_informada';
        $padraoLocal = '/\s*,?\s*\b(?:em\s+|n[oa]s?\s+|d[oa]s?\s+)(?<quant>tod[oa]s\s+(?:[oa]s\s+)?|alguns\s+|algumas\s+|(?:um|uma|dois|duas)\s+d[oa]s\s+)?(?<amb>'.self::TERMO_AMBIENTE.')\b/iu';
        if (preg_match($padraoLocal, $texto, $m)) {
            $ambiente = self::ambienteCanonico($m['amb']);
            $plural = (bool) preg_match('/s$/u', trim($m['amb']));
            $quant = mb_strtolower(trim($m['quant'] ?? ''));
            $abrangencia = match (true) {
                str_starts_with($quant, 'tod') => 'todos',
                $quant !== '' && ! str_starts_with($quant, 'um') => 'alguns_ambientes',
                $quant !== '' => 'um_ambiente',
                $plural => 'nao_informada',
                default => 'um_ambiente',
            };
            $sem = $this->limpar((string) preg_replace($padraoLocal, ' ', $texto, 1));
            if ($sem !== '') {
                $texto = $sem;
            }
        } elseif (preg_match('/^(?<amb>'.self::TERMO_AMBIENTE.')\b/iu', $texto, $m)) {
            // O próprio fato é o cômodo ("sacada com vista", "cozinha americana").
            $ambiente = self::ambienteCanonico($m['amb']);
            $abrangencia = 'um_ambiente';
        }

        return $this->fato($texto, [$origem], 'imovel', $ambiente, $abrangencia, $origem !== self::ORIGEM_FOTOS_APOIO);
    }

    private static function ambienteCanonico(string $termo): ?string
    {
        foreach (self::AMBIENTES as $padrao => $canonico) {
            if (preg_match($padrao, trim($termo))) {
                return $canonico;
            }
        }

        return null;
    }

    private function limpar(string $texto): string
    {
        $texto = (string) preg_replace(['/\b(sacada|varanda)\s*\/\s*(sacada|varanda)\b/iu', '/\b24\s*h(s|rs)?\b/iu', '/\bar\s+condicionado\b/iu', '/\s+/u'], ['sacada', '24 horas', 'ar-condicionado', ' '], $texto);
        $texto = trim($texto, " \t\n\r\0\x0B.;,:-—");

        return $texto === '' ? '' : mb_strtolower(mb_substr($texto, 0, 1)).mb_substr($texto, 1);
    }

    /**
     * @param  string[]  $origem
     * @return array<string, mixed>
     */
    private function fato(string $fato, array $origem, string $escopo, ?string $ambiente, string $abrangencia, bool $abertura, ?string $campo = null): array
    {
        return ['fato' => $fato, 'origem' => $origem, 'escopo' => $escopo, 'ambiente' => $ambiente, 'abrangencia' => $abrangencia, 'abertura' => $abertura, 'campo' => $campo];
    }

    /**
     * Mesmo fato vindo de várias fontes vira um só (o texto mais completo,
     * com todas as origens). Fatos do cadastro nunca são fundidos.
     *
     * @param  array<int, array<string, mixed>>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function deduplicar(array $fatos): array
    {
        $resultado = [];
        foreach ($fatos as $f) {
            if ($f['campo'] !== null) {
                $resultado[] = $f;

                continue;
            }
            $r = self::radicais($f['fato']);
            foreach ($resultado as $i => $existente) {
                if ($existente['campo'] !== null || $existente['escopo'] !== $f['escopo'] || $existente['ambiente'] !== $f['ambiente']) {
                    continue;
                }
                $re = self::radicais($existente['fato']);
                if (array_diff($r, $re) === [] || array_diff($re, $r) === []) {
                    $maior = count($r) > count($re) ? $f : $existente;
                    $maior['origem'] = array_values(array_unique([...$existente['origem'], ...$f['origem']]));
                    $maior['abertura'] = $existente['abertura'] || $f['abertura'];
                    $resultado[$i] = $maior;

                    continue 2;
                }
            }
            $resultado[] = $f;
        }

        return array_values($resultado);
    }

    private static function citaFinalidade(?string $negociacao, string $abertura): bool
    {
        $locacao = (bool) preg_match('/\b(loca[cç][aã]o|alug\p{L}*)\b/iu', $abertura);
        $venda = (bool) preg_match('/\b(venda|vend[ae]r?|comprar|compra)\b/iu', $abertura);

        return match ($negociacao) {
            'venda' => $venda,
            'locacao' => $locacao,
            'venda_e_locacao' => $venda && $locacao,
            default => true,
        };
    }

    private static function citaVagas(int $vagas, ?string $cobertura, string $abertura): bool
    {
        $numero = '(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco|seis)';
        $citadas = ConsolidacaoFatosImovelService::numerosCitados('/\b'.$numero.'\s+vagas?\b/iu', $abertura);
        $cita = $vagas === 1
            ? (preg_match('/\bvaga\b/iu', $abertura) && ! preg_match('/\b(sem|nenhuma)\s+vaga\b/iu', $abertura) && ($citadas === [] || in_array(1, $citadas, true)))
            : in_array($vagas, $citadas, true);
        if (! $cita) {
            return false;
        }

        return match ($cobertura) {
            'coberta' => (bool) preg_match('/\bcobertas?\b/iu', $abertura),
            'descoberta' => (bool) preg_match('/\bdescobertas?\b/iu', $abertura),
            default => true,
        };
    }

    private static function numero(float $valor): string
    {
        return $valor == floor($valor) ? number_format($valor, 0, ',', '.') : rtrim(rtrim(number_format($valor, 2, ',', '.'), '0'), ',');
    }
}
