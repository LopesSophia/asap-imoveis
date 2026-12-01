<?php

namespace App\Services;

use App\Models\ImovelStaging;

/**
 * Etapa de CONSOLIDAÇÃO anterior à geração da descrição — nunca chama IA.
 *
 * Junta tudo o que se sabe sobre o imóvel numa estrutura única, aplicando
 * a hierarquia de confiança do contrato editorial:
 *
 *   1. dado confirmado/editado pelo corretor (diferenciais, diferenciais_outros,
 *      observacoes_corretor e campos estruturados que ele revisou);
 *   2. dado estruturado persistido no cadastro;
 *   3. análise fotográfica (diferenciais_fotos, diferenciais_outros_fotos,
 *      observacoes_visuais) — evidência AUXILIAR, nunca despejada no anúncio;
 *   4. enriquecimento de localização (somente o que veio com dado real).
 *
 * Também detecta CONTRADIÇÕES entre essas fontes. Uma contradição nunca é
 * explicada no anúncio: a informação conflitante é retirada do contexto
 * enviado à IA, fica registrada como pendência interna para o corretor e,
 * quando puder induzir o cliente a erro, é "bloqueante" (impede finalizar).
 *
 * O mesmo resultado alimenta: o prompt (GeracaoTituloDescricaoService), a
 * validação programática (ValidadorDescricaoService), o relatório de
 * pendências (ValidadorQualidadeAnuncioService) e a tela (entorno_status).
 */
class ConsolidacaoFatosImovelService
{
    /**
     * Seções de entorno, na ordem oficial. Cada uma só pode existir na
     * descrição quando a categoria correspondente tiver dado real.
     */
    public const SECOES_ENTORNO = [
        'vias_acesso' => 'VIAS DE ACESSO',
        'shoppings' => 'SHOPPINGS PRÓXIMOS',
        'comercios' => 'COMÉRCIOS PRÓXIMOS',
        'lazer' => 'OPÇÕES DE LAZER',
        'educacao' => 'COLÉGIOS E UNIVERSIDADES',
    ];

    /** Andar a partir do qual "andar alto/elevado" passa a ter dado objetivo. */
    public const ANDAR_MINIMO_ANDAR_ALTO = 10;

    private const ROTULOS_DIFERENCIAIS = [
        'armario_embutido' => 'armários embutidos',
        // O checkbox "Cozinha mobiliada" do Prontos significa armários na
        // cozinha — nunca eletrodomésticos ("cozinha equipada") nem imóvel
        // mobiliado. O rótulo oferecido à IA diz exatamente isso.
        'cozinha_mobiliada' => 'armários na cozinha',
        'portaria' => 'portaria',
        'lavabo' => 'lavabo',
        'churrasqueira' => 'churrasqueira',
        'garagem' => 'garagem',
        'quintal' => 'quintal',
        'dependencia_empregados' => 'dependência de empregados',
        // "servicos" é o checkbox "Serviços" do Prontos (serviços do
        // condomínio) — NUNCA "área de serviço". O rótulo antigo
        // ("área de serviço") fazia o anúncio publicar um cômodo que o
        // imóvel não tem.
        'servicos' => 'serviços',
        'cozinha_americana' => 'cozinha americana',
        'piscina' => 'piscina',
    ];

    /**
     * Códigos da lista fechada que existem só para espelhar o checkbox do
     * Prontos e não descrevem um atributo concreto do imóvel — nunca são
     * oferecidos à IA como diferencial publicável.
     */
    private const DIFERENCIAIS_NAO_PUBLICAVEIS = ['servicos'];

    /** Itens de evidência fotográfica enviados à IA, no máximo. */
    private const MAXIMO_EVIDENCIAS_FOTOGRAFICAS = 6;

    /**
     * Detalhes técnicos/construtivos comuns que não influenciam a decisão
     * comercial. Ficam como evidência interna da análise fotográfica, mas
     * nunca são oferecidos à IA (nem publicados — ver
     * validador antigo, hoje só estilo).
     */
    public const PADROES_TECNICOS_IRRELEVANTES = [
        '/\besquadrias?\b/iu',
        '/\bportas?\s+(de\s+)?(vidro|correr)\b|\bdeslizantes?\b/iu',
        '/\bpisos?\b|\blaminad[oa]s?\b|\bvin[ií]lic[oa]s?\b|\bporcelanato\b|\bcer[aâ]mic[oa]s?\b/iu',
        '/\brodap[eé]s?\b|\btrilhos?\b|\bspots?\b|\bsancas?\b|\bplafons?\b|\bembutidos de ilumina|\bilumina[cç][aã]o\s+(embutida|de embutir|com|por|de)\b/iu',
        '/\bguarda[- ]corpos?\b|\bgradil\b|\bcorrim[aã]os?\b|\bsinaliza[cç][aã]o\b/iu',
        '/\bbancadas?\b|\bbalc[aã]o\b|\bgranito\b|\bm[aá]rmore\b|\btampo\b|\bgabinete\b|\bpias?\b/iu',
        '/\brevestiment|\brevestid[oa]s?\b|\bripad[oa]s?\b|\bpain[eé](l|is)\b|\bacabamentos?\b|\bconcreto aparente\b|\bestrutura met[aá]lica\b/iu',
        '/\bbox\b|\bchuveiro\b|\bespelhos?\b|\binterfone\b|\bextintor\b|\bcoifa\b|\bexaustor\b|\btelevisor\b|\btv\b|\brack\b/iu',
        '/\bp[eé][- ]direito\b|\bzenita|\bfachada\b|\btatame\b|\bteto\b/iu',
        '/\bprateleiras?\b|\bgavetas?\b|\bcabideiros?\b|\bestantes?\b|\bcriado[- ]mudo\b|\bm[oó]veis\b|\bmob[ií]lia\b|\bmobiliad[oa]s?\b|\bmesas?\b/iu',
        '/\bornamenta|\bdecora[cç]|\bmoderno\b|\bclean\b/iu',
        '/\balum[ií]nio\b|\bvidro\b|\benvidra[cç]ad|\bmadeira\b|\bmet[aá]lic[oa]s?\b/iu',
        '/\b(pret[oa]s?|branc[oa]s?|cinza|bege|caramelo|azul|verde|amarel[oa]s?|vermelh[oa]s?|grafite|antracite|off[- ]white|tom|cor)\b/iu',
        '/\bedif[ií]cio\b|\bm[uú]ltiplos andares\b|\blobby\b|\bhall\b/iu',
        '/\bcimento queimado\b|\btexturas?\b|\bparedes?\b|\bpintura\b|\bdivis[oó]ria\b/iu',
        // Instalações e detalhes pouco comerciais (omitidos do anúncio).
        '/\btanques?\b|\bponto\s+de\s+g[aá]s\b|\btomadas?\b|\binterruptor|\bpersianas?\b|\bma[cç]anetas?\b|\btorneiras?\b|\bcubas?\b|\bralos?\b|\bfrisos?\b|\bnichos?\b/iu',
    ];

    /**
     * Narração de fotografia e inferência incerta: "visível ao fundo",
     * "sugerindo andar elevado", "aparentando ser novo", "foto id=461",
     * "salão de festas ou espaço de convivência". Nunca vira conteúdo.
     */
    public const PADROES_NARRACAO_FOTO = [
        '/\bvis[ií]ve(l|is)\b|\bao fundo\b|\bem primeiro plano\b|\bna (foto|imagem)\b/iu',
        '/\b(sugerindo|sugere|aparentando|aparenta(m)?|indicando|indica que|parece(m)?|possivelmente|provavelmente|mostrando)\b/iu',
        '/\b(vazi[oa]s?|limp[oa]s?|sem mob[ií]lia|sem m[oó]veis)\b/iu',
        '/\s\bou\b\s/iu',
        '/\bmarca\b/iu',
        // Qualidade da FOTOGRAFIA não é característica do imóvel.
        '/\b(superexposi|subexposi|sobreexposi|desfocad|tremid|granulad|dificultando\s+a\s+visualiza|baixa\s+resolu|enquadramento|reflexo\s+(do|da|de)\s+(flash|luz))\p{L}*/iu',
    ];

    /** Identificador de foto ("foto id=461", "(id=466)", "foto 12"). */
    public const PADRAO_ID_FOTO = '/\(?\s*\b(foto\s*(id)?\s*[=:#nº°]*\s*\d+|id\s*[=:#]\s*\d+)\s*\)?/iu';

    /** Negação explícita em texto do corretor ("sem lavabo", "não possui área de serviço"). */
    private const PREFIXO_NEGACAO = '(?:sem|n[aã]o\s+(?:possui|tem|h[aá]|conta\s+com|disp[oõ]e\s+de|inclui)|nenhum[a]?|aus[eê]ncia\s+de)\s+(?:um\s+|uma\s+|de\s+)?';

