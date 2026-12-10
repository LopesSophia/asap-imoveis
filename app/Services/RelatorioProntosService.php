<?php

namespace App\Services;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingLink;
use App\Support\RegraFotosImovel;

/**
 * Relatório final na ordem do formulário do Prontos — fonte ÚNICA da tela
 * final e do cadastro-prontos.txt do ZIP (texto() só formata o mesmo array).
 *
 * Estrutura: etapas → blocos → linhas → campos. Dentro de cada linha, os
 * campos seguem da esquerda para a direita, como no formulário.
 *
 * Cada campo diz ao corretor o que fazer:
 *  - valor + copiar: há um valor real para colar ("Copiar valor");
 *  - acao: a opção exata a marcar/selecionar, ou "Preencher no Prontos"
 *    quando o ASAP não tem o dado (nunca inventa valor).
 *
 * Nunca exporta material interno: observações da análise fotográfica,
 * notas do corretor e dados do proprietário que o ASAP não guarda.
 */
class RelatorioProntosService
{
    public const PREENCHER = 'Preencher no Prontos';

    private const TIPOS_IMOVEL = [
        'apartamento' => 'Apartamento',
        'casa' => 'Casa',
        'terreno' => 'Terreno',
        'comercial' => 'Comercial',
        'cobertura' => 'Cobertura',
    ];

    private const UTILIZACOES = ['residencial' => 'Residencial', 'comercial' => 'Comercial'];

    /**
     * Caixas de "opções do imóvel", na ordem do formulário do Prontos (mesma
     * lista fechada da tela de diferenciais). Serviços é opção do imóvel.
     * Portaria e Churrasqueira existem aqui E em Detalhes do Condomínio:
     * cada uma é marcada só no bloco que o dado confirma. Piscina não é
     * opção do imóvel: vai em Detalhes do Condomínio (Piscina adulto descoberta).
     */
    public const OPCOES_IMOVEL = [
        'armario_embutido' => 'Armário embutido',
        'cozinha_mobiliada' => 'Cozinha mobiliada',
        'portaria' => 'Portaria',
        'lavabo' => 'Lavabo',
        'churrasqueira' => 'Churrasqueira',
        'garagem' => 'Garagem',
        'quintal' => 'Quintal',
        'dependencia_empregados' => 'Dependência de empregados',
        'servicos' => 'Serviços',
        'cozinha_americana' => 'Cozinha americana',
    ];

    /** Opções que o Prontos tem nos dois blocos (imóvel e condomínio). */
    public const OPCOES_NOS_DOIS_BLOCOS = ['portaria', 'churrasqueira'];

    public const PISCINA_CONDOMINIO = 'Piscina adulto descoberta';

    public const CONFIRA = 'Confira no Prontos';

    public const PREENCHIMENTO_CORRETOR = 'Preenchimento pelo corretor no Prontos';

    /** Itens livres (diferenciais "outros") reconhecidos como do condomínio. */
    private const PADRAO_ITEM_CONDOMINIO = '/\b(academia|fitness|sal[aã]o\s+de\s+(festas?|jogos)|playground|brinquedoteca|quadra|piscina\s+(do\s+condom|coletiva|aquecida\s+do)|sauna|espa[cç]o\s+gourmet|churrasqueira\s+(do\s+condom|coletiva)|portaria|seguran[cç]a|elevador|coworking|biciclet[aá]rio|pet\s*(place|care)|lavanderia\s+coletiva|[aá]rea\s+verde|jardim\s+do\s+condom|condom[ií]nio|gerador|zelador|vaga\s+de\s+visitantes|sal[aã]o\s+de\s+beleza|spa|cinema|espa[cç]o\s+kids|redário|deck|mini\s*mercado)\b/iu';

    public function __construct(private readonly PacoteProntosService $pacote) {}

