<?php

namespace App\Services;

use App\Models\ImovelStaging;

/**
 * Validação PROGRAMÁTICA da descrição — nunca chama IA e nunca descarta
 * texto: a descrição gerada é sempre salva e estas regras orientam a
 * revisão manual do corretor (revisaoParaCorretor) e o finalizar().
 *
 *  - `critica` (impede CONCLUIR — lista fechada CODIGOS_QUE_IMPEDEM_CONCLUIR):
 *      descrição vazia; fora de 1.800–2.500 caracteres; área, dormitórios,
 *      suítes, banheiros ou vagas diferentes do cadastro; tipo, negociação
 *      ou bairro incorretos; comodidade concreta inventada.
 *  - `bloqueante` sem `critica`: erro objetivo destacado para o corretor
 *      (mobília, estado, pet garantido, nome de condomínio inexistente,
 *      texto quebrado), sem impedir concluir.
 *  - AVISO: entorno (vias, estações, locais, distâncias — camada
 *      "entorno"), estrutura, repetição, estilo e linguagem comercial.
 *
 * Distâncias: cada uma é comparada com o local a que pertence nos dados
 * estruturados; nomes são comparados sem acento, maiúsculas ou pontuação
 * e com abreviações usuais (Av., R., Reg., Cap.).
 * `resumo` = frase curta e segura para mostrar ao corretor.
 */
class ValidadorDescricaoService
{
    public const CODIGO_TAMANHO = 'tamanho_fora_da_faixa';

    public const CODIGO_VAZIA = 'descricao_vazia';

    public const CAMADA_FATOS = 'fatos';

    public const CAMADA_EDITORIAL = 'editorial';

    /** Dados de entorno (vias, estações, locais, distâncias): sempre aviso. */
    public const CAMADA_ENTORNO = 'entorno';

    /**
     * Únicos erros que impedem CONCLUIR o cadastro (`critica`). Nada aqui
     * descarta a descrição gerada: ela é sempre salva e o corretor corrige.
     */
    public const CODIGOS_QUE_IMPEDEM_CONCLUIR = [
        self::CODIGO_VAZIA, self::CODIGO_TAMANHO,
        'contradicao_quantidade', 'contradicao_suite', 'contradicao_vaga', 'banheiro_sem_confirmacao', 'area_divergente',
        'negociacao_divergente', 'tipo_divergente', 'bairro_divergente',
        'comodidade_sem_fonte', 'lazer_completo_sem_base', 'lazer_condominio_sem_confirmacao', 'lazer_externo_como_condominio',
        'lazer_da_unidade_sem_fonte', 'cozinha_equipada', 'contradicao_lavabo', 'contradicao_area_servico', 'termo_inferido',
    ];

    /** Frases simples para o corretor (avisos editoriais). */
    private const RESUMOS_AVISO = [
        'ordem_rotulos' => 'As seções estão fora da ordem recomendada.',
        'secao_ausente' => 'Falta uma seção recomendada (O IMÓVEL, CONDOMÍNIO ou ACEITA PET).',
        'pet_texto' => 'Na seção ACEITA PET, use "Mediante consulta ao proprietário."',
        'cta_ausente' => 'Inclua uma chamada final convidando para a visita.',
        'cta_longo' => 'A chamada final está longa.',
        'quarto' => 'No corpo do texto, prefira "dormitório" a "quarto".',
        'metragem_texto' => 'Imóvel com menos de 60 m²: a metragem pode ficar só no título.',
        'metragem_repetida' => 'A área aparece mais de uma vez.',
        'condominio_sem_relevancia' => 'Confira se o nome do condomínio deve aparecer no anúncio.',
        'frase_repetida' => 'Há uma frase repetida.',
        'pesquisa_no_texto' => 'Retire menções a avaliações ou pesquisas.',
        'indisponibilidade' => 'Retire menções a informações indisponíveis.',
        'ano_construcao_no_texto' => 'O ano de construção vai no cadastro, não na descrição.',
        'marca' => 'Retire a marca de equipamento ou móvel.',
    ];

    public const TAMANHO_MAXIMO_CTA = 180;

    /**
     * Grupos de CONCEITO (palavras diferentes, mesma ideia). Usados para o
     * aviso de repetição e por FatosAutorizadosService::fatosIntroduzidos
     * (a revisão não pode introduzir conceito novo).
     */
    public const CONCEITOS = [
        'sacada' => '/\b(sacadas?|varandas?|acesso externo|terra[cç]os?)\b/iu',
        'piso' => '/\b(pisos?|laminad[oa]s?|vin[ií]lic[oa]s?|amadeirad[oa]s?|porcelanato)\b/iu',
        'armários' => '/\b(arm[aá]rios?|planejad[oa]s?|marcenaria)\b/iu',
        'iluminação natural' => '/(ilumina[cç][aã]o natural|luz natural|bem iluminad|ambientes? iluminad|janelas amplas|amplas janelas|janel[oõ]es|claridade|luminosidade)/iu',
        'vista' => '/\b(vista|skyline)\b/iu',
        'integração cozinha/sala' => '/(cozinha americana|cozinha integrada|integrad[oa]s? (à|a) sala|conceito aberto)/iu',
        'piscina' => '/\bpiscinas?\b/iu',
        'academia' => '/\b(academia|espa[cç]o fitness|fitness)\b/iu',
        'churrasqueira' => '/\b(churrasqueiras?|espa[cç]o gourmet|[aá]rea gourmet)\b/iu',
        'salão de festas' => '/\bsal[aã]o de festas\b/iu',
        'lavanderia' => '/\blavanderia\b/iu',
        'coworking' => '/\bcoworking\b/iu',
        'fechadura eletrônica' => '/\bfechadura (eletr[oô]nica|digital|biom[eé]trica)\b/iu',
        'ar-condicionado' => '/\bar[- ]condicionado\b/iu',
    ];

    /**
     * Comodidades, equipamentos e estruturas CONCRETOS: citados fora do
     * entorno, precisam aparecer em alguma fonte (cadastro, corretor,
     * fotos, fatos autorizados). Lista curta e factual — não é lista de
     * estilo.
     */
    private const COMODIDADES = [
        'piscina' => '/\bpiscinas?\b/iu',
        'academia' => '/\b(academias?|espa[cç]o fitness|sala de (gin[aá]stica|muscula[cç][aã]o))\b/iu',
        'churrasqueira' => '/\b(churrasqueiras?|espa[cç]o gourmet|[aá]rea gourmet|(espa[cç]o|[aá]rea) (de |do )?churrasco)\b/iu',
        'salão de festas' => '/\bsal[aã]o de festas\b/iu',
        'playground' => '/\b(playground|brinquedoteca)\b/iu',
        'quadra' => '/\bquadras? (poliesportiva|esportiva|de t[eê]nis|de squash)\b/iu',
        'sauna' => '/\bsaunas?\b/iu',
        'elevador' => '/\belevador(es)?\b/iu',
        'portaria 24 horas' => '/\bportaria (24|vinte e quatro)\b/iu',
        'coworking' => '/\bcoworking\b/iu',
        'fechadura eletrônica' => '/\bfechadura (eletr[oô]nica|digital|biom[eé]trica)\b/iu',
        'banheira/hidromassagem' => '/\b(banheiras?|hidromassagem|ofur[oô])\b/iu',
        'lareira' => '/\blareiras?\b/iu',
        'sacada/varanda' => '/\b(sacadas?|varandas?|terra[cç]os?)\b/iu',
        'vista' => '/(?<!à )(?<!a )\bvista\b/iu',
        'material do piso' => '/\b(laminad[oa]s?|vin[ií]lic[oa]s?|porcelanato|taco|piso de madeira)\b/iu',
    ];

    /** Frase que fala do entorno/região: comodidade ali é da região. */
    private const PADRAO_FRASE_DE_REGIAO = '/\b(regi[aã]o|bairro|proximidades?|pr[oó]xim[oa]s?|arredores|entorno|raio|km|quil[oô]metros?|vizinhan[cç]a|perto)\b/iu';

    private const PADRAO_CONTEXTO_CONDOMINIO = '/\b(condom[ií]nio|[aá]reas?\s+comu(m|ns)|[aá]rea\s+de\s+lazer|empreendimento|edif[ií]cio|pr[eé]dio)\b/iu';

    private const PADRAO_ATRIBUI_A_UNIDADE = '/\b(privativ\p{L}*|exclusiv\p{L}*|pr[oó]pri[oa]|da unidade|do apartamento|no apartamento|na unidade|na varanda|na sacada|no terra[cç]o)\b/iu';

    /** Garantia de pet (só "mediante consulta" é permitido). */
    private const PADRAO_GARANTIA_PET = '/\b(aceita[m]?\s+(pets?|animais)|pet[\s-]?friendly|permite[m]?\s+(pets?|animais)|(pets?|animais)\s+(s[aã]o\s+)?(bem[\s-]vindos|permitidos|liberados|aceitos))\b/iu';