    private const TERMO_LAVABO = 'lavabos?\b';

    /**
     * Banheiro além do(s) da(s) suíte(s): "banheiro social", "banheiro
     * adicional", "segundo banheiro"... (citações de quantidade, como
     * "2 banheiros", são conferidas contra o cadastro à parte).
     */
    public const TERMO_BANHEIRO_ALEM_SUITES = '(?:banheiros?\s+(?:social|sociais|adiciona(?:l|is)|extras?|independentes?|de\s+visitas?|compartilhad[oa]s?)\b|(?:segundo|outro|mais\s+um)\s+banheiro\b)';

    private const TERMO_AREA_SERVICO = '[aá]rea\s+de\s+servi[cç]os?\b';

    /** "semimobiliado", "semi mobiliado", "semi-mobiliado". */
    public const PADRAO_SEMIMOBILIADO = '/\bsemi[\s-]?mobiliad[oa]s?\b/iu';

    /** "mobiliado" isolado — nunca a forma "semi(-| )mobiliado". */
    public const PADRAO_MOBILIADO_ISOLADO = '/(?<!semi)(?<!semi-)(?<!semi\s)\bmobiliad[oa]s?\b/iu';

    /**
     * Eletrodomésticos/equipamentos de cozinha. Só o CORRETOR confirma:
     * aparelho visto em foto pode não ficar no imóvel. Armários planejados
     * nunca equivalem a "cozinha equipada".
     */
    public const TERMO_EQUIPAMENTOS_COZINHA = '(?:cozinha\s+(?:[\p{L}-]+\s+){0,3}?equipad[oa]|eletrodom[eé]sticos?|fog[aã]o|cooktop|forno|geladeira|refrigerador|micro-?ondas|lava-?lou[cç]as|coifa|depurador|frigobar)\b';

    /**
     * Trecho do texto do corretor que descreve LOCALIZAÇÃO/acesso
     * (transporte ou proximidade). Vale mesmo sem Google Maps.
     */
    public const PADRAO_LOCALIZACAO_CORRETOR = '/\b(metr[oô]|esta[cç][aã]o|trem|cptm|terminal|corredor de [oô]nibus|ciclovia|perto d[oae]s?|pr[oó]xim[oa]s?\s+(a|à|ao|aos|às|d[oae]s?)|a poucos (metros|minutos|passos)|ao lado d[oae]s?|em frente (a|à|ao)|f[aá]cil acesso)\b/iu';

    /** Metrô/estação citados (para liberar a menção na descrição). */
    public const PADRAO_METRO = '/\b(metr[oô]|esta[cç][aã]o|trem|cptm)\b/iu';

    /** Nota interna do corretor — nunca é tratada como fato publicável. */
    private const PADRAO_NOTA_INTERNA = '/\b(aten[cç][aã]o|verificar|revisar|mapead[oa]s?|pend[eê]ncia|n[aã]o mapead|dropdown|antes de publicar)\b/iu';

    /** "lazer completo" só existe no anúncio se o corretor disser. */
    public const PADRAO_LAZER_COMPLETO = '/\blazer\s+complet[oa]\b/iu';

    /**
     * "lazer completo" só existe com os TRÊS itens confirmados como área
     * comum do condomínio. Os demais (salão de festas, brinquedoteca...)
     * são adicionais e nunca substituem nenhum deles.
     */
    public const LAZER_ESSENCIAL = ['piscina', 'academia', 'churrasqueira'];

    /** Fragmentos de regex (sem delimitadores) de cada item essencial. */
    public const PADROES_LAZER_ESSENCIAL = [
        'piscina' => '\bpiscinas?\b',
        'academia' => '\b(?:academias?|fitness|sala\s+de\s+(?:gin[aá]stica|muscula[cç][aã]o))\b',
        'churrasqueira' => '\b(?:churrasqueiras?|(?:espa[cç]o|[aá]rea)\s+(?:de\s+|do\s+)?churrasco)\b',
    ];

    public const PADROES_LAZER_ADICIONAL = [
        'salão de festas' => '/\bsal[aã]o de festas\b/iu',
        'espaço gourmet' => '/\b(espa[cç]o|[aá]rea) gourmet\b/iu',
        'brinquedoteca' => '/\bbrinquedoteca\b/iu',
        'coworking' => '/\bcoworking\b/iu',
        'playground' => '/\bplayground\b/iu',
    ];

    /** Foto só confirma lazer quando situa o item na área comum. */
    private const PADRAO_AREA_COMUM = '/\b(condom[ií]nio|[aá]reas?\s+comu(m|ns)|[aá]rea\s+de\s+lazer|lazer\s+do\s+(pr[eé]dio|edif[ií]cio)|do\s+(pr[eé]dio|edif[ií]cio)|coletiv[oa])\b/iu';

    private const PADRAO_INCERTEZA_FOTO = '/\b(aparent\p{L}*|poss[ií]ve(l|is)|possivelmente|parece|provavelmente|suger\p{L}*|pode\s+ser|talvez|indica)\b/iu';

    /** Redes de academia citadas pelo corretor são sempre externas. */
    private const PADRAO_REDES_ACADEMIA = '/\b(smart\s?fit|bio\s?ritmo|blue\s?fit|selfit|bodytech|pratique)\b/iu';

    public const ROTULOS_CONDICAO_MOBILIA = [
        'mobiliado' => 'Mobiliado',
        'semimobiliado' => 'Semimobiliado',
        'sem_mobilia' => 'Sem mobília',
    ];

    /**
     * Observações fotográficas com estes padrões são descartadas do
     * contexto: decoração, cores, marcas, móveis soltos e aparelhos —
     * nada disso ajuda o cliente a decidir pela visita.
     */
    public const PADROES_DECORATIVOS = [
        '/\b(paredes?|tom|tons|cor|cores|revestimentos?|azulejos?|pastilhas?|bancadas?|arm[aá]rios?|m[oó]veis|detalhes?|portas?|pintad[oa]s?|pintura)\s+(em\s+|de\s+|na cor\s+)?((tom|tons)\s+(de\s+)?)?(azul|azuis|verdes?|amarel[oa]s?|vermelh[oa]s?|rosa|roxo|lil[aá]s|laranja|bege|cinza|marrom|turquesa|grafite|off[- ]white|clar[oa]s?|escur[oa]s?|neutr[oa]s?|branc[oa]s?|pret[oa]s?|past[eé]is)\b/iu',
        '/\b(almofadas?|tapetes?|vasos?|quadros?|plantas? decorativ|objetos? decorativ|enfeites?|cortinas?|abajur|lumin[aá]rias?|pendentes?|lustres?)\b/iu',
        '/\b(mesas?\s+e\s+cadeiras|cadeiras?|banquetas?|poltronas?|pufes?|sof[aá]s?)\b/iu',
        '/\b(esteiras?|bicicletas?\s+ergom|halteres|anilhas|leg press|aparelhos? de muscula|equipamentos? de gin[aá]stica)\b/iu',
        self::PADRAO_MARCAS,
        '/\b(frases?|letreiros?|adesivos?)\b.*\b(parede|decorativ|motivaciona)/iu',
    ];

    /** Marcas de equipamentos, eletrodomésticos, metais e móveis. */
    public const PADRAO_MARCAS = '/\b(technogym|movement|life ?fitness|matrix|titanium|brastemp|electrolux|consul|samsung|lg|philips|deca|docol|tramontina|tok ?stok|apple|dell|midea|springer|daikin|fischer|tigre)\b/iu';

    /**
     * Inferências que a análise fotográfica NUNCA sustenta sozinha.
     * Observações com isso são descartadas (o anúncio também é validado
     * contra esses termos em ValidadorDescricaoService).
     */
    private const PADROES_INFERENCIA_FOTO = [
        '/\balto padr[aã]o\b/iu',
        '/\bandar(es)?\s+(alto|elevado)s?\b/iu',
        '/\bvista\s+(privilegiada|panor[aâ]mica|deslumbrante|espetacular|incr[ií]vel|[uú]nica)\b/iu',
        '/\b(ampl[oa]s?|espa[cç]os[oa]s?|luxo|luxuos[oa]s?|sofisticad[oa]s?|requintad[oa]s?|impec[aá]ve(l|is))\b/iu',
        '/\b(nov[oa]s?|reformad[oa]s?|rec[eé]m[- ]reformad|nunca habitad|a reformar|precisa(ndo)? de reforma)\b/iu',
        '/\bar[- ]condicionado\b/iu',
    ];