    /**
     * @return array{etapas: array<int, array<string, mixed>>, fotos: array<string, mixed>}
     */
    public function montar(ImovelStaging $imovel): array
    {
        $fotos = $this->fotos($imovel);

        return [
            'etapas' => [
                $this->etapa(1, 'Captação', [
                    $this->blocoIdentificacao($imovel),
                    $this->blocoLocalizacao($imovel),
                    $this->blocoMedidas($imovel),
                    $this->blocoCaracteristicasNumericas($imovel),
                    $this->blocoNegocio($imovel),
                    $this->blocoAdicionais($imovel),
                    $this->blocoProprietario(),
                ]),
                $this->etapa(2, 'Características', [$this->blocoCaracteristicas($imovel)]),
                $this->etapa(3, 'Sites', [
                    $this->blocoTextosSite($imovel),
                    $this->blocoFotos($fotos),
                    $this->blocoLinks($imovel, ImovelStagingLink::DESTINO_VIDEOS, 'Vídeos', 'Nenhum vídeo selecionado para este imóvel.'),
                    $this->blocoLinks($imovel, ImovelStagingLink::DESTINO_TOUR, 'Tour Virtual', 'Nenhum tour virtual selecionado para este imóvel.'),
                    $this->blocoAnexos($imovel),
                ]),
                // Sem dados no ASAP: só o aviso, na tela e no TXT.
                $this->etapaSoCorretor(4, 'Profissionais'),
                $this->etapaSoCorretor(5, 'Outras Informações'),
            ],
            'fotos' => $fotos,
        ];
    }

    /** cadastro-prontos.txt: o mesmo relatório, linha a linha, na mesma ordem da tela. */
    public function texto(array $relatorio): string
    {
        $saida = ['CADASTRO PARA O PRONTOS — siga de cima para baixo; em cada linha, da esquerda para a direita.'];

        foreach ($relatorio['etapas'] as $etapa) {
            $saida[] = '';
            $saida[] = "{$etapa['numero']}. ".mb_strtoupper($etapa['titulo']);
            if (! empty($etapa['aviso'])) {
                $saida[] = $etapa['aviso'];
            }
            foreach ($etapa['blocos'] as $bloco) {
                $saida[] = '';
                $saida[] = "[{$bloco['titulo']}]";
                foreach ($bloco['linhas'] as $linha) {
                    foreach ($linha as $campo) {
                        $saida[] = $this->linhaTexto($campo);
                    }
                }
            }
        }

        return implode("\n", $saida)."\n";
    }

    private function linhaTexto(array $campo): string
    {
        $valor = $campo['valor'];
        $acao = $campo['acao'];

        if ($valor !== null && str_contains($valor, "\n")) {
            return "{$campo['rotulo']}:".($acao ? " ({$acao})" : '')."\n{$valor}";
        }
        if ($valor !== null) {
            return "{$campo['rotulo']}: {$valor}".($acao ? " ({$acao})" : '');
        }

        return "{$campo['rotulo']}: {$acao}";
    }

    // ---------------------------------------------------------------- Captação

    private function blocoIdentificacao(ImovelStaging $i): array
    {
        $tipo = self::TIPOS_IMOVEL[$i->tipo_imovel] ?? null;
        $subtipo = RegraFotosImovel::rotuloSubtipo($i->subtipo_imovel);

        return $this->bloco('Identificação', [[
            $this->campoTexto('CEP', $i->cep),
            $tipo
                ? $this->campo('Tipo de imóvel', 'selecao', $tipo, acao: 'Selecione esta opção'.($subtipo ? " (subtipo no ASAP: {$subtipo})" : ''))
                : $this->campo('Tipo de imóvel', 'selecao', acao: self::PREENCHER),
            ($u = self::UTILIZACOES[$i->utilizacao] ?? null)
                ? $this->campo('Utilização', 'selecao', $u, acao: 'Selecione esta opção')
                : $this->campo('Utilização', 'selecao', acao: self::PREENCHER),
            $this->campoCondominioIdentificacao($i),
        ]]);
    }

    private function campoCondominioIdentificacao(ImovelStaging $i): array
    {
        $nome = $this->limpo($i->nome_edificio);

        if ($i->em_condominio === false) {
            return $this->campo('Condomínio', 'selecao', acao: 'Deixe em branco (o imóvel não está em condomínio)');
        }
        if ($nome !== null) {
            return $this->campo('Condomínio', 'selecao', $nome, $nome, 'Busque e selecione este condomínio');
        }

        return $this->campo('Condomínio', 'selecao', acao: self::PREENCHER.($i->em_condominio ? ' (está em condomínio, mas o nome não foi informado)' : ''));
    }