    /** Abreviações usuais em nomes de vias e locais (Google, corretor). */
    private const ABREVIACOES = [
        'av' => 'avenida', 'r' => 'rua', 'reg' => 'regente', 'cap' => 'capitao',
        'dr' => 'doutor', 'prof' => 'professor', 'pca' => 'praca', 'rod' => 'rodovia',
    ];

    /** Palavras sem valor de nome próprio na comparação com o entorno. */
    private const TOKENS_GENERICOS = [
        'd', 'do', 'da', 'de', 'dos', 'das', 'e', 'a', 'o', 'em', 'no', 'na',
        'estacao', 'metro', 'trem', 'cptm', 'linha',
        'shopping', 'colegio', 'escola', 'universidade', 'faculdade', 'parque', 'hospital',
        'supermercado', 'mercado', 'condominio', 'edificio', 'residencial', 'edf', 'clube',
        'bairro', 'centro', 'avenida', 'rua', 'rodovia', 'marginal',
    ];

    /** Termos de superioridade: aviso quando nenhuma fonte os sustenta. */
    private const PADRAO_SUPERIORIDADE = '/\b(alto padr[aã]o|luxo|luxuos[oa]s?|sofisticad[oa]s?|requintad[oa]s?|renomad[oa]s?|ic[oô]nic[oa]s?|prestigiad[oa]s?|exclusiv[oa]s?|um\s+dos\s+mais\s+(procurad|desejad|conhecid)\p{L}*)\b/iu';

    private const PADRAO_PESQUISA_NO_TEXTO = '/\b(avalia[cç](ão|ões)|bem\s+avaliad[oa]|nota\s+(m[eé]dia\s+)?\d|\d+([.,]\d)?\s+estrelas|segundo\s+(as\s+|os\s+)?(avalia|pesquisa|usu[aá]rio)\p{L}*|google|reviews?)\b/iu';

    /** Ausência de dado pertence ao relatório interno (script §5): aviso. */
    private const PADROES_INDISPONIBILIDADE = [
        '/n[aã]o (est[aã]o|est[aá]|se encontra[m]?|foram|foi|h[aá]) (dispon[ií]ve(l|is)|encontrad|identificad|localizad)/iu',
        '/\bindispon[ií]ve(l|is)\b/iu',
        '/consulte (nossos|um de nossos|os|o|a nossa equipe|nossa equipe)?\s*(corretor|consultor|equipe)/iu',
        '/entre em contato para (saber|obter|mais informa)/iu',
        '/\b(sem|n[aã]o h[aá]|n[aã]o dispomos de) (dados|informa[cç])/iu',
        '/\b(pesquisa|busca|levantamento)\b.{0,40}\b(n[aã]o retornou|falhou|sem resultado)/iu',
    ];

    private const PADRAO_ANO_CONSTRUCAO = '/(constru[íi]d[oa]|entregue|inaugurad[oa])\s+(em\s+)?(19|20)\d{2}|\bano\s+de\s+constru/iu';

    public function __construct(private readonly ConsolidacaoFatosImovelService $consolidacao) {}

    /**
     * @param  array<string, mixed>|null  $fatos  resultado de ConsolidacaoFatosImovelService::consolidar (recalculado se null)
     * @return array<int, array{codigo: string, mensagem: string, resumo: string, critica: bool, bloqueante: bool, camada: string}>
     */
    public function validar(ImovelStaging $imovel, string $descricao, ?array $fatos = null): array
    {
        $texto = str_replace(["\r\n", "\r"], "\n", trim($descricao));
        if ($texto === '') {
            return [$this->bloqueio(self::CODIGO_VAZIA, 'a descrição está vazia', 'A descrição gerada veio vazia.')];
        }

        $fatos ??= $this->consolidacao->consolidar($imovel);
        $estrutura = $this->estruturar($texto);

        return [
            ...$this->bloqueiosFactuais($imovel, $texto, $estrutura, $fatos),
            ...$this->validarTamanho($texto),
            ...$this->avisosEditoriais($imovel, $texto, $estrutura, $fatos),
        ];
    }

    // =====================================================================
    // Tamanho
    // =====================================================================

    /** Contagem oficial: mb_strlen(trim($descricao)) — espaços, quebras e títulos contam. */
    public static function tamanhoDescricao(string $descricao): int
    {
        return mb_strlen(trim($descricao));
    }

    /**
     * minimo/maximo = faixa ACEITA pelo sistema; recomendado_* = faixa
     * pedida à IA; alvo = valor aproximado de referência.
     *
     * @return array{minimo: int, maximo: int, alvo: int, recomendado_minimo: int, recomendado_maximo: int}
     */
    public static function faixaTamanho(): array
    {
        $faixa = ConsolidacaoFatosImovelService::parametrosScript()['descricao_caracteres'];

        return [
            'minimo' => (int) $faixa['minimo'],
            'maximo' => (int) $faixa['maximo'],
            'alvo' => (int) $faixa['alvo'],
            'recomendado_minimo' => (int) ($faixa['recomendado_minimo'] ?? $faixa['minimo']),
            'recomendado_maximo' => (int) ($faixa['recomendado_maximo'] ?? $faixa['maximo']),
        ];
    }