    /**
     * @return array<string, mixed>
     */
    public function consolidar(ImovelStaging $imovel): array
    {
        $diferenciaisCorretor = array_values(array_filter((array) ($imovel->diferenciais ?? [])));
        $diferenciaisFotos = array_values(array_filter((array) ($imovel->diferenciais_fotos ?? [])));
        $outrosCorretor = $this->textos($imovel->diferenciais_outros ?? []);
        $outrosFotos = $this->textos($imovel->diferenciais_outros_fotos ?? []);
        $observacoesFotos = $this->textos($imovel->observacoes_visuais ?? []);
        $observacoesCorretor = trim((string) $imovel->observacoes_corretor);

        $corpusCorretor = mb_strtolower(implode(' | ', [
            ...array_map(fn ($d) => self::ROTULOS_DIFERENCIAIS[$d] ?? (string) $d, $diferenciaisCorretor),
            ...$outrosCorretor,
            $observacoesCorretor,
        ]));
        $corpusFotos = mb_strtolower(implode(' | ', [
            ...array_map(fn ($d) => self::ROTULOS_DIFERENCIAIS[$d] ?? (string) $d, $diferenciaisFotos),
            ...$outrosFotos,
            ...$observacoesFotos,
        ]));

        $contradicoes = [];
        $omitir = [];
        $estadoConservacao = self::estadoConservacaoCanonico($imovel);
        $permissoes = [
            'mencionar_lavabo' => true,
            'mencionar_material_piso' => true,
            'mencionar_ar_condicionado' => $this->corresponde('/\bar[- ]condicionado\b/iu', $corpusCorretor)
                || $this->corresponde('/\bar[- ]condicionado\b/iu', mb_strtolower(implode(' | ', $outrosFotos))),
            'mencionar_novo' => $estadoConservacao === 'novo',
            'mencionar_reformado' => $estadoConservacao === 'reformado',
            'mencionar_a_reformar' => $estadoConservacao === 'a_reformar',
            'mencionar_andar_alto' => (is_numeric($imovel->andar) && (int) $imovel->andar >= self::ANDAR_MINIMO_ANDAR_ALTO)
                || $this->corresponde('/\bandar(es)?\s+(alto|elevado)s?\b/iu', $corpusCorretor),
        ];

        $quartos = $this->inteiroOuNull($imovel->quartos);
        $suites = $this->inteiroOuNull($imovel->suites);
        $banheiros = $this->inteiroOuNull($imovel->banheiros);
        $vagas = $this->inteiroOuNull($imovel->vagas);

        // --- Quantidades divergentes entre campos estruturados ----------
        if ($quartos !== null && $suites !== null && $suites > $quartos) {
            $contradicoes[] = $this->contradicao('quantidade_suites', "Número de suítes ({$suites}) maior que o de dormitórios ({$quartos}).", true, 'suites');
        }
        if ($banheiros !== null && $suites !== null && $banheiros < $suites) {
            $contradicoes[] = $this->contradicao('quantidade_banheiros', "Número de banheiros ({$banheiros}) menor que o de suítes ({$suites}).", true, 'banheiros');
        }

        // --- Banheiros além das suítes ------------------------------------
        // "banheiros" é o TOTAL do imóvel e já inclui o(s) banheiro(s)
        // da(s) suíte(s) — nunca somar suites + banheiros. Há banheiro
        // social/adicional só quando banheiros > suites. Sem total
        // cadastrado, vale a citação explícita (não negada) do corretor;
        // com total cadastrado, a citação nunca o contraria.
        $banheiroAlemCitado = $this->afirmado(self::TERMO_BANHEIRO_ALEM_SUITES, $corpusCorretor);
        $banheiroAlemNegado = $this->negado(self::TERMO_BANHEIRO_ALEM_SUITES, $corpusCorretor);
        $permissoes['mencionar_banheiro_alem_suites'] = $banheiros !== null
            ? $banheiros > (int) $suites && ! $banheiroAlemNegado
            : $banheiroAlemCitado;
        // Só vai para "omitir" quando o corretor cita o banheiro e ele não
        // pode ser usado; a regra geral já está na permissão e no adaptador.
        if ($banheiroAlemCitado && ! $permissoes['mencionar_banheiro_alem_suites']) {
            $omitir[] = 'banheiro social, adicional ou segundo banheiro citado nas observações: '
                .($banheiroAlemNegado || $banheiros === null
                    ? 'não confirmado'
                    : "o total de banheiros ({$banheiros}) já inclui o(s) da(s) suíte(s) ({$suites})")
                .' — informe só dormitórios e suítes (ex.: "3 dormitórios, sendo 1 suíte")';
        }
        if ($banheiroAlemCitado && $banheiros !== null && $banheiros <= (int) $suites) {
            $contradicoes[] = $this->contradicao(
                'banheiro_alem_suites_observacao',
                "Observações citam banheiro além da(s) suíte(s), mas o total cadastrado é {$banheiros} banheiro(s) para {$suites} suíte(s) — confirme a quantidade de banheiros.",
                false,
                'banheiros'
            );
        }

        // --- Estado de conservação ---------------------------------------
        // estado_conservacao é a fonte CANÔNICA: quando preenchido, o
        // booleano legado "reformado" é ignorado por completo (registros
        // antigos com estado_conservacao=novo e reformado=1 NÃO são
        // contradição). Ver estadoConservacaoCanonico().
        if ($estadoConservacao !== null && $estadoConservacao !== 'a_reformar'
            && $this->corresponde('/\b(a reformar|precisa(ndo)? de reforma|necessita de reforma)\b/iu', $corpusCorretor.' | '.$corpusFotos)) {
            $contradicoes[] = $this->contradicao('estado_conservacao_observacao', 'Observações indicam necessidade de reforma, mas o estado de conservação cadastrado é outro.', false, 'estado_conservacao');
        }
        if ($estadoConservacao !== null && $estadoConservacao !== 'novo'
            && $this->corresponde('/\b(nunca habitad|im[oó]vel nov[oa]|unidade nov[oa]|apartamento nov[oa])/iu', $corpusCorretor.' | '.$corpusFotos)) {
            $contradicoes[] = $this->contradicao('estado_conservacao_observacao_novo', 'Observações descrevem o imóvel como novo, mas o estado de conservação cadastrado é outro.', false, 'estado_conservacao');
        }

        // --- Vagas --------------------------------------------------------
        $garagemCorretor = in_array('garagem', $diferenciaisCorretor, true)
            || $this->corresponde('/\b(vagas?|garagem)\b/iu', mb_strtolower(implode(' | ', $outrosCorretor)));
        $garagemFotos = in_array('garagem', $diferenciaisFotos, true)
            || $this->corresponde('/\b(vagas?|garagem)\b/iu', mb_strtolower(implode(' | ', $outrosFotos)));

        if ($vagas === 0 && $garagemCorretor) {
            $contradicoes[] = $this->contradicao('vagas', 'Vagas cadastradas como zero, mas garagem/vaga aparece nos diferenciais informados.', true, 'vagas');
        } elseif ($vagas === 0 && $garagemFotos) {
            $contradicoes[] = $this->contradicao('vagas_fotos', 'Vagas cadastradas como zero, mas a análise de fotos indicou garagem — confirme se a garagem é de uso do imóvel.', false, 'vagas');
        }

        // --- Condição de mobília x observações -----------------------------
        // A condição canônica (escolha do corretor) prevalece; fotos só
        // geram pendência para revisão, nunca mudam a condição.
        $corpusTudo = $corpusCorretor.' | '.$corpusFotos;
        $condicaoMobilia = self::condicaoMobiliaDe($imovel);
        $padraoMobiliado = '/\b(totalmente|completamente|inteiramente|im[oó]vel|unidade|apartamento)\s+mobiliad[oa]\b/iu';
        $padraoVazio = '/\b(im[oó]vel|unidade|apartamento|ambientes?)\s+(vazi[oa]s?|desocupad[oa]s?|sem m[oó]veis)\b/iu';

        if ($condicaoMobilia === 'sem_mobilia' && $this->corresponde($padraoMobiliado, $corpusCorretor)) {
            $contradicoes[] = $this->contradicao('mobiliado', 'Cadastro indica imóvel sem mobília, mas as informações do corretor o descrevem como mobiliado.', true, 'condicao_mobilia');
        } elseif ($condicaoMobilia === 'sem_mobilia' && $this->corresponde($padraoMobiliado, $corpusFotos)) {
            $contradicoes[] = $this->contradicao('mobiliado_fotos', 'Cadastro indica imóvel sem mobília, mas as fotos mostram ambientes mobiliados — confirme se os móveis ficam.', false, 'condicao_mobilia');
        }
        if ($condicaoMobilia === 'mobiliado' && $this->corresponde($padraoVazio, $corpusTudo)) {
            $contradicoes[] = $this->contradicao('mobiliado_vazio', 'Cadastro indica imóvel mobiliado, mas há observação de imóvel vazio.', false, 'condicao_mobilia');
        }

        // --- Lavabo -------------------------------------------------------
        // Só é publicável com confirmação textual do corretor, ou marcado
        // nos diferenciais E com número de banheiros compatível com
        // suíte(s) + lavabo. A marcação sozinha não basta: a tela de
        // revisão grava a UNIÃO fala + fotos nos diferenciais, então um
        // lavabo "visto" numa foto de banheiro chega aqui como se fosse do
        // corretor. A foto, sozinha, nunca confirma lavabo.
        $textoCorretor = mb_strtolower(implode(' | ', [...$outrosCorretor, $observacoesCorretor]));
        $lavaboNegado = $this->negado(self::TERMO_LAVABO, $textoCorretor);
        $lavaboTexto = $this->afirmado(self::TERMO_LAVABO, $textoCorretor);
        $lavaboMarcado = in_array('lavabo', $diferenciaisCorretor, true);
        $lavaboFotos = in_array('lavabo', $diferenciaisFotos, true) || $this->corresponde('/\blavabo\b/iu', $corpusFotos);

        $permissoes['mencionar_lavabo'] = ! $lavaboNegado
            && ($lavaboTexto || ($lavaboMarcado && $this->lavaboCompativel($suites, $banheiros)));

        if (($lavaboMarcado || $lavaboFotos || $lavaboTexto) && ! $permissoes['mencionar_lavabo']) {
            $omitir[] = 'lavabo (não confirmado pelo corretor nem compatível com a quantidade de banheiros)';
            $contradicoes[] = $lavaboNegado
                ? $this->contradicao(
                    'lavabo',
                    'O corretor informou que o imóvel não tem lavabo, mas lavabo aparece nos diferenciais ou na análise de fotos — desmarque o lavabo.',
                    $lavaboMarcado,
                    'diferenciais'
                )
                : $this->contradicao(
                    'lavabo',
                    'Lavabo sem confirmação: indicado pela análise de fotos ou marcado sem número de banheiros compatível com suíte + lavabo — confirme a configuração sanitária (quantidade de banheiros).',
                    false,
                    'banheiros'
                );
        }

        // --- Área de serviço ----------------------------------------------
        // Nunca deriva do código "servicos" (checkbox "Serviços" do
        // Prontos). Só com menção explícita do corretor, ou da análise de
        // fotos sem negação do corretor.
        $areaServicoNegada = $this->negado(self::TERMO_AREA_SERVICO, $textoCorretor);
        $permissoes['mencionar_area_servico'] = ! $areaServicoNegada && (
            $this->afirmado(self::TERMO_AREA_SERVICO, $textoCorretor)
            || $this->afirmado(self::TERMO_AREA_SERVICO, mb_strtolower(implode(' | ', $outrosFotos)))
        );
        if ($areaServicoNegada) {
            $omitir[] = 'área de serviço (o corretor informou que o imóvel não possui)';
        }

        // --- Condição de mobília ------------------------------------------
        // Três estados distintos: mobiliado, semimobiliado e sem mobília
        // (armários planejados não mudam isso). Fonte: condicao_mobilia
        // (escolha do corretor); ver condicaoMobiliaDe().
        $permissoes['mencionar_mobiliado'] = $condicaoMobilia === 'mobiliado';
        $permissoes['mencionar_semimobiliado'] = $condicaoMobilia === 'semimobiliado';
        if ($condicaoMobilia === 'semimobiliado') {
            $omitir[] = 'mobiliado: o imóvel é SEMIMOBILIADO — escreva "semimobiliado", nunca "mobiliado"; armários e guarda-roupas planejados não tornam o imóvel mobiliado';
        }
        $declaradaPeloCorretor = ExtracaoImovelService::condicaoMobiliaDoTexto(implode(' | ', $this->clausulasSemNotaInterna([...$outrosCorretor, $observacoesCorretor])));
        if ($imovel->condicao_mobilia === null && $imovel->mobiliado === true && $condicaoMobilia === 'semimobiliado') {
            $contradicoes[] = $this->contradicao('mobiliado_semimobiliado', 'Cadastro antigo marca o imóvel como mobiliado, mas o corretor informou semimobiliado — o anúncio usa "semimobiliado"; selecione "Semimobiliado" na condição da mobília.', false, 'condicao_mobilia');
        } elseif ($imovel->condicao_mobilia !== null && $declaradaPeloCorretor !== null && $declaradaPeloCorretor !== $imovel->condicao_mobilia) {
            $contradicoes[] = $this->contradicao('condicao_mobilia_divergente', sprintf(
                'A condição da mobília selecionada é "%s", mas o texto do corretor diz "%s" — o anúncio segue a condição selecionada; revise.',
                self::ROTULOS_CONDICAO_MOBILIA[$imovel->condicao_mobilia] ?? $imovel->condicao_mobilia,
                self::ROTULOS_CONDICAO_MOBILIA[$declaradaPeloCorretor] ?? $declaradaPeloCorretor
            ), false, 'condicao_mobilia');
        }

        // --- Cozinha equipada / eletrodomésticos -------------------------
        $permissoes['mencionar_cozinha_equipada'] = $this->afirmado(self::TERMO_EQUIPAMENTOS_COZINHA, $textoCorretor);
        if (! $permissoes['mencionar_cozinha_equipada'] && $this->corresponde('/\b'.self::TERMO_EQUIPAMENTOS_COZINHA.'/iu', $corpusFotos)) {
            $omitir[] = 'cozinha equipada e eletrodomésticos (não confirmados pelo corretor): armários na cozinha não significam cozinha equipada';
        }

        // --- Localização confirmada pelo corretor -------------------------
        // Independe do Google Maps: falha ou ausência da
        // GOOGLE_MAPS_API_KEY nunca apaga o que o corretor informou.
        $localizacaoCorretor = $this->localizacaoCorretor([...$outrosCorretor, $observacoesCorretor]);
        $entornoMetro = self::extrairEntorno(is_array($imovel->localizacao) ? $imovel->localizacao : [])['vias_acesso']['estacao_metro'] ?? null;
        $permissoes['mencionar_metro'] = $entornoMetro !== null
            || $this->corresponde(self::PADRAO_METRO, mb_strtolower(implode(' | ', $localizacaoCorretor)));

        // --- Lazer do condomínio e "lazer completo" -----------------------
        // "lazer completo" exige piscina + academia + churrasqueira
        // CONFIRMADAS e do condomínio (corretor, dado estruturado ou foto de
        // alta confiança). A expressão escrita pelo corretor, sozinha, não
        // basta: vira pendência.
        $lazerCondominio = $this->lazerCondominio($imovel, $diferenciaisCorretor, [...$outrosCorretor, $observacoesCorretor], [...$outrosFotos, ...$observacoesFotos]);
        $faltando = array_values(array_diff(self::LAZER_ESSENCIAL, array_keys($lazerCondominio['confirmados'])));
        $permissoes['mencionar_lazer_completo'] = $imovel->em_condominio !== false && $faltando === [];
        $lazerCompletoDoCorretor = $this->afirmado('lazer\s+complet[oa]\b', mb_strtolower(implode(' | ', $this->clausulasSemNotaInterna([...$outrosCorretor, $observacoesCorretor]))));
        if (! $permissoes['mencionar_lazer_completo'] && $lazerCompletoDoCorretor) {
            $omitir[] = 'lazer completo (exige piscina, academia e churrasqueira confirmadas no condomínio; falta confirmar: '.implode(', ', $faltando).'): liste só as estruturas confirmadas';
            $contradicoes[] = $this->contradicao('lazer_completo_sem_confirmacao', 'O corretor escreveu "lazer completo", mas falta confirmar no condomínio: '.implode(', ', $faltando).' — o anúncio lista só as estruturas confirmadas.', false, 'observacoes_corretor');
        }
        // Item essencial citado só numa nota interna (sem nenhuma fonte):
        // não existe para o anúncio.
        foreach (self::PADROES_LAZER_ESSENCIAL as $item => $termo) {
            if (! in_array($item, $lazerCondominio['com_fonte'], true)
                && preg_match('/'.$termo.'/iu', $corpusCorretor.' | '.$corpusFotos)) {
                $omitir[] = "{$item} no condomínio: não confirmada — não mencione";
            }
        }
        foreach ($lazerCondominio['privativos'] as $item) {
            if (! in_array($item, $lazerCondominio['privativos_corretor'], true)) {
                $omitir[] = "{$item} da unidade (vista só nas fotos — a foto não comprova se é da unidade ou de área comum): não mencione como item da unidade";
            }
        }
        foreach (['externos' => 'fora do condomínio (estabelecimento ou área externa)', 'privativos' => 'da própria unidade (sacada/varanda/área privativa)'] as $chave => $onde) {
            foreach ($lazerCondominio[$chave] as $item) {
                if (! isset($lazerCondominio['confirmados'][$item])) {
                    $omitir[] = "{$item} no condomínio: a {$item} citada é {$onde}, não é área comum do condomínio";
                }
            }
        }

        // --- Piso laminado x vinílico -------------------------------------
        $temLaminado = $this->corresponde('/\blaminad[oa]s?\b/iu', $corpusTudo);
        $temVinilico = $this->corresponde('/\bvin[ií]lic[oa]s?\b/iu', $corpusTudo);
        if ($temLaminado && $temVinilico) {
            $permissoes['mencionar_material_piso'] = false;
            $omitir[] = 'material do piso (laminado e vinílico em conflito): não mencione o piso';
            $contradicoes[] = $this->contradicao('piso', 'Piso descrito como laminado e também como vinílico — confirme o material.', false, 'observacoes_visuais');
        }

        // --- Quantidades citadas nas observações x estruturado -----------
        foreach ([
            'dormitorios' => ['/\b(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco)\s+(dormit[oó]rios?|quartos?)\b/iu', $quartos],
            'suites' => ['/\b(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco)\s+su[ií]tes?\b/iu', $suites],
            'banheiros' => ['/\b(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco)\s+banheiros?\b/iu', $banheiros],
            'vagas' => ['/\b(\d+|um|uma|dois|duas|tr[eê]s|quatro|cinco)\s+vagas?\b/iu', $vagas],
        ] as $campo => [$padrao, $valorEstruturado]) {
            if ($valorEstruturado === null) {
                continue;
            }
            foreach (self::numerosCitados($padrao, $corpusTudo) as $citado) {
                if ($citado !== $valorEstruturado) {
                    $contradicoes[] = $this->contradicao(
                        "quantidade_{$campo}_observacao",
                        "Observações citam {$citado} {$campo}, mas o cadastro informa {$valorEstruturado}.",
                        false,
                        $campo
                    );
                    break;
                }
            }
        }

        // --- Observações fotográficas: só evidência COMERCIAL e segura ----
        // A análise fotográfica serve para selecionar evidências, nunca
        // para narrar o que foi visto: decoração, cor, marca, móvel,
        // detalhe construtivo comum, narração de foto, inferência incerta
        // e IDs de foto ficam só no relatório interno.
        $observacoesUteis = array_values(array_filter(
            array_map(fn (string $obs) => $this->semIdDeFoto($obs), $observacoesFotos),
            function (string $obs) use ($permissoes) {
                if ($obs === '' || $this->irrelevanteParaAnuncio($obs, self::PADROES_INFERENCIA_FOTO)) {
                    return false;
                }
                if (! $permissoes['mencionar_lavabo'] && preg_match('/\blavabo\b/iu', $obs)) {
                    return false;
                }
                if (! $permissoes['mencionar_area_servico'] && preg_match('/'.self::TERMO_AREA_SERVICO.'/iu', $obs)) {
                    return false;
                }
                if (! $permissoes['mencionar_cozinha_equipada'] && preg_match('/\b'.self::TERMO_EQUIPAMENTOS_COZINHA.'/iu', $obs)) {
                    return false;
                }

                return ! preg_match('/\b(\d+|um|uma|dois|duas|tr[eê]s)\s+(dormit[oó]rios?|quartos?|su[ií]tes?|banheiros?|vagas?)\b/iu', $obs);
            }
        ));

        // --- Diferenciais consolidados ------------------------------------
        $diferenciais = [];
        foreach ($diferenciaisCorretor as $codigo) {
            $diferenciais[$codigo] = ['item' => self::ROTULOS_DIFERENCIAIS[$codigo] ?? (string) $codigo, 'fonte' => 'corretor'];
        }
        foreach ($diferenciaisFotos as $codigo) {
            $diferenciais[$codigo] ??= ['item' => self::ROTULOS_DIFERENCIAIS[$codigo] ?? (string) $codigo, 'fonte' => 'fotos'];
        }
        foreach (self::DIFERENCIAIS_NAO_PUBLICAVEIS as $codigo) {
            unset($diferenciais[$codigo]);
        }
        if (! $permissoes['mencionar_lavabo']) {
            unset($diferenciais['lavabo']);
        }
        if ($vagas === 0) {
            unset($diferenciais['garagem']);
        }

        $outros = [];
        foreach ($outrosCorretor as $texto) {
            $outros[mb_strtolower($texto)] = ['item' => $texto, 'fonte' => 'corretor'];
        }
        foreach ($outrosFotos as $texto) {
            $texto = $this->semIdDeFoto($texto);
            if ($texto !== '') {
                $outros[mb_strtolower($texto)] ??= ['item' => $texto, 'fonte' => 'fotos'];
            }
        }
        $outros = array_values(array_filter($outros, function (array $d) use ($permissoes, $vagas, $lazerCondominio) {
            if ($d['fonte'] === 'corretor') {
                return true;
            }
            // Piscina/academia/churrasqueira "da varanda/sacada" vista só
            // nas fotos: posse não comprovada (script §6) — nunca vira
            // diferencial da unidade.
            foreach (self::PADROES_LAZER_ESSENCIAL as $item => $termo) {
                if (preg_match('/'.$termo.'/iu', $d['item']) && ! isset($lazerCondominio['confirmados'][$item])
                    && ! in_array($item, $lazerCondominio['privativos_corretor'], true)) {
                    return false;
                }
            }
            // Ar-condicionado listado como diferencial pela análise de
            // fotos é aceito (aparelho identificado); nas observações
            // soltas, não.
            if ($this->irrelevanteParaAnuncio($d['item'], array_slice(self::PADROES_INFERENCIA_FOTO, 0, 5))) {
                return false;
            }
            if (! $permissoes['mencionar_lavabo'] && preg_match('/\blavabo\b/iu', $d['item'])) {
                return false;
            }
            if (! $permissoes['mencionar_area_servico'] && preg_match('/'.self::TERMO_AREA_SERVICO.'/iu', $d['item'])) {
                return false;
            }
            // Aparelho visto em foto (forno, cooktop...) pode não ficar no
            // imóvel: sem confirmação do corretor, nunca vira diferencial.
            if (! $permissoes['mencionar_cozinha_equipada'] && preg_match('/\b'.self::TERMO_EQUIPAMENTOS_COZINHA.'/iu', $d['item'])) {
                return false;
            }
            if ($vagas === 0 && preg_match('/\b(vagas?|garagem)\b/iu', $d['item'])) {
                return false;
            }

            return true;
        }));
        // Itens da análise de fotos que só repetem um conceito já coberto
        // (várias formas de "vista", "academia"...) não acrescentam nada.
        $outrosCorretorConsolidados = array_values(array_filter($outros, fn (array $d) => $d['fonte'] === 'corretor'));
        $outrosFotosConsolidados = array_values(array_filter($outros, fn (array $d) => $d['fonte'] === 'fotos'));
        $outros = [
            ...$outrosCorretorConsolidados,
            ...$this->limitarPorConceito($outrosFotosConsolidados, PHP_INT_MAX, array_column($outrosCorretorConsolidados, 'item')),
        ];
        // Evidência fotográfica só quando acrescenta conceito que os
        // diferenciais ainda não cobrem — e poucas.
        $observacoesUteis = $this->limitarPorConceito(
            $observacoesUteis,
            self::MAXIMO_EVIDENCIAS_FOTOGRAFICAS,
            [...array_column($diferenciais, 'item'), ...array_column($outros, 'item')]
        );

        $entorno = $this->entornoPublicavel($imovel->localizacao);
        $statusEntorno = self::statusEntorno($imovel->localizacao);

        return [
            'imovel' => [
                'tipo_imovel' => $imovel->tipo_imovel,
                'negociacao' => $imovel->negociacao,
                'utilizacao' => $imovel->utilizacao,
                'bairro' => $imovel->bairro,
                'cidade' => $imovel->cidade,
                'estado' => $imovel->estado,
                'metragem' => $imovel->metragem,
                // Script oficial §4: abaixo de 60 m² a metragem fica SÓ no título.
                'metragem_na_descricao' => $imovel->metragem !== null && (float) $imovel->metragem >= self::parametrosScript()['area_minima_metragem_na_descricao_m2'],
                'area_total' => $imovel->area_total,
                'dormitorios' => $quartos,
                'suites' => $suites,
                'banheiros' => $banheiros,
                'salas' => $this->inteiroOuNull($imovel->salas),
                'vagas' => $vagas,
                'vagas_cobertura' => $vagas !== null && $vagas > 0 ? $imovel->vagas_cobertura : null,
                'andar' => $imovel->andar,
                // Coerente com condicao_mobilia: semimobiliado nunca chega
                // à IA como mobiliado=true (mesmo com o toggle marcado).
                'mobiliado' => ImovelStaging::mobiliadoLegadoPara($condicaoMobilia),
                'condicao_mobilia' => $condicaoMobilia,
                'estado_conservacao' => $estadoConservacao,
                'em_condominio' => $imovel->em_condominio,
                'valor' => $imovel->valor,
                'condominio' => $imovel->condominio,
            ],
            'diferenciais' => array_values($diferenciais),
            'diferenciais_outros' => $outros,
            'observacoes_corretor' => $observacoesCorretor !== '' ? $observacoesCorretor : null,
            'observacoes_fotograficas_auxiliares' => $observacoesUteis,
            'localizacao_corretor' => $localizacaoCorretor,
            // Estruturas de lazer CONFIRMADAS como área comum do condomínio
            // (item => fonte) e as citadas como externas/privativas, que
            // nunca podem ser apresentadas como do condomínio.
            'lazer_condominio' => [
                'confirmados' => $lazerCondominio['confirmados'],
                'adicionais' => $lazerCondominio['adicionais'],
                'externos' => $lazerCondominio['externos'],
                'privativos' => $lazerCondominio['privativos'],
                // Subconjunto informado pelo CORRETOR como da unidade — o
                // único que pode ser apresentado como item da unidade.
                'privativos_corretor' => $lazerCondominio['privativos_corretor'],
                // Itens essenciais com alguma fonte (não só nota interna).
                'com_fonte' => $lazerCondominio['com_fonte'],
            ],
            // Edifício/Condomínio: o nome (quando preenchido pelo corretor)
            // e se a relevância foi COMPROVADA pela análise interna. Métricas,
            // fontes e justificativa nunca entram no contexto da IA.
            'condominio' => [
                'nome' => trim((string) $imovel->nome_edificio) !== '' ? trim((string) $imovel->nome_edificio) : null,
                'nome_na_abertura' => $imovel->statusRelevanciaCondominio() === ImovelStaging::RELEVANCIA_RELEVANTE,
            ],
            'entorno' => $entorno,
            'secoes_entorno_permitidas' => array_values(array_map(
                fn (string $chave) => self::SECOES_ENTORNO[$chave],
                array_keys($entorno)
            )),
            'secoes_entorno_sem_dados' => array_values(array_map(
                fn (array $s) => $s['rotulo'],
                array_filter($statusEntorno['categorias'] ?? [], fn (array $s) => ! $s['tem_dados'])
            )),
            'permissoes' => $permissoes,
            'omitir' => $omitir,
            'contradicoes' => $contradicoes,
            'corpus_corretor' => $corpusCorretor,
        ];
    }