    private function blocoLocalizacao(ImovelStaging $i): array
    {
        $unidade = $this->unidadeDoComplemento($i->complemento);
        $semNumero = (bool) $i->sem_numero;

        return $this->bloco('Localização', [
            [
                ($uf = $this->limpo($i->estado)) ? $this->campo('Estado', 'selecao', mb_strtoupper($uf), acao: 'Selecione esta opção') : $this->campo('Estado', 'selecao', acao: self::PREENCHER),
                $this->campoTexto('Cidade', $i->cidade),
                $this->campoTexto('Bairro', $i->bairro),
            ],
            [
                $this->campo('Zona de Valor', 'selecao', acao: self::PREENCHER),
                $this->campo('Zona valor para site', 'selecao', acao: self::PREENCHER),
            ],
            [
                $this->campoTexto('Logradouro', $i->logradouro),
                $semNumero
                    ? $this->campo('Número', 'texto', acao: 'Deixe em branco')
                    : $this->campoTexto('Número', $i->numero),
                $this->campo('Sem número', 'caixa', acao: $semNumero ? 'Marque' : 'Deixe desmarcado'),
            ],
            [
                $this->campo('Torre Única?', 'alternancia', acao: self::PREENCHER),
                $this->campo('Torre', 'texto', acao: self::PREENCHER),
                $this->campoTexto('Andar', $i->andar),
                $unidade !== null
                    ? $this->campo('Unidade', 'texto', $unidade, $unidade, 'Confira: tirado do complemento "'.$this->limpo($i->complemento).'"')
                    : $this->campo('Unidade', 'texto', acao: self::PREENCHER),
                ($c = $this->limpo($i->complemento)) !== null
                    ? $this->campo('Complemento', 'texto', $c, $c)
                    : $this->campo('Complemento', 'texto', acao: 'Deixe em branco'),
            ],
        ]);
    }

    private function blocoMedidas(ImovelStaging $i): array
    {
        return $this->bloco('Medidas', [[
            $this->numero('Área útil', $i->metragem, ' m²'),
            $this->numero('Área total', $i->area_total, ' m²'),
        ]]);
    }

    private function blocoCaracteristicasNumericas(ImovelStaging $i): array
    {
        return $this->bloco('Características', [[
            $this->numero('Dormitórios', $i->quartos),
            $this->numero('Suítes', $i->suites),
            $this->numero('Banheiros', $i->banheiros),
            $this->numero('Vagas', $i->vagas),
            $this->numero('Salas', $i->salas),
        ]]);
    }

    private function blocoNegocio(ImovelStaging $i): array
    {
        $venda = in_array($i->negociacao, ['venda', 'venda_e_locacao'], true);
        $locacao = in_array($i->negociacao, ['locacao', 'venda_e_locacao'], true);
        $definida = $i->negociacao !== null && $i->negociacao !== '';

        $linhas = [[
            $this->campo('Vender', 'alternancia', acao: ! $definida ? self::PREENCHER : ($venda ? 'Ative' : 'Deixe desativado')),
        ]];

        if ($venda) {
            $linhas[] = [$this->moeda('Valor', $i->valor)];
            $linhas[] = [
                $this->campo('Possui Renda', 'caixa', acao: self::PREENCHER),
                $this->campo('Aceita Permuta', 'caixa', acao: self::PREENCHER),
            ];
            $linhas[] = [
                $this->campo('Aceita Valor Diferenciado', 'caixa', acao: self::PREENCHER),
                $this->campo('Aceita Parcelamento', 'caixa', acao: self::PREENCHER),
            ];
            $linhas[] = [$this->campo('Valor da Renda', 'moeda', acao: self::PREENCHER.' (só se Possui Renda estiver marcado)')];
            $linhas[] = [$this->campo('Detalhes', 'area_texto', acao: self::PREENCHER)];
            $linhas[] = [$this->campo('Comissão (%)', 'numero', acao: self::PREENCHER)];
        }

        $linhas[] = [
            $this->campo('Alugar', 'alternancia', acao: ! $definida ? self::PREENCHER : ($locacao ? 'Ative' : 'Deixe desativado')),
        ];

        if ($locacao) {
            // Só locação: o valor único do cadastro é o da locação.
            $linhas[] = [$this->moeda('Valor da locação', $i->negociacao === 'locacao' ? $i->valor : $i->valor_locacao)];
        }

        return $this->bloco('Tipo de Negócio', $linhas);
    }