    public static function milhar(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** @return array<int, array<string, mixed>> */
    private function validarTamanho(string $descricao): array
    {
        $tamanho = self::tamanhoDescricao($descricao);
        $faixa = self::faixaTamanho();

        if ($tamanho >= $faixa['minimo'] && $tamanho <= $faixa['maximo']) {
            return [];
        }

        $recomendado = self::milhar($faixa['recomendado_minimo']).' a '.self::milhar($faixa['recomendado_maximo']);
        if ($tamanho > $faixa['maximo']) {
            return [$this->bloqueio(
                self::CODIGO_TAMANHO,
                "a descrição tem {$tamanho} caracteres, acima do máximo de ".self::milhar($faixa['maximo'])." — reduza para {$recomendado} caracteres cortando o que tem menos valor comercial",
                'A descrição ultrapassou '.self::milhar($faixa['maximo']).' caracteres.'
            )];
        }

        return [$this->bloqueio(
            self::CODIGO_TAMANHO,
            "a descrição tem {$tamanho} caracteres, abaixo do mínimo de ".self::milhar($faixa['minimo'])." — desenvolva os fatos já citados até {$recomendado} caracteres, sem acrescentar fato novo",
            'A descrição ficou abaixo de '.self::milhar($faixa['minimo']).' caracteres.'
        )];
    }

    // =====================================================================
    // Bloqueios factuais
    // =====================================================================

    /**
     * @param  array{abertura: string, secoes: array<string, string>, cta: ?string, texto_solto: string[]}  $estrutura
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function bloqueiosFactuais(ImovelStaging $imovel, string $texto, array $estrutura, array $fatos): array
    {
        $fontes = $this->corpusFontes($imovel, $fatos);

        return [
            ...$this->validarTextoQuebrado($texto),
            ...$this->validarQuantidades($fatos, $texto),
            ...$this->validarArea($imovel, $texto),
            ...$this->validarNegociacaoTipoBairro($imovel, $fatos, $texto, $estrutura),
            ...$this->validarCondicao($imovel, $fatos, $texto),
            ...$this->validarComodidades($fatos, $texto, $estrutura, $fontes),
            ...$this->validarNomes($imovel, $fatos, $texto),
            ...$this->validarDistancias($fatos, $texto),
            ...$this->validarPet($texto, $estrutura),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function validarTextoQuebrado(string $texto): array
    {
        $resumo = 'A descrição gerada veio incompleta ou com trechos técnicos.';

        if (preg_match('/\[[^\]]*\]|[{}]|\blorem ipsum\b|\b(TODO|XXX|PREENCHER|INSERIR)\b/u', $texto)
            || preg_match('/\b[a-z]+_[a-z]+(_[a-z]+)*\b/u', $texto)
            || preg_match(ConsolidacaoFatosImovelService::PADRAO_ID_FOTO, $texto)) {
            return [$this->bloqueio('texto_quebrado', 'o texto contém marcação, identificador técnico ou espaço reservado', $resumo)];
        }

        if (! preg_match('/\b(im[oó]vel|apartamento|casa|cobertura|sala|terreno|dormit[oó]rios?|quartos?|su[ií]tes?|vagas?|condom[ií]nio|loca[cç][aã]o|venda|m²)\b/iu', $texto)) {
            return [$this->bloqueio('nao_e_anuncio', 'o texto não descreve um imóvel', 'O texto gerado não parece um anúncio imobiliário.')];
        }

        if (preg_match('/[,;:(\-–—]\s*$/u', $texto)
            || preg_match('/\b(e|de|do|da|com|para|que|em|no|na|ao|os|as|um|uma)\s*$/iu', $texto)
            || preg_match('/\b(\p{L}{3,})(\s+\1\b){2,}/iu', $texto)) {
            return [$this->bloqueio('texto_quebrado', 'o texto termina cortado ou tem palavras repetidas em sequência', $resumo)];
        }

        return [];
    }

    /**
     * Dormitórios, suítes, banheiros e vagas citados em número têm de ser
     * os do cadastro. "um/uma" são ignorados (costumam ser artigo: "um
     * dormitório com sacada"), exceto em "sendo uma suíte".
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function validarQuantidades(array $fatos, string $texto): array
    {
        $v = [];
        $dados = $fatos['imovel'] ?? [];
        $num = '(\d+|dois|duas|tr[eê]s|quatro|cinco|seis)';
        $grupos = [
            'dormitórios' => ['/\b'.$num.'\s+(dormit[oó]rios?|quartos?)\b/iu', $dados['dormitorios'] ?? null, 'A quantidade de dormitórios está diferente do cadastro.'],
            'suítes' => ['/\b(?:'.$num.'\s+su[ií]tes?|sendo\s+(uma|um)\s+su[ií]te)\b/iu', $dados['suites'] ?? null, 'A quantidade de suítes está diferente do cadastro.'],
            'banheiros' => ['/\b'.$num.'\s+banheiros?\b/iu', $dados['banheiros'] ?? null, 'A quantidade de banheiros está diferente do cadastro.'],
            'vagas' => ['/\b'.$num.'\s+vagas?\b/iu', $dados['vagas'] ?? null, 'A quantidade de vagas está diferente do cadastro.'],
        ];
        foreach ($grupos as $nome => [$padrao, $estruturado, $resumo]) {
            if (! is_numeric($estruturado) || ! preg_match_all($padrao, $texto, $m, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($m as $achado) {
                $numero = ($achado[1] ?? '') !== '' ? $achado[1] : '1';
                $citado = ConsolidacaoFatosImovelService::paraInteiro($numero);
                if ($citado !== null && $citado !== (int) $estruturado) {
                    $v[] = $this->bloqueio('contradicao_quantidade', "quantidade de {$nome} no texto ({$citado}) diverge do cadastro ({$estruturado})", $resumo);
                    break;
                }
            }
        }

        if (($dados['suites'] ?? null) === 0 && preg_match('/\bsu[ií]tes?\b/iu', $texto)) {
            $v[] = $this->bloqueio('contradicao_suite', 'o texto menciona suíte, mas o cadastro informa nenhuma suíte', 'A descrição citou suíte, mas o cadastro não tem suíte.');
        }

        $vagas = $dados['vagas'] ?? null;
        if ($vagas === 0) {
            foreach ($this->frases($texto) as $frase) {
                if (preg_match('/\b(vagas?|garagem)\b/iu', $frase) && ! preg_match('/\b(n[aã]o|sem|nenhuma)\b/iu', $frase)) {
                    $v[] = $this->bloqueio('contradicao_vaga', 'o texto sugere vaga/garagem, mas o cadastro informa zero vagas', 'A descrição citou vaga, mas o cadastro não tem vaga.');
                    break;
                }
            }
        } elseif (is_numeric($vagas) && $vagas > 0 && preg_match('/\b(sem vagas?|n[aã]o (possui|tem|h[aá]|conta com|disp[oõ]e de) vagas?|nenhuma vaga)\b/iu', $texto)) {
            $v[] = $this->bloqueio('contradicao_vaga', 'o texto diz que não há vaga, mas o cadastro informa vaga', 'A quantidade de vagas está diferente do cadastro.');
        }

        // Banheiro além da(s) suíte(s): "banheiros" é o TOTAL do imóvel.
        $permissoes = $fatos['permissoes'] ?? [];
        // "2 banheiros" sem total cadastrado, ou diferente dele, também é
        // banheiro presumido (suíte + banheiro somados).
        $banheiros = is_numeric($dados['banheiros'] ?? null) ? (int) $dados['banheiros'] : null;
        $presumido = null;
        if (preg_match('/\b'.ConsolidacaoFatosImovelService::TERMO_BANHEIRO_ALEM_SUITES.'/iu', $texto, $achado)
            && ! ($permissoes['mencionar_banheiro_alem_suites'] ?? false)) {
            $presumido = $achado[0];
        } elseif (preg_match('/\b(dois|duas|tr[eê]s|[2-9])\s+banheiros\b/iu', $texto, $achado)
            && ($banheiros === null || ConsolidacaoFatosImovelService::numerosCitados('/\b(dois|duas|tr[eê]s|[2-9])\s+banheiros\b/iu', $achado[0]) !== [$banheiros])) {
            $presumido = $achado[0];
        }
        if ($presumido !== null) {
            $v[] = $this->bloqueio('banheiro_sem_confirmacao', "\"{$presumido}\" sem confirmação — o total de banheiros do cadastro (".($banheiros ?? 'não informado').') já inclui o das suítes', 'A quantidade de banheiros está diferente do cadastro.');
        }

        return $v;
    }

    /** @return array<int, array<string, mixed>> */
    private function validarArea(ImovelStaging $imovel, string $texto): array
    {
        $areas = array_filter([$imovel->metragem, $imovel->area_total], fn ($a) => is_numeric($a));
        if ($areas === [] || ! preg_match_all('/(\d{1,4}(?:[.,]\d+)?)\s*(?:m²|m2(?![\p{L}\p{N}])|metros\s+quadrados)/iu', $texto, $m)) {
            return [];
        }
        foreach ($m[1] as $numero) {
            $valor = (float) str_replace(',', '.', $numero);
            $confere = array_filter($areas, fn ($a) => abs((float) $a - $valor) < 0.6);
            if ($confere === []) {
                return [$this->bloqueio('area_divergente', "área no texto ({$numero} m²) diverge do cadastro", 'A área informada está diferente do cadastro.')];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $fatos
     * @param  array{abertura: string}  $estrutura
     * @return array<int, array<string, mixed>>
     */
    private function validarNegociacaoTipoBairro(ImovelStaging $imovel, array $fatos, string $texto, array $estrutura): array
    {
        $v = [];

        if ($imovel->negociacao === 'locacao' && preg_match('/\b(à|a|para)\s+venda\b|\bvende-se\b|\bdispon[ií]vel\s+para\s+compra\b/iu', $texto)) {
            $v[] = $this->bloqueio('negociacao_divergente', 'o texto oferece o imóvel para venda, mas a negociação cadastrada é locação', 'A descrição indicou venda, mas o imóvel é para locação.');
        } elseif ($imovel->negociacao === 'venda' && preg_match('/\b(para|à)\s+(loca[cç][aã]o|alugar)\b|\baluga-se\b/iu', $texto)) {
            $v[] = $this->bloqueio('negociacao_divergente', 'o texto oferece o imóvel para locação, mas a negociação cadastrada é venda', 'A descrição indicou locação, mas o imóvel é para venda.');
        }

        // Tipo: o primeiro substantivo de tipo na abertura não pode ser de
        // outra família. Imóvel comercial aceita várias denominações.
        $familias = [
            'apartamento' => ['apartamento', 'cobertura', 'studio', 'flat', 'duplex', 'unidade'],
            'cobertura' => ['apartamento', 'cobertura', 'duplex', 'unidade'],
            'casa' => ['casa', 'sobrado', 'residência', 'residencia'],
            'terreno' => ['terreno', 'lote', 'área', 'area'],
        ];
        $abertura = $estrutura['abertura'] !== '' ? $estrutura['abertura'] : $texto;
        if (isset($familias[$imovel->tipo_imovel])
            && preg_match('/\b(apartamento|cobertura|studio|flat|casa|sobrado|terreno|lote|galp[aã]o|loja|sala comercial|conjunto comercial)\b/iu', $abertura, $m)
            && ! in_array(mb_strtolower($m[1]), $familias[$imovel->tipo_imovel], true)) {
            $v[] = $this->bloqueio('tipo_divergente', "o texto apresenta o imóvel como \"{$m[1]}\", mas o tipo cadastrado é {$imovel->tipo_imovel}", 'O tipo de imóvel está diferente do cadastro.');
        }

        // Bairro: "bairro X" ou "locação/venda no X" precisam corresponder
        // ao bairro, à cidade, ao condomínio ou a um local dos dados.
        $bairro = trim((string) $imovel->bairro);
        if ($bairro !== '') {
            $conhecidos = array_filter([
                $bairro,
                (string) $imovel->cidade,
                (string) ($fatos['condominio']['nome'] ?? ''),
                (string) ($fatos['corpus_corretor'] ?? ''),
                ...$this->nomesEntorno($fatos),
            ]);
            $nome = '((?:\p{Lu}\p{L}{0,3}\.|\p{Lu}[\p{L}\'’-]*)(?:\h+(?:d[aeo]s?\h+)?(?:\p{Lu}\p{L}{0,3}\.|\p{Lu}[\p{L}\'’-]*))*)';
            if (preg_match_all('/(?:\b[Bb]airro\h+(?:d[aeo]s?\h+)?|\b(?:loca[cç][aã]o|venda)\h+(?:n[oa]s?|em)\h+)'.$nome.'/u', $texto, $m)) {
                foreach ($m[1] as $candidato) {
                    if (! $this->nomeConhecido($candidato, $conhecidos)) {
                        $v[] = $this->bloqueio('bairro_divergente', "bairro citado (\"{$candidato}\") diferente do cadastro ({$bairro})", 'O bairro está diferente do cadastro.');
                        break;
                    }
                }
            }
        }

        return $v;
    }

    /**
     * Garantias sobre o estado do imóvel e a mobília só com confirmação.
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function validarCondicao(ImovelStaging $imovel, array $fatos, string $texto): array
    {
        $v = [];
        $permissoes = $fatos['permissoes'] ?? [];
        $dados = $fatos['imovel'] ?? [];
        $resumoEstado = 'A descrição afirmou uma condição do imóvel que não está confirmada.';

        if (! ($permissoes['mencionar_novo'] ?? false)
            && preg_match('/\b(im[oó]vel|apartamento|unidade|casa|cobertura|sala|conjunto)\s+(nov[oa]|novinh[oa])\b|\bnunca habitad|\bestado de nov[oa]\b|\bnov[oa] em folha\b|\bprimeira (loca[cç][aã]o|ocupa[cç][aã]o)\b/iu', $texto)) {
            $v[] = $this->bloqueio('estado_novo', '"novo"/"primeira locação" sem o estado de conservação novo no cadastro', $resumoEstado);
        }
        if (! ($permissoes['mencionar_reformado'] ?? false) && preg_match('/\b(reformad[oa]s?|rec[eé]m[- ]reformad[oa]s?|reforma recente|passou por reforma)\b/iu', $texto)) {
            $v[] = $this->bloqueio('estado_reformado', '"reformado" sem a reforma confirmada no cadastro', $resumoEstado);
        }
        if (! ($permissoes['mencionar_a_reformar'] ?? false) && preg_match('/\b(a reformar|precisa(ndo)? de reforma|necessita de reforma)\b/iu', $texto)) {
            $v[] = $this->bloqueio('estado_a_reformar', '"a reformar" sem confirmação no cadastro', $resumoEstado);
        }
        $corpus = (string) ($fatos['corpus_corretor'] ?? '');
        $estadoIncompativel = ($permissoes['mencionar_a_reformar'] ?? false)
            || preg_match('/\b(a\s+reformar|precisa(ndo)?\s+de\s+reforma|em\s+obras?|em\s+reforma|em\s+constru[cç][aã]o|na\s+planta)\b/iu', $corpus);
        if ($estadoIncompativel && preg_match('/\bpronto\s+para\s+(morar|mudar|habitar|receber)\b/iu', $texto)) {
            $v[] = $this->bloqueio('promessa_pronto_para_morar', '"pronto para morar" contradiz o estado do imóvel (a reformar ou em obras)', $resumoEstado);
        }

        // Mobília: mobiliado, semimobiliado e sem mobília são distintos.
        $condicao = array_key_exists('condicao_mobilia', $dados) ? $dados['condicao_mobilia'] : ConsolidacaoFatosImovelService::condicaoMobiliaDe($imovel);
        $resumoMobilia = 'A descrição informou uma condição de mobília diferente do cadastro.';
        $semNegacao = (string) preg_replace('/\bn[aã]o\s+(é\s+|est[aá]\s+)?(semi[\s-]?)?mobiliad[oa]s?\b/iu', ' ', $texto);
        if ($condicao !== 'mobiliado' && preg_match(ConsolidacaoFatosImovelService::PADRAO_MOBILIADO_ISOLADO, $semNegacao)) {
            $v[] = $this->bloqueio('contradicao_mobiliado', $condicao === 'semimobiliado'
                ? 'o texto chama de "mobiliado" um imóvel semimobiliado — use "semimobiliado"'
                : 'o texto apresenta o imóvel como mobiliado sem confirmação (armários planejados não tornam o imóvel mobiliado)', $resumoMobilia);
        }
        if ($condicao !== 'semimobiliado' && preg_match(ConsolidacaoFatosImovelService::PADRAO_SEMIMOBILIADO, $semNegacao)) {
            $v[] = $this->bloqueio('contradicao_semimobiliado', 'o texto apresenta o imóvel como semimobiliado sem essa condição no cadastro', $resumoMobilia);
        }
        if ($condicao === 'mobiliado' && preg_match('/\b(im[oó]vel|unidade|apartamento)\s+(vazi[oa]|desocupad[oa]|sem m[oó]veis)\b|\bn[aã]o\s+(é\s+)?mobiliad/iu', $texto)) {
            $v[] = $this->bloqueio('contradicao_mobiliado', 'o texto apresenta o imóvel como vazio, mas o cadastro informa mobiliado', $resumoMobilia);
        }

        return $v;
    }

    /**
     * Comodidade, equipamento ou estrutura afirmados sem nenhuma fonte, ou
     * atribuídos ao lugar errado (item externo como do condomínio, item do
     * condomínio como da unidade). Frases do entorno ficam de fora.
     *
     * @param  array{secoes: array<string, string>}  $estrutura
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function validarComodidades(array $fatos, string $texto, array $estrutura, string $fontes): array
    {
        $v = [];
        $permissoes = $fatos['permissoes'] ?? [];
        $lazer = is_array($fatos['lazer_condominio'] ?? null) ? $fatos['lazer_condominio'] : [];
        $resumo = 'A descrição informou uma comodidade não confirmada.';

        $frasesDoImovel = $this->frasesForaDoEntorno($texto, $estrutura, $fatos);
        $textoDoImovel = implode("\n", $frasesDoImovel);

        // Permissões calculadas na consolidação.
        $porPermissao = [
            'mencionar_cozinha_equipada' => ['/\b'.ConsolidacaoFatosImovelService::TERMO_EQUIPAMENTOS_COZINHA.'|\b(apartamento|im[oó]vel|unidade|casa)\s+(totalmente\s+|completamente\s+)?equipad[oa]\b/iu', 'cozinha_equipada', '"cozinha equipada" ou eletrodomésticos sem confirmação do corretor (armários não são cozinha equipada)'],
            'mencionar_lavabo' => ['/\blavabos?\b/iu', 'contradicao_lavabo', 'lavabo sem confirmação'],
            'mencionar_area_servico' => ['/\b[aá]rea\s+de\s+servi[cç]os?\b/iu', 'contradicao_area_servico', 'área de serviço sem confirmação ("serviços" do condomínio não é área de serviço)'],
            'mencionar_ar_condicionado' => ['/\bar[- ]condicionado\b/iu', 'termo_inferido', 'ar-condicionado sem confirmação'],
        ];
        foreach ($porPermissao as $permissao => [$padrao, $codigo, $mensagem]) {
            if (! ($permissoes[$permissao] ?? false) && preg_match($padrao, $textoDoImovel)) {
                $v[] = $this->bloqueio($codigo, $mensagem, $resumo);
            }
        }
        $temLaminado = (bool) preg_match('/\blaminad[oa]s?\b/iu', $textoDoImovel);
        $temVinilico = (bool) preg_match('/\bvin[ií]lic[oa]s?\b/iu', $textoDoImovel);
        if (($temLaminado && $temVinilico) || (! ($permissoes['mencionar_material_piso'] ?? true) && ($temLaminado || $temVinilico))) {
            $v[] = $this->bloqueio('contradicao_piso', 'material do piso contraditório ou em conflito nos dados', 'A descrição informou um material de piso contraditório.');
        }

        if (preg_match(ConsolidacaoFatosImovelService::PADRAO_LAZER_COMPLETO, $texto) && ! ($permissoes['mencionar_lazer_completo'] ?? false)) {
            $faltando = array_values(array_diff(ConsolidacaoFatosImovelService::LAZER_ESSENCIAL, array_keys((array) ($lazer['confirmados'] ?? []))));
            $v[] = $this->bloqueio('lazer_completo_sem_base', '"lazer completo" exige piscina, academia e churrasqueira confirmadas no condomínio'.($faltando !== [] ? ' (sem confirmação: '.implode(', ', $faltando).')' : ''), $resumo);
        }

        // Itens essenciais de lazer: fonte = com_fonte/confirmados/externos/privativos.
        $essenciaisComFonte = array_unique([
            ...array_keys((array) ($lazer['confirmados'] ?? [])),
            ...(array) ($lazer['com_fonte'] ?? []),
            ...(array) ($lazer['externos'] ?? []),
            ...(array) ($lazer['privativos'] ?? []),
            ...(array) ($lazer['privativos_corretor'] ?? []),
        ]);

        foreach (self::COMODIDADES as $nome => $padrao) {
            if (! preg_match($padrao, $textoDoImovel)) {
                continue;
            }
            $essencial = in_array($nome, ConsolidacaoFatosImovelService::LAZER_ESSENCIAL, true) && $lazer !== [];
            if ($essencial ? in_array($nome, $essenciaisComFonte, true) : preg_match($padrao, $fontes)) {
                continue;
            }
            $v[] = $essencial
                ? $this->bloqueio('lazer_condominio_sem_confirmacao', "{$nome} citada sem nenhuma confirmação (nem do corretor, nem das fotos)", $resumo)
                : $this->bloqueio('comodidade_sem_fonte', "{$nome} citado sem nenhuma fonte (cadastro, corretor ou fotos)", $resumo);
        }

        // Lugar errado: item externo/da unidade como do condomínio (seção
        // CONDOMÍNIO inteira ou frase que fala do condomínio).
        $frasesCondominio = [
            ...$this->frases((string) ($estrutura['secoes']['CONDOMÍNIO'] ?? '')),
            ...array_filter($frasesDoImovel, fn (string $f) => (bool) preg_match(self::PADRAO_CONTEXTO_CONDOMINIO, $f)),
        ];
        foreach ($frasesCondominio as $frase) {
            foreach (ConsolidacaoFatosImovelService::PADROES_LAZER_ESSENCIAL as $item => $termo) {
                if (! isset($lazer['confirmados'][$item]) && preg_match('/'.$termo.'/iu', $frase)
                    && (in_array($item, (array) ($lazer['externos'] ?? []), true) || in_array($item, (array) ($lazer['privativos'] ?? []), true))) {
                    $v[] = $this->bloqueio('lazer_externo_como_condominio', "{$item} apresentada como do condomínio, mas a informada é externa ou da própria unidade", $resumo);
                }
            }
        }

        // Lugar errado: item do condomínio/das fotos como da unidade. A
        // foto não comprova que a churrasqueira é da unidade; só o corretor.
        $textoUnidade = implode("\n", array_filter([
            $estrutura['abertura'] ?? '',
            $estrutura['secoes']['O IMÓVEL'] ?? null,
            $estrutura['secoes']['DIFERENCIAIS'] ?? null,
        ]));
        foreach ($this->frases($textoUnidade) as $frase) {
            if (preg_match(self::PADRAO_CONTEXTO_CONDOMINIO, $frase)) {
                continue;
            }
            $atribuiAUnidade = (bool) preg_match('/\b(varandas?|sacadas?|terra[cç]os?)\b/iu', $frase) || (bool) preg_match(self::PADRAO_ATRIBUI_A_UNIDADE, $frase);
            foreach (ConsolidacaoFatosImovelService::PADROES_LAZER_ESSENCIAL as $item => $termo) {
                $doCondominio = isset($lazer['confirmados'][$item]) && ! $atribuiAUnidade;
                if (preg_match('/'.$termo.'/iu', $frase) && ! $doCondominio && ! in_array($item, (array) ($lazer['privativos_corretor'] ?? []), true)) {
                    $v[] = $this->bloqueio('lazer_da_unidade_sem_fonte', "{$item} apresentada como da unidade sem o corretor informar", $resumo);
                    break 2;
                }
            }
        }

        return array_values(array_unique($v, SORT_REGULAR));
    }

    /**
     * Nomes próprios de condomínio, estação e estabelecimentos têm de
     * existir nos dados estruturados (entorno, cadastro, corretor). A
     * palavra genérica "Metrô"/"Estação" nunca é tratada como nome.
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function validarNomes(ImovelStaging $imovel, array $fatos, string $texto): array
    {
        $v = [];
        $corpus = (string) ($fatos['corpus_corretor'] ?? '');
        $localizacaoCorretor = implode(' | ', (array) ($fatos['localizacao_corretor'] ?? []));
        $nome = '((?:\p{Lu}\p{L}{0,3}\.|\p{Lu}[\p{L}\'’-]*)(?:\h+(?:d[aeo]s?\h+)?(?:\p{Lu}\p{L}{0,3}\.|\p{Lu}[\p{L}\'’-]*))*)';

        // Estação: "Metrô Tatuapé", "Estação Tatuapé", "estação Tatuapé do
        // Metrô", "estação de metrô Tatuapé".
        $metro = $fatos['entorno']['vias_acesso']['estacao_metro']['nome'] ?? null;
        $estacoesConhecidas = array_filter([is_string($metro) ? $metro : null, $corpus, $localizacaoCorretor]);

        // Metrô/estação sem nenhuma fonte (nem entorno, nem corretor).
        // Nomes próprios do entorno ("Shopping Metrô Tatuapé") saem antes.
        $semNomesEntorno = str_ireplace($this->nomesEntorno($fatos) ?: [''], ' ', $texto);
        if (! ($fatos['permissoes']['mencionar_metro'] ?? is_string($metro)) && preg_match('/\b(metr[oô]|esta[cç][aã]o|cptm)\b/iu', $semNomesEntorno)) {
            $v[] = $this->aviso('localizacao_inventada', 'metrô/estação citados sem confirmação do corretor nem dado de entorno', 'Confira a menção ao metrô: ela não consta na pesquisa de entorno.', self::CAMADA_ENTORNO);
        }
        if (preg_match_all('/(?:[Ee]sta[cç][aã]o|ESTAÇÃO|[Mm]etr[oô]|METRÔ)(?:\h+(?:d[eo]\h+)?(?:[Mm]etr[oô]|[Tt]rem|CPTM))?\h+(?:d[aeo]\h+)?'.$nome.'/u', $semNomesEntorno, $m)) {
            foreach ($m[1] as $candidato) {
                if (! $this->nomeConhecido($candidato, $estacoesConhecidas, ate: 'linha')) {
                    $v[] = $this->aviso('localizacao_inventada', "estação \"{$candidato}\" não consta na pesquisa de entorno nem nos dados do corretor", "Confira o nome da estação {$candidato}.", self::CAMADA_ENTORNO);
                    break;
                }
            }
        }

        // Estabelecimentos e vias com nome próprio (o logradouro do imóvel
        // e as vias da pesquisa de entorno são conhecidos).
        $locaisConhecidos = array_filter([...$this->nomesEntorno($fatos), $corpus, $localizacaoCorretor, (string) $imovel->logradouro]);
        if (preg_match_all('/\b(?:Shopping|Col[eé]gio|Escola|Universidade|Faculdade|Hospital|Supermercado|Parque|Avenida|Av\.|Rodovia|Marginal)\h+(?:d[aeo]s?\h+)?'.$nome.'/u', $texto, $m)) {
            foreach ($m[1] as $i => $candidato) {
                if (! $this->nomeConhecido($candidato, $locaisConhecidos) && ! $this->nomeConhecido($m[0][$i], [(string) $imovel->bairro])) {
                    $local = rtrim(trim($m[0][$i]), '.');
                    $resumoLocal = preg_match('/^(Avenida|Av\.|Rodovia|Marginal)\b/u', $local) ? "Confira o nome da via {$local}." : "Confira o nome do local {$local}.";
                    $v[] = $this->aviso('local_inexistente', "\"{$local}\" não consta na pesquisa de entorno nem nos dados do corretor", $resumoLocal, self::CAMADA_ENTORNO);
                    break;
                }
            }
        }

        // Condomínio/edifício com nome próprio.
        $condominio = (string) ($fatos['condominio']['nome'] ?? '');
        if (preg_match_all('/\b(?:Condom[ií]nio|Edif[ií]cio|Residencial|Edf\.)\h+'.$nome.'/u', $texto, $m)) {
            foreach ($m[1] as $i => $candidato) {
                if (! $this->nomeConhecido($candidato, array_filter([$condominio, $corpus]))) {
                    $v[] = $this->bloqueio('condominio_inexistente', "nome de condomínio \"{$m[0][$i]}\" não consta no cadastro", 'A descrição citou um nome de condomínio que não consta no cadastro.');
                    break;
                }
            }
        }

        return $v;
    }

    /**
     * Cada distância é comparada com o LOCAL a que pertence (dados
     * estruturados do entorno): o nome mais próximo antes dela na frase (ou
     * logo depois). Local claramente identificado com valor diferente →
     * aviso específico ("Confira a distância informada para o Shopping X").
     * Sem associação segura → aviso genérico. Nunca bloqueia: dado de
     * entorno é revisado pelo corretor.
     *
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function validarDistancias(array $fatos, string $texto): array
    {
        $corpus = (string) ($fatos['corpus_corretor'] ?? '').' | '.implode(' | ', (array) ($fatos['localizacao_corretor'] ?? []));
        $itens = $this->itensComDistancia($fatos);
        $doCorretor = array_column($this->distancias($corpus), 'km');
        $temComercios = isset($fatos['entorno']['comercios']);
        $v = [];

        foreach ($this->frases($texto) as $frase) {
            $citadas = $this->distancias($frase);
            foreach ($citadas as $n => $citada) {
                if ($temComercios && preg_match('/\braio\b/iu', $frase)) {
                    continue;
                }
                $inicioAnterior = $n === 0 ? 0 : $citadas[$n - 1]['fim'];
                $fimSeguinte = $citadas[$n + 1]['inicio'] ?? strlen($frase);
                $antes = substr($frase, $inicioAnterior, $citada['inicio'] - $inicioAnterior);
                $depois = substr($frase, $citada['fim'], $fimSeguinte - $citada['fim']);
                $local = $this->localDaDistancia($itens, $antes) ?? $this->localDaDistancia($itens, $depois);
                $km = $citada['km'];
                $valor = str_replace('.', ',', (string) round($km, 2)).' km';

                if ($local !== null) {
                    if (! $this->distanciaConfere($km, [$local['km'], ...$doCorretor])) {
                        $v[] = $this->aviso('distancia_divergente', "distância de {$valor} para {$local['rotulo']} difere da pesquisa de entorno (".str_replace('.', ',', (string) $local['km']).' km)',
                            'Confira a distância informada para '.self::comArtigo($local['rotulo']).'.', self::CAMADA_ENTORNO);
                    }
                } elseif (! $this->distanciaConfere($km, [...array_column($itens, 'km'), ...$doCorretor])) {
                    $v[] = $this->aviso('distancia_sem_local', "distância de {$valor} sem local identificável na pesquisa de entorno",
                        "Confira a distância de {$valor} informada na descrição.", self::CAMADA_ENTORNO);
                }
            }

            if (preg_match_all('/\b(\d+|dois|tr[eê]s|quatro|cinco|seis|sete|oito|nove|dez|quinze|vinte)\s*(?:min\b|minutos?)/iu', $frase, $m)) {
                foreach ($m[1] as $minutos) {
                    if (! preg_match('/(?<![\d\p{L}])'.preg_quote($minutos, '/').'\s*(?:min\b|minutos?)/iu', $corpus)) {
                        $v[] = $this->aviso('tempo_sem_fonte', "tempo de {$minutos} minutos sem fonte", "Confira o tempo de {$minutos} minutos informado na descrição.", self::CAMADA_ENTORNO);
                    }
                }
            }
        }

        return array_values(array_unique($v, SORT_REGULAR));
    }

    /**
     * O local do entorno identificado com segurança no trecho: todos os
     * tokens do nome presentes e pontuação ≥ 2 (palavras do nome + tipo do
     * local citado, como "metrô" ou "parque"), sem empate. Um nome igual ao
     * bairro ("Tatuapé") sozinho não identifica a estação.
     *
     * @param  array<int, array{nome: string, rotulo: string, km: float, categoria: string}>  $itens
     * @return array{nome: string, rotulo: string, km: float, categoria: string}|null
     */
    private function localDaDistancia(array $itens, string $trecho): ?array
    {
        $tokensTrecho = $this->tokens($trecho, false);
        $palavrasTipo = [
            'metro' => '/\b(metr[oô]|esta[cç][aã]o)\b/iu',
            'shoppings' => '/\bshopping/iu',
            'lazer' => '/\b(parque|pra[cç]a|clube)\b/iu',
            'educacao' => '/\b(col[eé]gio|escola|universidade|faculdade)\b/iu',
        ];
        $melhor = null;
        $melhorPontos = 0;
        $empate = false;
        foreach ($itens as $item) {
            $tokens = $this->tokens($item['nome']);
            if ($tokens === [] || array_diff($tokens, $tokensTrecho) !== []) {
                continue;
            }
            $pontos = count(array_intersect($this->tokens($item['rotulo'], false), $tokensTrecho))
                + (preg_match($palavrasTipo[$item['categoria']], $trecho) ? 2 : 0);
            if ($pontos > $melhorPontos) {
                [$melhor, $melhorPontos, $empate] = [$item, $pontos, false];
            } elseif ($pontos === $melhorPontos && $melhor !== null && $melhor['km'] !== $item['km']) {
                $empate = true;
            }
        }

        return $melhor !== null && $melhorPontos >= 2 && ! $empate ? $melhor : null;
    }

    /** "o Shopping X", "a Escola Y" — para as mensagens ao corretor. */
    private static function comArtigo(string $nome): string
    {
        $primeira = mb_strtolower(strtok($nome, ' ') ?: '');

        return (in_array($primeira, ['escola', 'universidade', 'faculdade', 'estação', 'praça', 'avenida', 'rua'], true) ? 'a ' : 'o ').$nome;
    }

    /**
     * @param  array{secoes: array<string, string>}  $estrutura
     * @return array<int, array<string, mixed>>
     */
    private function validarPet(string $texto, array $estrutura): array
    {
        $resumo = 'A descrição garantiu que o imóvel aceita pet; o correto é "mediante consulta".';
        $semRotulo = (string) preg_replace('/^\h*ACEITA PET\h*$/mu', '', $texto);
        foreach ($this->frases($semRotulo) as $frase) {
            if (preg_match(self::PADRAO_GARANTIA_PET, $frase) && ! preg_match('/\bconsulta/iu', $frase)) {
                return [$this->bloqueio('garantia_pet', 'o texto garante que o imóvel aceita pet', $resumo)];
            }
        }
        $secaoPet = trim((string) ($estrutura['secoes']['ACEITA PET'] ?? ''));
        if ($secaoPet !== '' && preg_match('/^sim\b/iu', $secaoPet)) {
            return [$this->bloqueio('garantia_pet', 'a seção ACEITA PET garante o pet', $resumo)];
        }

        return [];
    }

    // =====================================================================
    // Avisos editoriais (nunca bloqueiam)
    // =====================================================================

    /**
     * @param  array{abertura: string, secoes: array<string, string>, cta: ?string, texto_solto: string[]}  $estrutura
     * @param  array<string, mixed>  $fatos
     * @return array<int, array<string, mixed>>
     */
    private function avisosEditoriais(ImovelStaging $imovel, string $texto, array $estrutura, array $fatos): array
    {
        $v = [];
        $secoes = $estrutura['secoes'];
        $ehComercial = $this->ehComercial($imovel);

        $ordem = array_keys($secoes);
        if ($ordem !== array_values(array_intersect(self::rotulosEmOrdem(), $ordem))) {
            $v[] = $this->aviso('ordem_rotulos', 'seções fora da ordem recomendada');
        }
        if (! isset($secoes['O IMÓVEL'])) {
            $v[] = $this->aviso('secao_ausente', 'seção O IMÓVEL ausente');
        }
        if (! $ehComercial && $imovel->em_condominio && ! isset($secoes['CONDOMÍNIO'])) {
            $v[] = $this->aviso('secao_ausente', 'seção CONDOMÍNIO ausente');
        }
        $locacaoResidencial = ! $ehComercial && in_array($imovel->negociacao, ['locacao', 'venda_e_locacao'], true);
        if ($locacaoResidencial && ! isset($secoes['ACEITA PET'])) {
            $v[] = $this->aviso('secao_ausente', 'locação residencial sem a seção ACEITA PET ("'.self::textoAceitaPet().'")');
        } elseif (isset($secoes['ACEITA PET']) && trim($secoes['ACEITA PET']) !== self::textoAceitaPet()) {
            $v[] = $this->aviso('pet_texto', 'seção ACEITA PET sem o texto padrão "'.self::textoAceitaPet().'"');
        }

        if ($estrutura['abertura'] !== '') {
            $faltando = FatosAutorizadosService::faltantesNaAbertura($imovel, FatosAutorizadosService::aberturaObrigatoria($imovel, $fatos), $fatos, $estrutura['abertura']);
            if ($faltando !== []) {
                $v[] = $this->aviso('abertura_incompleta', 'a abertura poderia citar: '.implode(', ', $faltando));
            }
        }

        $cta = $estrutura['cta'];
        if ($cta === null) {
            $v[] = $this->aviso('cta_ausente', 'sem chamada final para agendar visita');
        } elseif (mb_strlen($cta) > self::TAMANHO_MAXIMO_CTA) {
            $v[] = $this->aviso('cta_longo', 'chamada final longa');
        }

        if (! $ehComercial && preg_match('/\bquartos?\b/iu', $texto)) {
            $v[] = $this->aviso('quarto', 'prefira "dormitório" no corpo da descrição');
        }

        $mencoesMetragem = preg_match_all('/\d+(?:[.,]\d+)?\s*(?:m²|m2(?![\p{L}\p{N}])|metros\s+quadrados)/iu', $texto);
        $limite = (float) ConsolidacaoFatosImovelService::parametrosScript()['area_minima_metragem_na_descricao_m2'];
        if ($imovel->metragem !== null && (float) $imovel->metragem < $limite && $mencoesMetragem > 0) {
            $v[] = $this->aviso('metragem_texto', 'imóvel com menos de '.(int) $limite.' m²: a metragem pode ficar só no título');
        } elseif ($mencoesMetragem > 1) {
            $v[] = $this->aviso('metragem_repetida', 'a área aparece mais de uma vez');
        }

        $nome = $fatos['condominio']['nome'] ?? null;
        if (is_string($nome) && $nome !== '') {
            $relevante = (bool) ($fatos['condominio']['nome_na_abertura'] ?? false);
            $citado = mb_stripos($texto, $nome) !== false;
            if ($relevante && mb_stripos($estrutura['abertura'], $nome) === false) {
                $v[] = $this->aviso('abertura_sem_condominio', 'condomínio relevante: o nome "'.$nome.'" poderia aparecer na abertura');
            } elseif (! $relevante && $citado) {
                $v[] = $this->aviso('condominio_sem_relevancia', 'nome do condomínio citado sem relevância confirmada');
            }
        }

        array_push($v, ...$this->avisosRepeticao($estrutura));

        $corpus = (string) ($fatos['corpus_corretor'] ?? '');
        if (preg_match(self::PADRAO_SUPERIORIDADE, $texto, $m) && ! preg_match(self::PADRAO_SUPERIORIDADE, $corpus)) {
            $v[] = $this->aviso('superioridade', "termo de superioridade sem fonte (\"{$m[0]}\")");
        }
        if (preg_match(self::PADRAO_PESQUISA_NO_TEXTO, $texto)) {
            $v[] = $this->aviso('pesquisa_no_texto', 'o texto cita avaliações ou pesquisa interna');
        }
        foreach (self::PADROES_INDISPONIBILIDADE as $padrao) {
            if (preg_match($padrao, $texto)) {
                $v[] = $this->aviso('indisponibilidade', 'o texto menciona informação indisponível ou pede para consultar a equipe');
                break;
            }
        }
        if (preg_match(self::PADRAO_ANO_CONSTRUCAO, $texto)) {
            $v[] = $this->aviso('ano_construcao_no_texto', 'o ano de construção vai no cadastro, não na descrição');
        }
        if (preg_match(ConsolidacaoFatosImovelService::PADRAO_MARCAS, $this->textoDoImovel($estrutura))) {
            $v[] = $this->aviso('marca', 'o texto cita marca de equipamento ou móvel');
        }

        return $v;
    }

    /**
     * Repetição moderada é normal em anúncio; só frase idêntica repetida ou
     * o mesmo conceito em 4+ blocos viram aviso.
     *
     * @param  array{abertura: string, secoes: array<string, string>}  $estrutura
     * @return array<int, array<string, mixed>>
     */
    private function avisosRepeticao(array $estrutura): array
    {
        $v = [];
        $blocos = array_filter(['ABERTURA' => $estrutura['abertura'], ...$estrutura['secoes']], fn ($t) => trim((string) $t) !== '');

        $vistas = [];
        foreach ($blocos as $texto) {
            foreach ($this->frases($texto) as $frase) {
                $normalizada = trim((string) preg_replace('/[^\p{L}\p{N} ]+/u', '', mb_strtolower($frase)));
                if (mb_strlen($normalizada) >= 25 && isset($vistas[$normalizada])) {
                    $v[] = $this->aviso('frase_repetida', 'frase repetida no texto');
                    break 2;
                }
                $vistas[$normalizada] = true;
            }
        }

        foreach (self::CONCEITOS as $conceito => $padrao) {
            $presenca = count(array_filter($blocos, fn ($t) => (bool) preg_match($padrao, $t)));
            if ($presenca >= 4) {
                $v[] = $this->aviso('redundancia', "conceito \"{$conceito}\" repetido em {$presenca} partes do texto");
            }
        }

        return $v;
    }

    // =====================================================================
    // Estrutura e utilitários
    // =====================================================================

    /** @return string[] */
    public static function rotulosEmOrdem(): array
    {
        return ConsolidacaoFatosImovelService::parametrosScript()['rotulos_em_ordem'];
    }

    public static function textoAceitaPet(): string
    {
        return ConsolidacaoFatosImovelService::parametrosScript()['texto_aceita_pet'];
    }

    /**
     * Separa abertura, seções rotuladas e chamada final (último bloco sem
     * rótulo depois da última seção).
     *
     * @return array{abertura: string, secoes: array<string, string>, cta: ?string, texto_solto: string[]}
     */
    public function estruturar(string $descricao): array
    {
        $linhas = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($descricao)));
        $rotulos = self::rotulosEmOrdem();
        $abertura = [];
        $secoes = [];
        $paragrafos = []; // [secao|null, texto] depois da abertura
        $secaoAtual = null;
        $paragrafo = null;
        $naAbertura = true;

        foreach ($linhas as $linha) {
            $limpa = trim($linha);
            if (in_array($limpa, $rotulos, true)) {
                if ($paragrafo !== null) {
                    $paragrafos[] = $paragrafo;
                    $paragrafo = null;
                }
                $naAbertura = false;
                $secaoAtual = $limpa;
                $secoes[$limpa] ??= '';
                $paragrafo = [$limpa, '', true];

                continue;
            }
            if ($limpa === '') {
                if ($naAbertura && $abertura !== []) {
                    $naAbertura = false;
                } elseif ($paragrafo !== null && $paragrafo[1] !== '') {
                    $paragrafos[] = $paragrafo;
                    $paragrafo = null;
                }

                continue;
            }
            if ($naAbertura) {
                $abertura[] = $limpa;

                continue;
            }
            $paragrafo ??= [$secaoAtual, '', false];
            $paragrafo[1] = trim($paragrafo[1].' '.$limpa);
        }
        if ($paragrafo !== null && $paragrafo[1] !== '') {
            $paragrafos[] = $paragrafo;
        }

        // Último parágrafo SEM rótulo próprio depois de uma seção = chamada final.
        $cta = null;
        $ultimo = end($paragrafos);
        if ($ultimo !== false && $ultimo[2] === false && $ultimo[0] !== null) {
            $cta = array_pop($paragrafos)[1];
        }
        $textoSolto = [];
        foreach ($paragrafos as [$secao, $texto]) {
            if ($secao === null) {
                $textoSolto[] = $texto;
            } else {
                $secoes[$secao] = trim($secoes[$secao].' '.$texto);
            }
        }

        return [
            'abertura' => trim(implode(' ', $abertura)),
            'secoes' => $secoes,
            'cta' => $cta,
            'texto_solto' => $textoSolto,
        ];
    }

    /**
     * Tudo o que pode sustentar uma comodidade: cadastro, corretor, fotos
     * e fatos autorizados. Minúsculo, para os padrões /i.
     *
     * @param  array<string, mixed>  $fatos
     */
    private function corpusFontes(ImovelStaging $imovel, array $fatos): string
    {
        $autorizados = app(FatosAutorizadosService::class)->montar($imovel, $fatos)['fatos_autorizados'] ?? [];

        return mb_strtolower(implode(' | ', [
            (string) ($fatos['corpus_corretor'] ?? ''),
            json_encode([
                // Fotografia é fonte (script §6): característica claramente
                // visível pode ser usada.
                (array) ($imovel->observacoes_visuais ?? []),
                (array) ($imovel->diferenciais_outros_fotos ?? []),
                $fatos['diferenciais'] ?? [],
                $fatos['diferenciais_outros'] ?? [],
                $fatos['observacoes_fotograficas_auxiliares'] ?? [],
                $fatos['localizacao_corretor'] ?? [],
                $fatos['lazer_condominio'] ?? [],
                array_column($autorizados, 'fato'),
            ], JSON_UNESCAPED_UNICODE),
        ]));
    }

    /**
     * Frases do imóvel/condomínio: exclui seções de entorno e frases que
     * falam da região ou de um local do entorno.
     *
     * @param  array{abertura: string, secoes: array<string, string>, cta: ?string}  $estrutura
     * @param  array<string, mixed>  $fatos
     * @return string[]
     */
    private function frasesForaDoEntorno(string $texto, array $estrutura, array $fatos): array
    {
        $blocos = [$estrutura['abertura'], $estrutura['cta'] ?? '', ...$estrutura['texto_solto'] ?? []];
        foreach ($estrutura['secoes'] as $rotulo => $conteudo) {
            if (! in_array($rotulo, ConsolidacaoFatosImovelService::SECOES_ENTORNO, true)) {
                $blocos[] = $conteudo;
            }
        }
        $nomes = array_map(fn ($n) => $this->tokens($n), $this->nomesEntorno($fatos));

        $frases = [];
        foreach ($blocos as $bloco) {
            foreach ($this->frases((string) $bloco) as $frase) {
                if (preg_match(self::PADRAO_FRASE_DE_REGIAO, $frase)) {
                    continue;
                }
                $tokens = $this->tokens($frase, false);
                foreach ($nomes as $tokensNome) {
                    if ($tokensNome !== [] && array_diff($tokensNome, $tokens) === []) {
                        continue 2;
                    }
                }
                $frases[] = $frase;
            }
        }

        return $frases;
    }

    /**
     * @param  array<string, mixed>  $fatos
     * @return string[]
     */
    private function nomesEntorno(array $fatos): array
    {
        $nomes = [];
        $entorno = (array) ($fatos['entorno'] ?? []);
        array_walk_recursive($entorno, function ($valor, $chave) use (&$nomes) {
            if (is_string($valor) && trim($valor) !== '' && ($chave === 'nome' || is_int($chave))) {
                $nomes[] = trim($valor);
            }
        });

        return array_values(array_unique($nomes));
    }

    /**
     * @param  array<string, mixed>  $fatos
     * @return array<int, array{nome: string, rotulo: string, km: float, categoria: string}>
     */
    private function itensComDistancia(array $fatos): array
    {
        $itens = [];
        $entorno = (array) ($fatos['entorno'] ?? []);
        $metro = $entorno['vias_acesso']['estacao_metro'] ?? null;
        if (is_array($metro) && is_numeric($metro['distancia_km'] ?? null)) {
            $nome = (string) $metro['nome'];
            $rotulo = preg_match('/\b(metr[oô]|esta[cç][aã]o)\b/iu', $nome) ? $nome : "Metrô {$nome}";
            $itens[] = ['nome' => $nome, 'rotulo' => $rotulo, 'km' => (float) $metro['distancia_km'], 'categoria' => 'metro'];
        }
        foreach (['shoppings', 'lazer', 'educacao'] as $chave) {
            foreach ((array) ($entorno[$chave] ?? []) as $item) {
                if (is_array($item) && is_numeric($item['distancia_km'] ?? null)) {
                    $itens[] = ['nome' => (string) $item['nome'], 'rotulo' => (string) $item['nome'], 'km' => (float) $item['distancia_km'], 'categoria' => $chave];
                }
            }
        }

        return $itens;
    }

    /**
     * Distâncias citadas, em km, com a posição (bytes) na frase: "0,4 km",
     * "2.5 km", "400 metros", "1.200 m" (milhar). km e metros equivalem.
     *
     * @return array<int, array{km: float, inicio: int, fim: int}>
     */
    private function distancias(string $texto): array
    {
        if (! preg_match_all('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(km|quil[oô]metros?|metros?|m)(?![\p{L}\p{N}²])(?!\s+quadrad)/iu', $texto, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $resultado = [];
        foreach ($m as $achado) {
            [$numero] = $achado[1];
            $unidade = $achado[2][0];
            $numero = preg_match('/^\d{1,3}(\.\d{3})+$/', $numero) ? str_replace('.', '', $numero) : str_replace(',', '.', $numero);
            $valor = (float) $numero;
            $resultado[] = [
                'km' => preg_match('/^(km|quil)/iu', $unidade) ? $valor : $valor / 1000,
                'inicio' => $achado[0][1],
                'fim' => $achado[0][1] + strlen($achado[0][0]),
            ];
        }

        return $resultado;
    }

    /** @param  float[]  $referencias */
    private function distanciaConfere(float $km, array $referencias): bool
    {
        foreach ($referencias as $referencia) {
            // Tolera arredondamento de exibição (0,4 km ≈ 350–450 m).
            if (abs($km - $referencia) <= max(0.051, $referencia * 0.13)) {
                return true;
            }
        }

        return false;
    }

    /**
     * O candidato é conhecido quando todos os seus tokens significativos
     * aparecem num mesmo nome/texto de referência.
     *
     * @param  string[]  $referencias
     */
    private function nomeConhecido(string $candidato, array $referencias, ?string $ate = null): bool
    {
        $tokens = $this->tokens($candidato, true, $ate);
        if ($tokens === []) {
            return true;
        }
        foreach ($referencias as $referencia) {
            if (array_diff($tokens, $this->tokens((string) $referencia, false)) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tokens normalizados (minúsculos, sem acento). Com $semGenericos,
     * descarta conectivos e palavras como "estação", "metrô", "shopping".
     * $ate interrompe no token indicado ("linha" em "Tatuapé da Linha 3").
     *
     * @return string[]
     */
    private function tokens(string $texto, bool $semGenericos = true, ?string $ate = null): array
    {
        $normalizado = mb_strtolower(strtr($texto, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c',
            'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'É' => 'e', 'Ê' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ú' => 'u', 'Ç' => 'c',
        ]));
        $tokens = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $normalizado) ?: [] as $token) {
            if ($token === '') {
                continue;
            }
            if ($ate !== null && $token === $ate) {
                break;
            }
            $token = self::ABREVIACOES[$token] ?? $token;
            if ($semGenericos && in_array($token, self::TOKENS_GENERICOS, true)) {
                continue;
            }
            $tokens[] = $token;
        }

        return array_values(array_unique($tokens));
    }

    /** @param  array{abertura: string, secoes: array<string, string>, cta: ?string}  $estrutura */
    private function textoDoImovel(array $estrutura): string
    {
        return implode("\n", array_filter([
            $estrutura['abertura'],
            $estrutura['secoes']['O IMÓVEL'] ?? null,
            $estrutura['secoes']['CONDOMÍNIO'] ?? null,
            $estrutura['secoes']['DIFERENCIAIS'] ?? null,
            $estrutura['cta'],
        ]));
    }

    /** @return string[] */
    private function frases(string $texto): array
    {
        $partes = preg_split('/(?<=[.!?])\s+|\n+/u', trim($texto)) ?: [];

        return array_values(array_filter(array_map('trim', $partes), fn ($f) => $f !== ''));
    }

    private function ehComercial(ImovelStaging $imovel): bool
    {
        if ($imovel->utilizacao === 'comercial') {
            return true;
        }
        if ($imovel->utilizacao === 'residencial') {
            return false;
        }

        return $imovel->tipo_imovel === 'comercial';
    }

    /** @return array{codigo: string, mensagem: string, resumo: string, critica: bool, bloqueante: bool, camada: string} */
    private function bloqueio(string $codigo, string $mensagem, string $resumo): array
    {
        return ['codigo' => $codigo, 'mensagem' => $mensagem, 'resumo' => $resumo, 'critica' => in_array($codigo, self::CODIGOS_QUE_IMPEDEM_CONCLUIR, true), 'bloqueante' => true, 'camada' => self::CAMADA_FATOS];
    }

    /** @return array{codigo: string, mensagem: string, resumo: string, critica: bool, bloqueante: bool, camada: string} */
    private function aviso(string $codigo, string $mensagem, ?string $resumo = null, string $camada = self::CAMADA_EDITORIAL): array
    {
        $resumo ??= self::RESUMOS_AVISO[$codigo] ?? (mb_strtoupper(mb_substr($mensagem, 0, 1)).mb_substr($mensagem, 1).'.');

        return ['codigo' => $codigo, 'mensagem' => $mensagem, 'resumo' => $resumo, 'critica' => false, 'bloqueante' => false, 'camada' => $camada];
    }

    /**
     * Pontos para o CORRETOR revisar (tela), sem custo de IA: o texto já
     * está salvo; estas mensagens só orientam a edição manual. Erros
     * objetivos primeiro, depois avisos; sem repetição.
     *
     * @param  array<string, mixed>|null  $fatos
     * @return array{mensagem: string, pontos: string[], impede_concluir: bool}|null null = sem descrição
     */
    public function revisaoParaCorretor(ImovelStaging $imovel, ?array $fatos = null): ?array
    {
        $descricao = trim((string) $imovel->descricao_gerada);
        if ($descricao === '') {
            return null;
        }
        $violacoes = $this->validar($imovel, $descricao, $fatos);
        usort($violacoes, fn (array $a, array $b) => [! $a['critica'], ! $a['bloqueante']] <=> [! $b['critica'], ! $b['bloqueante']]);
        $pontos = array_values(array_unique(array_column($violacoes, 'resumo')));

        return [
            'mensagem' => $pontos === [] ? '' : self::MENSAGEM_REVISAO,
            'pontos' => $pontos,
            'impede_concluir' => in_array(true, array_column($violacoes, 'critica'), true),
        ];
    }

    public const MENSAGEM_REVISAO = 'Descrição gerada. Revise os pontos abaixo antes de concluir.';

    /**
     * @param  array<int, array{bloqueante: bool}>  $violacoes
     * @return array<int, array<string, mixed>>
     */
    public static function bloqueantes(array $violacoes): array
    {
        return array_values(array_filter($violacoes, fn (array $v) => $v['bloqueante']));
    }

    /**
     * @param  array<int, array{bloqueante: bool}>  $violacoes
     * @return array<int, array<string, mixed>>
     */
    public static function avisos(array $violacoes): array
    {
        return array_values(array_filter($violacoes, fn (array $v) => ! $v['bloqueante']));
    }
}