    /**
     * Estado de conservação efetivo do imóvel.
     *
     *  - estado_conservacao preenchido → é a resposta, sempre; o booleano
     *    legado "reformado" é ignorado (consolidação, prompt e validação).
     *  - estado_conservacao nulo → fallback para registros antigos:
     *    reformado = true vira "reformado"; qualquer outro valor, null.
     */
    public static function estadoConservacaoCanonico(ImovelStaging $imovel): ?string
    {
        if ($imovel->estado_conservacao !== null && $imovel->estado_conservacao !== '') {
            return $imovel->estado_conservacao;
        }

        return $imovel->reformado === true ? 'reformado' : null;
    }

    /**
     * Status de cada categoria de entorno — usado pela tela (aviso +
     * "Pesquisar novamente") e pelo relatório de pendências. Estático e
     * puro para poder virar um atributo calculado do model sem custo.
     *
     * "itens" é o resumo legível do que a pesquisa encontrou em cada
     * categoria — exatamente o dado publicável que a geração recebe
     * (mesma extração), para o corretor conferir na tela.
     *
     * @return array{pesquisado: bool, categorias: array<int, array{chave: string, rotulo: string, tem_dados: bool, itens: string[]}>}
     */
    public static function statusEntorno(mixed $localizacao): array
    {
        $pesquisado = is_array($localizacao) && $localizacao !== [];
        $publicavel = $pesquisado ? self::extrairEntorno($localizacao) : [];

        $categorias = [];
        foreach (self::SECOES_ENTORNO as $chave => $rotulo) {
            $categorias[] = [
                'chave' => $chave,
                'rotulo' => $rotulo,
                'tem_dados' => array_key_exists($chave, $publicavel),
                'itens' => array_key_exists($chave, $publicavel) ? self::itensEntorno($chave, $publicavel[$chave]) : [],
            ];
        }

        return ['pesquisado' => $pesquisado, 'categorias' => $categorias];
    }