    private function blocoAdicionais(ImovelStaging $i): array
    {
        return $this->bloco('Informações Adicionais', [[
            $this->campoValorCondominio($i),
            $this->campoIptuMensal($i),
            $this->campo('Isenção IPTU', 'caixa', acao: $i->iptu_isento ? 'Marque' : 'Deixe desmarcado'),
            $this->campoTexto('Chaves', $i->chaves),
            $this->campoTexto('Ano de Construção', $i->ano_construcao),
        ]]);
    }

    private function campoValorCondominio(ImovelStaging $i): array
    {
        if ($i->condominio !== null) {
            return $this->moeda('Condomínio', $i->condominio);
        }
        if ($i->condominio_situacao === 'isento') {
            return $this->campo('Condomínio', 'moeda', acao: 'Deixe em branco (isento)');
        }
        if ($i->em_condominio === false) {
            return $this->campo('Condomínio', 'moeda', acao: 'Deixe em branco (não está em condomínio)');
        }

        return $this->campo('Condomínio', 'moeda', acao: self::PREENCHER);
    }

    private function campoIptuMensal(ImovelStaging $i): array
    {
        if ($i->iptu_isento) {
            return $this->campo('IPTU Mensal', 'moeda', acao: 'Deixe em branco (isento)');
        }
        if ($i->iptu === null) {
            return $this->campo('IPTU Mensal', 'moeda', acao: self::PREENCHER);
        }
        if ($i->iptu_periodicidade === 'anual') {
            $mensal = round((float) $i->iptu / 12, 2);

            return $this->campo('IPTU Mensal', 'moeda', 'R$ '.$this->dinheiro($mensal), $this->dinheiro($mensal), 'IPTU anual de R$ '.$this->dinheiro((float) $i->iptu).' ÷ 12');
        }

        $campo = $this->moeda('IPTU Mensal', $i->iptu);
        // Só o IPTU identificado como anual é dividido por 12; sem
        // periodicidade, o valor vai como está, com aviso para conferir.
        if ($i->iptu_periodicidade !== 'mensal') {
            $campo['acao'] = 'Periodicidade não informada no ASAP: confira se este valor é mensal (não foi dividido por 12)';
        }

        return $campo;
    }

    private function blocoProprietario(): array
    {
        // O ASAP não guarda dados do proprietário: nada a copiar.
        return $this->bloco('Proprietário', [[
            $this->campo('Nome', 'texto', acao: self::PREENCHER),
            $this->campo('E-mail', 'texto', acao: self::PREENCHER),
            $this->campo('Telefone', 'texto', acao: self::PREENCHER),
        ]]);
    }

    // ---------------------------------------------------------- Características

    private function blocoCaracteristicas(ImovelStaging $i): array
    {
        $selecionados = $i->diferenciais_uniao ?? [];
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($i);
        // Itens livres JÁ filtrados pela consolidação de fatos (a mesma da
        // descrição): sem observação bruta da análise, id de foto, detalhe
        // técnico ou posse não comprovada.
        $outros = collect($fatos['diferenciais_outros'] ?? [])
            ->map(fn ($d) => trim((string) (is_array($d) ? ($d['item'] ?? '') : $d)))
            ->filter()->unique()->values();
        $local = $this->localDasOpcoesNosDoisBlocos($i, $selecionados, $outros, $fatos['lazer_condominio'] ?? []);
        $piscina = $this->piscina($i, $selecionados, $outros, $fatos['lazer_condominio'] ?? []);

        // Itens livres já representados por uma caixa não se repetem na lista.
        $representado = '/\b(portaria|churrasqueiras?|piscinas?)\b/iu';
        $outrosCondominio = $outros->filter(fn ($t) => preg_match(self::PADRAO_ITEM_CONDOMINIO, $t) && ! preg_match($representado, $t))->values();
        $outrosImovel = $outros->reject(fn ($t) => preg_match(self::PADRAO_ITEM_CONDOMINIO, $t) || preg_match($representado, $t))->values();
        if ($piscina === 'imovel') {
            $outrosImovel->push('piscina privativa');
        }

        $linhas = [
            [$this->campoReformado($i)],
            [$this->campoMobiliado($i)],
        ];

        $marcar = [];
        foreach (self::OPCOES_IMOVEL as $chave => $rotulo) {
            if (in_array($chave, self::OPCOES_NOS_DOIS_BLOCOS, true)) {
                if (in_array('imovel', $local[$chave], true)) {
                    $marcar[] = $this->campo($rotulo, 'caixa', acao: 'Marque');
                } elseif (in_array('confira', $local[$chave], true)) {
                    $marcar[] = $this->campo($rotulo, 'caixa', acao: self::CONFIRA.': o cadastro não diz se é do imóvel ou do condomínio; marque só no bloco certo');
                }
            } elseif (in_array($chave, $selecionados, true)) {
                $marcar[] = $this->campo($rotulo, 'caixa', acao: 'Marque');
            }
        }
        $marcar[] = $this->campo($marcar === [] ? 'Opções do imóvel' : 'Demais opções do imóvel', 'caixa', acao: 'Deixe desmarcadas');
        $linhas[] = $marcar;

        if ($outrosImovel->isNotEmpty()) {
            $lista = $outrosImovel->implode(', ');
            $linhas[] = [$this->campo('Outros itens do imóvel', 'texto', $lista, null, 'Marque a opção correspondente, se existir no formulário')];
        }

        $linhas[] = $this->linhaDetalhesCondominio($i, $local, $piscina, $outrosCondominio);
        $linhas[] = [$this->campo('Tags', 'lista', acao: self::PREENCHER)];
        // Observações do corretor e da análise são internas: não vão para o Texto interno.
        $linhas[] = [$this->campo('Texto interno', 'area_texto', acao: self::PREENCHER.' (o ASAP não tem conteúdo destinado a este campo)')];

        return $this->bloco('Características', $linhas);
    }

    /**
     * Onde Portaria e Churrasqueira estão confirmadas: 'imovel', 'condominio'
     * (podem ser as duas, se cada uma tiver o seu dado) ou 'confira' quando
     * só a caixa foi marcada, sem dizer de quem é.
     *
     * @return array<string, array<int, string>>
     */
    private function localDasOpcoesNosDoisBlocos(ImovelStaging $i, array $selecionados, $outros, array $lazer): array
    {
        $local = [];
        foreach (self::OPCOES_NOS_DOIS_BLOCOS as $chave) {
            $termo = $chave === 'portaria' ? '/\bportarias?\b/iu' : '/'.ConsolidacaoFatosImovelService::PADROES_LAZER_ESSENCIAL['churrasqueira'].'/iu';
            $onde = [];
            if ($i->em_condominio !== false) {
                $fonte = $lazer['confirmados'][$chave] ?? null;
                if (in_array($fonte, ['corretor', 'fotos'], true)
                    || $outros->contains(fn ($t) => preg_match($termo, $t) && preg_match(self::PADRAO_ITEM_CONDOMINIO, $t) && ($chave === 'portaria' || ! preg_match('/\b(privativ|da\s+unidade|do\s+apartamento|na\s+varanda|da\s+casa)/iu', $t)))) {
                    $onde[] = 'condominio';
                }
            }
            if (in_array($chave, $lazer['privativos_corretor'] ?? [], true)
                || ($i->em_condominio === false && (in_array($chave, $selecionados, true) || $outros->contains(fn ($t) => preg_match($termo, $t))))
                || $outros->contains(fn ($t) => preg_match($termo, $t) && preg_match('/\b(privativ|da\s+unidade|do\s+apartamento|na\s+varanda|da\s+casa)/iu', $t))) {
                $onde[] = 'imovel';
            }
            if ($onde === [] && (in_array($chave, $selecionados, true) || isset($lazer['confirmados'][$chave]) || $outros->contains(fn ($t) => preg_match($termo, $t)))) {
                $onde[] = 'confira';
            }
            $local[$chave] = array_values(array_unique($onde));
        }

        return $local;
    }