    private const ROTULOS_COMERCIOS = [
        'padarias' => ['padaria', 'padarias'],
        'farmacias' => ['farmácia', 'farmácias'],
        'mercados' => ['mercado', 'mercados'],
        'academias' => ['academia', 'academias'],
    ];

    /**
     * @return string[]
     */
    private static function itensEntorno(string $chave, mixed $dados): array
    {
        $comDistancia = function (string $nome, mixed $km): string {
            return is_numeric($km) ? $nome.' — '.number_format((float) $km, 1, ',', '').' km' : $nome;
        };

        if ($chave === 'vias_acesso') {
            $itens = array_values((array) ($dados['vias'] ?? []));
            if (isset($dados['estacao_metro']['nome'])) {
                $itens[] = $comDistancia('Metrô: '.$dados['estacao_metro']['nome'], $dados['estacao_metro']['distancia_km'] ?? null);
            }

            return $itens;
        }

        if ($chave === 'comercios') {
            $itens = [];
            foreach ((array) $dados as $tipo => $quantidade) {
                [$singular, $plural] = self::ROTULOS_COMERCIOS[$tipo] ?? [(string) $tipo, (string) $tipo];
                $itens[] = $quantidade.' '.((int) $quantidade === 1 ? $singular : $plural);
            }

            return $itens;
        }

        return array_map(fn (array $item) => $comDistancia($item['nome'], $item['distancia_km'] ?? null), (array) $dados);
    }