    /**
     * Piscina: 'adulto_descoberta' (o cadastro diz o tipo), 'confira' (só
     * "piscina"), 'imovel' (privativa confirmada pelo corretor) ou null.
     */
    private function piscina(ImovelStaging $i, array $selecionados, $outros, array $lazer): ?string
    {
        $citada = in_array('piscina', $selecionados, true) || isset($lazer['confirmados']['piscina'])
            || $outros->contains(fn ($t) => preg_match('/\bpiscinas?\b/iu', $t));
        if (! $citada) {
            return null;
        }
        if (in_array('piscina', $lazer['privativos_corretor'] ?? [], true) || $i->em_condominio === false) {
            return 'imovel';
        }
        $tipo = $outros->contains(fn ($t) => preg_match('/\bpiscinas?\b/iu', $t) && preg_match('/\badult[oa]s?\b/iu', $t) && preg_match('/\bdescobert[oa]s?\b/iu', $t));

        return $tipo ? 'adulto_descoberta' : 'confira';
    }

    private function linhaDetalhesCondominio(ImovelStaging $i, array $local, ?string $piscina, $outrosCondominio): array
    {
        $prefixo = 'Detalhes do Condomínio › ';
        $campos = [];
        foreach (self::OPCOES_NOS_DOIS_BLOCOS as $chave) {
            if (in_array('condominio', $local[$chave], true)) {
                $campos[] = $this->campo($prefixo.self::OPCOES_IMOVEL[$chave], 'caixa', acao: 'Marque');
            }
        }
        if ($piscina === 'adulto_descoberta') {
            $campos[] = $this->campo($prefixo.self::PISCINA_CONDOMINIO, 'caixa', acao: 'Marque');
        } elseif ($piscina === 'confira') {
            $campos[] = $this->campo($prefixo.'Piscina', 'caixa', acao: self::CONFIRA.': o cadastro só diz "Piscina"; confirme o tipo (ex.: '.self::PISCINA_CONDOMINIO.') e marque a opção certa');
        }
        if ($outrosCondominio->isNotEmpty()) {
            $lista = $outrosCondominio->implode(', ');
            $campos[] = $this->campo($prefixo.'Outros itens', 'lista', $lista, $lista, 'Marque/informe estes itens');
        }

        if ($campos === []) {
            return [$this->campo('Detalhes do Condomínio', 'lista', acao: $i->em_condominio === false ? 'Deixe em branco (não está em condomínio)' : self::PREENCHER)];
        }
        $campos[] = $this->campo($prefixo.'Demais opções', 'caixa', acao: 'Deixe desmarcadas');

        return $campos;
    }

    private function campoReformado(ImovelStaging $i): array
    {
        $reformado = $i->reformado;
        if ($reformado === null && $i->estado_conservacao === 'reformado') {
            $reformado = true;
        } elseif ($reformado === null && $i->estado_conservacao === 'novo') {
            $reformado = false;
        }

        return $this->campo('Imóvel foi Reformado?', 'alternancia', acao: $reformado === null ? self::PREENCHER : ($reformado ? 'Marque Sim' : 'Marque Não'));
    }

    private function campoMobiliado(ImovelStaging $i): array
    {
        // Derivado SÓ da condição canônica: semimobiliado e sem mobília = Não;
        // condição não revisada nunca vira "Sim".
        $mobiliado = $i->mobiliadoParaIntegracao();
        $detalhe = PacoteProntosService::ROTULOS_CONDICAO_MOBILIA[$i->condicao_mobilia] ?? null;

        if ($mobiliado === null) {
            return $this->campo('Imóvel está Mobiliado?', 'alternancia', acao: self::PREENCHER.' (condição da mobília não revisada no ASAP)');
        }

        return $this->campo('Imóvel está Mobiliado?', 'alternancia', acao: ($mobiliado ? 'Marque Sim' : 'Marque Não')." ({$detalhe})");
    }

    // ------------------------------------------------------------------- Sites