    /**
     * @return array<string, mixed>
     */
    private function entornoPublicavel(mixed $localizacao): array
    {
        return is_array($localizacao) ? self::extrairEntorno($localizacao) : [];
    }

    /**
     * Só categorias com pelo menos UM dado real. Nomes genéricos
     * ("Sem nome") e contagens zeradas nunca contam como dado.
     *
     * @param  array<string, mixed>  $localizacao
     * @return array<string, mixed>
     */
    private static function extrairEntorno(array $localizacao): array
    {
        $resultado = [];

        $vias = array_values(array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : '', (array) ($localizacao['vias_acesso'] ?? [])),
            fn (string $v) => $v !== ''
        ));
        $metro = $localizacao['metro'] ?? null;
        $metroValido = is_array($metro) && self::nomeValido($metro['nome'] ?? null) ? [
            'nome' => trim((string) $metro['nome']),
            'distancia_km' => $metro['distancia_km'] ?? null,
        ] : null;

        if ($vias !== [] || $metroValido !== null) {
            $resultado['vias_acesso'] = array_filter([
                'vias' => $vias,
                'estacao_metro' => $metroValido,
            ], fn ($v) => $v !== [] && $v !== null);
        }

        foreach (['shoppings', 'lazer', 'educacao'] as $chave) {
            $itens = array_values(array_filter(
                (array) ($localizacao[$chave] ?? []),
                fn ($item) => is_array($item) && self::nomeValido($item['nome'] ?? null)
            ));
            if ($itens !== []) {
                $resultado[$chave] = array_map(fn (array $i) => [
                    'nome' => trim((string) $i['nome']),
                    'distancia_km' => $i['distancia_km'] ?? null,
                ], $itens);
            }
        }

        $comercios = array_filter(
            (array) ($localizacao['comercios'] ?? []),
            fn ($quantidade) => is_numeric($quantidade) && (int) $quantidade > 0
        );
        if ($comercios !== []) {
            $resultado['comercios'] = array_map('intval', $comercios);
        }

        // Ordem oficial das seções.
        return array_replace(array_intersect_key(array_flip(array_keys(self::SECOES_ENTORNO)), $resultado), $resultado);
    }

    private static function nomeValido(mixed $nome): bool
    {
        if (! is_string($nome)) {
            return false;
        }
        $nome = trim($nome);

        return $nome !== '' && mb_strtolower($nome) !== 'sem nome';
    }

    /**
     * Lavabo marcado só é confiável se o número de banheiros comporta
     * suíte(s) (ou o banheiro social) + lavabo. Sem quantidade de
     * banheiros, não há como conferir — nunca é compatível.
     */
    private function lavaboCompativel(?int $suites, ?int $banheiros): bool
    {
        return $banheiros !== null && $banheiros >= max(1, (int) $suites) + 1;
    }

    /** O texto nega explicitamente o termo ("sem lavabo", "não possui área de serviço"). */
    private function negado(string $termo, string $texto): bool
    {
        return $texto !== '' && (bool) preg_match('/\b'.self::PREFIXO_NEGACAO.$termo.'/iu', $texto);
    }

    /** O texto cita o termo fora de qualquer negação explícita. */
    private function afirmado(string $termo, string $texto): bool
    {
        if ($texto === '') {
            return false;
        }
        $semNegacoes = (string) preg_replace('/\b'.self::PREFIXO_NEGACAO.$termo.'/iu', ' ', $texto);

        return (bool) preg_match('/\b'.$termo.'/iu', $semNegacoes);
    }

    /** Remove referências a fotos ("(visível na foto id=461)", "foto 12"). */
    public static function semIdDeFoto(string $texto): string
    {
        $texto = (string) preg_replace('/\s*\([^)]*\b(foto|id)\b[^)]*\d[^)]*\)/iu', '', $texto);
        $texto = (string) preg_replace(self::PADRAO_ID_FOTO, '', $texto);

        return trim((string) preg_replace('/\s{2,}/u', ' ', $texto), " \t\n\r\0\x0B,;.-");
    }

    /**
     * Decoração, detalhe técnico comum, narração de foto ou inferência —
     * nada disso ajuda o cliente a decidir pela visita.
     *
     * @param  string[]  $padroesInferencia
     */
    private function irrelevanteParaAnuncio(string $texto, array $padroesInferencia): bool
    {
        foreach ([...self::PADROES_DECORATIVOS, ...self::PADROES_TECNICOS_IRRELEVANTES, ...self::PADROES_NARRACAO_FOTO, ...$padroesInferencia] as $padrao) {
            if (preg_match($padrao, $texto)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mantém só itens que acrescentam um CONCEITO ainda não coberto
     * (ValidadorDescricaoService::CONCEITOS), priorizando os que cobrem
     * mais conceitos de uma vez. Itens sem conceito conhecido entram até
     * o limite.
     *
     * @template T of string|array{item: string}
     *
     * @param  array<int, T>  $itens
     * @param  string[]  $jaCobertos  textos cujos conceitos já foram ditos
     * @return array<int, T>
     */
    private function limitarPorConceito(array $itens, int $limite, array $jaCobertos = []): array
    {
        $conceitosDe = function (string $texto): array {
            $conceitos = [];
            foreach (ValidadorDescricaoService::CONCEITOS as $conceito => $padrao) {
                if (preg_match($padrao, $texto)) {
                    $conceitos[] = $conceito;
                }
            }

            return $conceitos;
        };

        $cobertos = [];
        foreach ($jaCobertos as $texto) {
            array_push($cobertos, ...$conceitosDe($texto));
        }

        $comConceitos = array_map(fn ($item) => [$item, $conceitosDe(is_array($item) ? $item['item'] : $item)], $itens);
        // Ordenação estável: mais conceitos primeiro.
        $indices = array_keys($comConceitos);
        usort($indices, fn ($a, $b) => [count($comConceitos[$b][1]), $a] <=> [count($comConceitos[$a][1]), $b]);

        $mantidos = [];
        foreach ($indices as $i) {
            [$item, $conceitos] = $comConceitos[$i];
            if ($conceitos !== [] && array_diff($conceitos, $cobertos) === []) {
                continue;
            }
            array_push($cobertos, ...$conceitos);
            $mantidos[$i] = $item;
            if (count($mantidos) >= $limite) {
                break;
            }
        }
        ksort($mantidos);

        return array_values($mantidos);
    }

    /**
     * Valores mensuráveis do script oficial (rótulos, texto do PET, limite
     * de metragem) — mesmo arquivo lido pelo Motor.
     *
     * @return array<string, mixed>
     */
    public static function parametrosScript(): array
    {
        static $parametros = null;

        return $parametros ??= json_decode((string) file_get_contents(resource_path('prompts/script_oficial_parametros.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Condição de mobília efetiva: 'mobiliado', 'semimobiliado',
     * 'sem_mobilia' ou null (desconhecida).
     *
     *  1. condicao_mobilia (escolha do corretor na tela) — sempre vence;
     *  2. registro antigo sem condição: texto do corretor com
     *     "semimobiliado"/"semi mobiliado"/"parcialmente mobiliado" (a
     *     extração antiga gravava semi como mobiliado = true);
     *  3. booleano legado mobiliado = true → mobiliado. mobiliado = false
     *     NUNCA vira "sem mobília" (pode ter sido um semimobiliado).
     *
     * Armários, guarda-roupas e marcenaria NUNCA definem a condição; a
     * análise fotográfica nunca define a condição.
     */
    public static function condicaoMobiliaDe(ImovelStaging $imovel): ?string
    {
        if (in_array($imovel->condicao_mobilia, ImovelStaging::CONDICOES_MOBILIA, true)) {
            return $imovel->condicao_mobilia;
        }

        $texto = mb_strtolower(implode(' | ', [
            ...array_map(fn ($v) => is_string($v) ? $v : '', (array) ($imovel->diferenciais_outros ?? [])),
            (string) $imovel->observacoes_corretor,
        ]));

        if (preg_match(self::PADRAO_SEMIMOBILIADO, $texto) || preg_match('/\bparcialmente\s+mobiliad[oa]s?\b/iu', $texto)) {
            return 'semimobiliado';
        }

        return $imovel->mobiliado === true ? 'mobiliado' : null;
    }

    /**
     * Piscina, academia e churrasqueira: quais estão CONFIRMADAS como área
     * comum do condomínio, e quais foram citadas como externas
     * (estabelecimento próximo) ou privativas (sacada/varanda da unidade).
     *
     * Fontes, na hierarquia: texto do corretor (sem notas internas), dado
     * estruturado (diferenciais piscina/churrasqueira) e análise de fotos
     * de ALTA confiança — descrição que situa o item na área comum
     * ("piscina do condomínio") sem marca de incerteza. Menção do corretor
     * como externa/privativa vence o dado estruturado. A marcação
     * estruturada também NÃO confirma quando o item veio da análise de
     * fotos (a tela grava a união fala + fotos nos diferenciais), o
     * corretor não o cita e as próprias fotos o situam na unidade ou fora
     * do condomínio (ex.: "churrasqueira na varanda").
     *
     * @param  string[]  $diferenciaisCorretor
     * @param  string[]  $textosCorretor
     * @param  string[]  $textosFotos
     * @return array{confirmados: array<string, string>, externos: string[], privativos: string[], adicionais: string[]}
     */
    private function lazerCondominio(ImovelStaging $imovel, array $diferenciaisCorretor, array $textosCorretor, array $textosFotos): array
    {
        $confirmados = [];
        $externos = [];
        $privativos = [];
        $privativosCorretor = [];

        if ($imovel->em_condominio === false) {
            return ['confirmados' => [], 'externos' => [], 'privativos' => [], 'privativos_corretor' => [], 'adicionais' => [], 'com_fonte' => []];
        }

        $clausulasCorretor = $this->clausulasSemNotaInterna($textosCorretor);
        $clausulasFotos = $this->clausulasSemNotaInterna(array_map(fn (string $t) => $this->semIdDeFoto($t), $textosFotos));

        foreach (self::PADROES_LAZER_ESSENCIAL as $item => $termo) {
            $situacaoCorretor = $this->situacaoLazer($termo, $clausulasCorretor, false);
            if ($situacaoCorretor === 'condominio') {
                $confirmados[$item] = 'corretor';
            } elseif ($situacaoCorretor === null && in_array($item, $diferenciaisCorretor, true)
                && ! $this->marcacaoContestadaPelasFotos($item, $termo, (array) ($imovel->diferenciais_fotos ?? []), $clausulasFotos)) {
                $confirmados[$item] = 'estruturado';
            } elseif ($situacaoCorretor === null && $this->situacaoLazer($termo, $clausulasFotos, true) === 'condominio') {
                $confirmados[$item] = 'fotos';
            }

            foreach ([...$clausulasCorretor, ...$clausulasFotos] as $clausula) {
                $situacao = $this->situacaoLazer($termo, [$clausula], false);
                if ($situacao === 'externo') {
                    $externos[$item] = $item;
                } elseif ($situacao === 'privativo') {
                    $privativos[$item] = $item;
                    // Script §6: a foto não comprova que o item é da
                    // unidade — só o corretor confirma posse privativa.
                    if (in_array($clausula, $clausulasCorretor, true)) {
                        $privativosCorretor[$item] = $item;
                    }
                }
            }
        }

        // Itens essenciais com ALGUMA fonte (corretor fora de nota interna,
        // marcação estruturada ou fotos). Sem nenhuma fonte — só numa nota
        // interna ou inventado — o item não existe para o anúncio.
        $textoFontes = mb_strtolower(implode(' | ', [
            ...$clausulasCorretor,
            ...$clausulasFotos,
            ...array_map('strval', $diferenciaisCorretor),
            ...array_map('strval', (array) ($imovel->diferenciais_fotos ?? [])),
            // Observações brutas das fotos: o filtro de ruído (marca, cor...)
            // não apaga a existência do item.
            ...$this->textos($imovel->observacoes_visuais ?? []),
            ...$this->textos($imovel->diferenciais_outros_fotos ?? []),
        ]));
        $comFonte = [];
        foreach (self::PADROES_LAZER_ESSENCIAL as $item => $termo) {
            if (isset($confirmados[$item]) || preg_match('/'.$termo.'/iu', $textoFontes)) {
                $comFonte[] = $item;
            }
        }

        // Adicionais (nunca substituem os três essenciais).
        $adicionais = [];
        $textoAdicionais = mb_strtolower(implode(' | ', [
            ...$clausulasCorretor,
            ...$this->textos($imovel->diferenciais_outros_fotos ?? []),
        ]));
        foreach (self::PADROES_LAZER_ADICIONAL as $rotulo => $padrao) {
            if ($this->corresponde($padrao, $textoAdicionais)) {
                $adicionais[] = $rotulo;
            }
        }

        $ordenados = [];
        foreach (self::LAZER_ESSENCIAL as $item) {
            if (isset($confirmados[$item])) {
                $ordenados[$item] = $confirmados[$item];
            }
        }

        return [
            'confirmados' => $ordenados,
            'externos' => array_values($externos),
            'privativos' => array_values($privativos),
            'privativos_corretor' => array_values($privativosCorretor),
            'adicionais' => $adicionais,
            'com_fonte' => $comFonte,
        ];
    }

    /**
     * Situação de um item de lazer nas cláusulas: 'condominio' (citado
     * como área comum), 'externo', 'privativo', 'negado' ou null (não
     * citado). Para fotos ($exigirAreaComum), só vale como condomínio a
     * descrição que situa o item na área comum e sem marca de incerteza.
     *
     * @param  string[]  $clausulas
     */
    private function situacaoLazer(string $termo, array $clausulas, bool $exigirAreaComum): ?string
    {
        $resultado = null;
        foreach ($clausulas as $clausula) {
            $clausula = mb_strtolower($clausula);
            if (! preg_match('/'.$termo.'/iu', $clausula)) {
                continue;
            }
            if (preg_match('/\b'.self::PREFIXO_NEGACAO.'(\p{L}+\s+){0,2}?'.$termo.'/iu', $clausula)) {
                $resultado ??= 'negado';

                continue;
            }
            if ($this->lazerExterno($termo, $clausula)) {
                $resultado = $resultado === 'condominio' ? 'condominio' : 'externo';

                continue;
            }
            if ($this->lazerPrivativo($termo, $clausula)) {
                $resultado = $resultado === 'condominio' ? 'condominio' : 'privativo';

                continue;
            }
            if ($exigirAreaComum && (! preg_match(self::PADRAO_AREA_COMUM, $clausula) || preg_match(self::PADRAO_INCERTEZA_FOTO, $clausula))) {
                continue;
            }

            return 'condominio';
        }

        return $resultado;
    }

    /**
     * Item marcado nos diferenciais que também foi detectado pelas fotos,
     * e que as fotos situam como da unidade ou externo — a marcação é eco
     * da análise fotográfica, não confirmação de área comum.
     *
     * @param  string[]  $diferenciaisFotos
     * @param  string[]  $clausulasFotos
     */
    private function marcacaoContestadaPelasFotos(string $item, string $termo, array $diferenciaisFotos, array $clausulasFotos): bool
    {
        if (! in_array($item, $diferenciaisFotos, true)) {
            return false;
        }
        $foraDaAreaComum = false;
        foreach ($clausulasFotos as $clausula) {
            if (! preg_match('/'.$termo.'/iu', $clausula)) {
                continue;
            }
            if (preg_match(self::PADRAO_AREA_COMUM, $clausula)) {
                return false;
            }
            $foraDaAreaComum = $foraDaAreaComum
                || in_array($this->situacaoLazer($termo, [$clausula], false), ['privativo', 'externo'], true);
        }

        return $foraDaAreaComum;
    }

    /** "academia ao lado", "perto de academia", "Smart Fit a 200 m". */
    private function lazerExterno(string $termo, string $clausula): bool
    {
        $marcador = '(pr[oó]xim[oa]s?|perto|ao\s+lado|em\s+frente|vizinh\p{L}*|na\s+(rua|avenida|regi[aã]o|esquina|quadra)|no\s+bairro|nas\s+proximidades|a\s+\d+\s*(m|metros|km|min\p{L}*)\b|a\s+poucos\s+(metros|minutos|passos)|externa?s?|fora\s+do\s+condom[ií]nio)';

        return (bool) preg_match('/'.$termo.'\s+(\p{L}+\s+){0,2}?'.$marcador.'/iu', $clausula)
            || (bool) preg_match('/'.$marcador.'\s+(\p{L}+\s+){0,3}?'.$termo.'/iu', $clausula)
            || (str_contains($termo, 'academia') && (bool) preg_match(self::PADRAO_REDES_ACADEMIA, $clausula));
    }

    /** "churrasqueira na varanda", "sacada gourmet com churrasqueira", "piscina privativa". */
    private function lazerPrivativo(string $termo, string $clausula): bool
    {
        $local = '(sacada|varanda|terra[cç]o|quintal|unidade|apartamento|cobertura|casa)';

        return (bool) preg_match('/'.$termo.'\s+(\p{L}+\s+){0,1}?(na|da|no|do|em)\s+'.$local.'\b/iu', $clausula)
            || (bool) preg_match('/\b(sacada|varanda|terra[cç]o|quintal)\s+(gourmet\s+)?(com|e|possui|tem)\s+(\p{L}+\s+){0,1}?'.$termo.'/iu', $clausula)
            || (bool) preg_match('/'.$termo.'\s+privativ/iu', $clausula);
    }

    /**
     * Trechos do texto do corretor que descrevem localização/acesso
     * ("a poucos metros do metrô"). Notas internas são ignoradas. O texto
     * é preservado como o corretor escreveu — nada de distância, estação
     * ou tempo de caminhada é acrescentado.
     *
     * @param  string[]  $textos
     * @return string[]
     */
    private function localizacaoCorretor(array $textos): array
    {
        $trechos = [];
        foreach ($this->clausulasSemNotaInterna($textos) as $clausula) {
            if (preg_match(self::PADRAO_LOCALIZACAO_CORRETOR, $clausula)) {
                $trechos[mb_strtolower($clausula)] = $clausula;
            }
        }

        return array_values($trechos);
    }

    /**
     * Quebra textos do corretor em cláusulas (por frase, ponto e vírgula
     * ou quebra de linha) e descarta notas internas ("ATENÇÃO: verificar
     * ... antes de publicar").
     *
     * @param  string[]  $textos
     * @return string[]
     */
    public function clausulasSemNotaInterna(array $textos): array
    {
        $clausulas = [];
        foreach ($textos as $texto) {
            foreach (preg_split('/(?<=[.!?;])\s+|\n+|\s*\|\s*/u', trim((string) $texto)) ?: [] as $clausula) {
                $clausula = trim($clausula, " \t\n\r\0\x0B.;,");
                if ($clausula !== '' && ! preg_match(self::PADRAO_NOTA_INTERNA, $clausula)) {
                    $clausulas[] = $clausula;
                }
            }
        }

        return $clausulas;
    }

    /**
     * @return int[]
     */
    public static function numerosCitados(string $padrao, string $texto): array
    {
        if (! preg_match_all($padrao, $texto, $matches)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($n) => self::paraInteiro($n), $matches[1]), fn ($n) => $n !== null));
    }

    public static function paraInteiro(string $numero): ?int
    {
        $numero = mb_strtolower(trim($numero));
        if (ctype_digit($numero)) {
            return (int) $numero;
        }

        return match ($numero) {
            'um', 'uma' => 1,
            'dois', 'duas' => 2,
            'três', 'tres' => 3,
            'quatro' => 4,
            'cinco' => 5,
            default => null,
        };
    }

    private function inteiroOuNull(mixed $valor): ?int
    {
        return is_numeric($valor) ? (int) $valor : null;
    }

    /**
     * @return string[]
     */
    private function textos(mixed $lista): array
    {
        return array_values(array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : '', (array) $lista),
            fn (string $v) => $v !== ''
        ));
    }

    private function corresponde(string $padrao, string $texto): bool
    {
        return $texto !== '' && (bool) preg_match($padrao, $texto);
    }

    /**
     * @return array{codigo: string, mensagem: string, bloqueante: bool, campo: string}
     */
    private function contradicao(string $codigo, string $mensagem, bool $bloqueante, string $campo): array
    {
        return ['codigo' => $codigo, 'mensagem' => $mensagem, 'bloqueante' => $bloqueante, 'campo' => $campo];
    }
}