    private function blocoTextosSite(ImovelStaging $i): array
    {
        $descricao = $this->limpo($i->descricao_gerada);
        $titulo = $this->limpo($i->titulo_site);

        return $this->bloco('Textos e publicação', [
            [$descricao !== null
                ? $this->campo('Descrição do Imóvel para exibição no site', 'area_texto', $descricao, $descricao)
                : $this->campo('Descrição do Imóvel para exibição no site', 'area_texto', acao: self::PREENCHER)],
            [$titulo !== null
                ? $this->campo('Título para exibição no site/portal', 'texto', $titulo, $titulo)
                : $this->campo('Título para exibição no site/portal', 'texto', acao: self::PREENCHER)],
            [$this->campo('Site Exclusivo Alto padrão', 'caixa', acao: self::PREENCHER.' (decisão de publicação, não registrada no ASAP)')],
            [$this->campo('Não publicar este imóvel nos Portais', 'caixa', acao: self::PREENCHER.' (decisão de publicação, não registrada no ASAP)')],
            [$this->campo('Não publicar este imóvel no Site Empresa', 'caixa', acao: self::PREENCHER.' (decisão de publicação, não registrada no ASAP)')],
            [$this->campo('Não publicar o imóvel para outra loja', 'caixa', acao: self::PREENCHER.' (decisão de publicação, não registrada no ASAP)')],
        ]);
    }

    private function blocoFotos(array $fotos): array
    {
        $linhas = [[
            $this->campo('Fotos', 'arquivo', "{$fotos['prontas']} pronta(s) de {$fotos['total']} · mínimo {$fotos['minimo']}", null,
                'Envie os arquivos da pasta "fotos-para-prontos" do ZIP nesta ordem; 01-CAPA é a capa'),
        ]];

        // Uma linha por foto, como no Prontos: arquivo → "Fale sobre essa foto" → Categoria.
        foreach ($fotos['itens'] as $item) {
            $legenda = $this->limpo($item['legenda'] ?? null);
            $categoria = $this->limpo($item['categoria'] ?? null);
            $linhas[] = [
                $this->campo(
                    sprintf('Foto %02d', $item['numero_entrega']),
                    'arquivo',
                    $item['arquivo'].' · '.$item['largura'].' × '.$item['altura'].' px'.($item['capa'] ? ' · capa' : ''),
                    null,
                    'Envie este arquivo nesta posição',
                ),
                $legenda !== null
                    ? $this->campo('Fale sobre essa foto', 'texto', $legenda, $legenda)
                    : $this->campo('Fale sobre essa foto', 'texto', acao: self::PREENCHER),
                $categoria !== null
                    ? $this->campo('Categoria', 'selecao', $categoria, acao: 'Selecione esta opção')
                    : $this->campo('Categoria', 'selecao', acao: self::PREENCHER),
            ];
        }

        foreach ($fotos['pendentes'] as $pendente) {
            $linhas[] = [$this->campo("Foto {$pendente['numero']} da revisão", 'arquivo', null, null, "Precisa de ajuste: {$pendente['motivo']}")];
        }

        return $this->bloco('Fotos', $linhas);
    }

    private function blocoLinks(ImovelStaging $i, string $destino, string $titulo, string $vazio): array
    {
        $links = $i->links()->where('destino', $destino)->where('incluir_no_relatorio', true)->get();

        $linhas = $links->map(fn (ImovelStagingLink $link) => [
            $this->campo($link->titulo, 'link', $link->url, $link->url),
        ])->all();

        return $this->bloco($titulo, $linhas !== [] ? $linhas : [[$this->campo($titulo, 'link', acao: $vazio.' Deixe em branco.')]]);
    }

    private function blocoAnexos(ImovelStaging $i): array
    {
        $anexar = 'Anexar no Prontos (o ASAP não guarda este documento)';
        $locacao = in_array($i->negociacao, ['locacao', 'venda_e_locacao'], true);

        return $this->bloco('Anexos', [
            [$this->campo('Autorização de Venda/Locação', 'arquivo', acao: $anexar)],
            [$this->campo('Administração de locação', 'arquivo', acao: $locacao ? $anexar : 'Não se aplica (imóvel não está para locação)')],
            [$this->campo('Matrícula', 'arquivo', acao: $anexar)],
            [$this->campo('Outros', 'arquivo', acao: 'Anexar no Prontos, se houver (o ASAP não guarda este documento)')],
        ]);
    }

    /**
     * Galeria final: mesma ordem e mesmos arquivos do ZIP e do download.
     *
     * @return array<string, mixed>
     */
    public function fotos(ImovelStaging $imovel): array
    {
        $entrega = $this->pacote->fotosDeEntrega($imovel);
        $total = count($entrega['prontas']) + count($entrega['pendentes']);
        $minimo = RegraFotosImovel::minimoPara($imovel);

        return [
            'total' => $total,
            'prontas' => count($entrega['prontas']),
            'minimo' => $minimo,
            'faltam' => max(0, $minimo - count($entrega['prontas'])),
            'itens' => array_map(fn (array $item) => [
                'id' => $item['foto']->id,
                'numero_entrega' => $item['numero_entrega'],
                'numero_revisao' => $item['numero_revisao'],
                'arquivo' => $item['nome'],
                'capa' => $item['capa'],
                'formato' => $item['entrega']['formato'],
                'largura' => $item['entrega']['largura'],
                'altura' => $item['entrega']['altura'],
                'ajustada' => $item['entrega']['ajustada'],
                'versao' => $item['foto']->edicaoAtiva?->tipo,
                'legenda' => null,
                'categoria' => null,
                'url' => url("/api/imoveis-staging/{$imovel->id}/fotos/{$item['foto']->id}/download?visualizar=1"),
                'url_download' => url("/api/imoveis-staging/{$imovel->id}/fotos/{$item['foto']->id}/download"),
            ], $entrega['prontas']),
            'pendentes' => array_map(fn (array $item) => [
                'id' => $item['foto']->id,
                'numero' => $item['numero_revisao'],
                'motivo' => $item['problema'],
                'versao' => $item['foto']->edicaoAtiva?->tipo,
                'url' => $item['foto']->url,
            ], $entrega['pendentes']),
        ];
    }

    // ----------------------------------------------------------------- helpers

    private function etapa(int $numero, string $titulo, array $blocos): array
    {
        return ['numero' => $numero, 'titulo' => $titulo, 'aviso' => null, 'blocos' => $blocos];
    }

    private function etapaSoCorretor(int $numero, string $titulo): array
    {
        return ['numero' => $numero, 'titulo' => $titulo, 'aviso' => self::PREENCHIMENTO_CORRETOR, 'blocos' => []];
    }

    private function bloco(string $titulo, array $linhas): array
    {
        return ['titulo' => $titulo, 'linhas' => $linhas];
    }

    /**
     * @return array{rotulo: string, tipo: string, valor: ?string, copiar: ?string, acao: ?string}
     */
    private function campo(string $rotulo, string $tipo, ?string $valor = null, ?string $copiar = null, ?string $acao = null): array
    {
        return ['rotulo' => $rotulo, 'tipo' => $tipo, 'valor' => $valor, 'copiar' => $copiar, 'acao' => $acao];
    }

    private function campoTexto(string $rotulo, $valor): array
    {
        $v = $this->limpo($valor);

        return $v !== null ? $this->campo($rotulo, 'texto', $v, $v) : $this->campo($rotulo, 'texto', acao: self::PREENCHER);
    }

    private function numero(string $rotulo, $valor, string $unidade = ''): array
    {
        if ($valor === null || $valor === '') {
            return $this->campo($rotulo, 'numero', acao: self::PREENCHER);
        }
        $n = (float) $valor;
        $formatado = fmod($n, 1.0) === 0.0 ? number_format($n, 0, ',', '.') : rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
        $paraColar = fmod($n, 1.0) === 0.0 ? (string) (int) $n : str_replace('.', ',', rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'));

        return $this->campo($rotulo, 'numero', $formatado.$unidade, $paraColar);
    }

    private function moeda(string $rotulo, $valor): array
    {
        if ($valor === null || $valor === '') {
            return $this->campo($rotulo, 'moeda', acao: self::PREENCHER);
        }

        return $this->campo($rotulo, 'moeda', 'R$ '.$this->dinheiro((float) $valor), $this->dinheiro((float) $valor));
    }

    private function dinheiro(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }

    private function limpo($valor): ?string
    {
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /** "apto 52", "ap. 1203B", "unidade 7", "sala 34", "conjunto 81" → número da unidade. */
    private function unidadeDoComplemento(?string $complemento): ?string
    {
        if (! $complemento) {
            return null;
        }

        return preg_match('/\b(?:apto?|apartamento|unidade|un|sala|cj|conjunto)\.?\s*n?[ºo°]?\s*(\d+[a-z]?)\b/iu', $complemento, $m)
            ? mb_strtoupper($m[1])
            : null;
    }
}
