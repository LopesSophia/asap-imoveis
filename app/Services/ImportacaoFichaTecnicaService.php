<?php

namespace App\Services;

use App\Exceptions\FichaTecnicaIlegivelException;
use App\Http\Requests\StoreImovelStagingRequest;
use App\Services\Pdf\LeitorPdf;
use App\Services\Pdf\LeituraPdfException;
use Illuminate\Support\Str;

/**
 * Importação de ficha técnica em PDF (ex.: ficha da Lopes Premier) para o
 * formulário de revisão do /asap. Determinística: lê o texto do PDF em PHP
 * puro, sem IA, sem Google e sem nenhuma chamada de rede.
 *
 * Regras:
 *  - só o que a ficha DIZ é preenchido; nada é deduzido (apto 32 não
 *    vira andar, ano de construção não vira conservação, condomínio vazio
 *    continua vazio, armários não vão para um cômodo, IPTU não ganha
 *    periodicidade);
 *  - "banheiros" é o TOTAL do imóvel (já inclui os das suítes);
 *  - dados pessoais do proprietário (nome, CPF, RG, telefone, e-mail)
 *    NUNCA são importados: o texto é cortado no início da seção do
 *    proprietário, rótulos pessoais são ignorados e qualquer valor com
 *    cara de CPF, e-mail ou telefone é descartado. Nada do PDF é gravado
 *    nem registrado em log;
 *  - nada é salvo aqui: o resultado só preenche o formulário, que o
 *    corretor revisa antes de criar o rascunho.
 */
class ImportacaoFichaTecnicaService
{
    public const MENSAGEM_ILEGIVEL = 'Não foi possível ler esta ficha automaticamente. Preencha os dados manualmente.';

    /** Campos do formulário de revisão conferidos como "ausentes" (destacados para o corretor). */
    public const CAMPOS_REVISAO = [
        'tipo_imovel', 'negociacao', 'utilizacao', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade',
        'estado', 'cep', 'nome_edificio', 'metragem', 'quartos', 'suites', 'banheiros', 'salas', 'vagas',
        'vagas_cobertura', 'valor', 'condominio', 'iptu', 'estado_conservacao', 'condicao_mobilia',
    ];

    /** Rótulo normalizado → chave interna. */
    private const ROTULOS = [
        'transacao' => 'transacao', 'tipo de transacao' => 'transacao', 'negociacao' => 'transacao', 'tipo de negociacao' => 'transacao',
        'finalidade' => 'finalidade', 'utilizacao' => 'finalidade',
        'tipo' => 'tipo', 'tipo do imovel' => 'tipo', 'tipo de imovel' => 'tipo',
        'logradouro' => 'logradouro', 'endereco' => 'logradouro',
        'n' => 'numero', 'no' => 'numero', 'numero' => 'numero', 'n o' => 'numero',
        'apto' => 'unidade', 'apartamento' => 'unidade', 'unidade' => 'unidade', 'complemento' => 'unidade', 'conjunto' => 'unidade',
        'bloco torre' => 'bloco', 'bloco' => 'bloco', 'torre' => 'bloco',
        'edificio condominio' => 'edificio', 'edificio' => 'edificio', 'nome do edificio' => 'edificio',
        'nome do condominio' => 'edificio', 'condominio edificio' => 'edificio',
        'bairro' => 'bairro', 'cidade' => 'cidade', 'municipio' => 'cidade', 'uf' => 'uf', 'estado' => 'uf', 'cep' => 'cep',
        'area util m2' => 'area_util', 'area util' => 'area_util', 'area privativa' => 'area_util', 'area privativa m2' => 'area_util',
        'metragem' => 'area_util', 'area total' => 'area_total', 'area total m2' => 'area_total',
        'ano de construcao' => 'ano', 'ano da construcao' => 'ano', 'ano construcao' => 'ano',
        'dormitorios' => 'dormitorios', 'dormitorio' => 'dormitorios', 'quartos' => 'dormitorios',
        'suites' => 'suites', 'suite' => 'suites',
        'banheiro' => 'banheiros', 'banheiros' => 'banheiros',
        'lavabo' => 'lavabo', 'lavabos' => 'lavabo',
        'sala' => 'salas', 'salas' => 'salas',
        'cozinha' => 'cozinha',
        'area de servico' => 'area_servico',
        'dependencia de servico' => 'dependencia', 'dependencia de empregada' => 'dependencia', 'dependencia de empregados' => 'dependencia',
        'banheiro de servico' => 'banheiro_servico',
        'vagas na garagem' => 'vagas', 'vagas' => 'vagas', 'vagas de garagem' => 'vagas', 'vaga' => 'vagas',
        'garagem coberta' => 'garagem_coberta', 'vaga coberta' => 'garagem_coberta',
        'vaga fixa' => 'vaga_fixa', 'vaga presa' => 'vaga_presa',
        'valor da locacao' => 'valor_locacao', 'valor de locacao' => 'valor_locacao', 'valor do aluguel' => 'valor_locacao', 'aluguel' => 'valor_locacao',
        'valor de venda' => 'valor_venda', 'valor da venda' => 'valor_venda', 'preco de venda' => 'valor_venda',
        'valor do iptu' => 'iptu', 'iptu' => 'iptu',
        'valor do condominio' => 'condominio', 'taxa de condominio' => 'condominio', 'condominio' => 'condominio',
        'aceita pet' => 'pet', 'aceita pets' => 'pet', 'aceita animais' => 'pet',
        'imovel reformado' => 'reformado', 'reformado' => 'reformado',
        'imovel mobiliado' => 'mobilia', 'mobiliado' => 'mobilia', 'mobilia' => 'mobilia',
        'quais itens estao disponiveis' => 'itens', 'itens disponiveis' => 'itens',
        'marque todas as amenidades existentes' => 'amenidades', 'amenidades' => 'amenidades',
        'amenidades do condominio' => 'amenidades', 'lazer do condominio' => 'amenidades',
        'sem titulo' => 'ignorar',
        // Dados pessoais: a coluna é reconhecida só para ser DESCARTADA.
        'nome completo' => 'pessoal', 'nome' => 'pessoal', 'cpf' => 'pessoal', 'rg' => 'pessoal', 'cnpj' => 'pessoal',
        'email' => 'pessoal', 'e mail' => 'pessoal', 'celular' => 'pessoal', 'whatsapp' => 'pessoal', 'telefone' => 'pessoal',
        'como prefere ser contatado' => 'pessoal', 'personalidade' => 'pessoal', 'razao social' => 'pessoal',
    ];

    /** Chaves que aceitam várias linhas de valor (listas de opções marcadas). */
    private const MULTIPLAS = ['itens', 'amenidades'];

    private const TIPOS = [
        'apartamento' => 'apartamento', 'casa' => 'casa', 'sobrado' => 'casa', 'casa de condominio' => 'casa',
        'casa em condominio' => 'casa', 'cobertura' => 'cobertura', 'terreno' => 'terreno', 'lote' => 'terreno',
        'comercial' => 'comercial', 'sala comercial' => 'comercial', 'loja' => 'comercial', 'conjunto comercial' => 'comercial',
    ];

    private const ESTADOS = [
        'acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM', 'bahia' => 'BA', 'ceara' => 'CE',
        'distrito federal' => 'DF', 'espirito santo' => 'ES', 'goias' => 'GO', 'maranhao' => 'MA', 'mato grosso' => 'MT',
        'mato grosso do sul' => 'MS', 'minas gerais' => 'MG', 'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR',
        'pernambuco' => 'PE', 'piaui' => 'PI', 'rio de janeiro' => 'RJ', 'rio grande do norte' => 'RN',
        'rio grande do sul' => 'RS', 'rondonia' => 'RO', 'roraima' => 'RR', 'santa catarina' => 'SC',
        'sao paulo' => 'SP', 'sergipe' => 'SE', 'tocantins' => 'TO',
    ];

    public function __construct(private readonly LeitorPdf $leitor) {}

    /**
     * @return array{dados: array<string, mixed>, campos_ausentes: array<int, string>}
     *
     * @throws FichaTecnicaIlegivelException
     */
    public function importar(string $conteudoPdf): array
    {
        try {
            $linhas = $this->leitor->linhas($conteudoPdf);
        } catch (LeituraPdfException) {
            throw new FichaTecnicaIlegivelException(self::MENSAGEM_ILEGIVEL);
        }

        $dados = $this->interpretar($linhas);
        if ($dados === []) {
            // PDF só de imagem (digitalizado) ou sem nenhum campo reconhecível.
            throw new FichaTecnicaIlegivelException(self::MENSAGEM_ILEGIVEL);
        }

        return [
            'dados' => $dados,
            'campos_ausentes' => array_values(array_filter(self::CAMPOS_REVISAO, fn (string $c) => ! array_key_exists($c, $dados))),
        ];
    }

    /**
     * @param  array<int, array<int, array{x: float, texto: string}>>  $linhas
     * @return array<string, mixed> só os campos que a ficha informa
     */
    public function interpretar(array $linhas): array
    {
        return $this->mapear($this->valoresPorRotulo($this->semSecaoDoProprietario($linhas)));
    }

    // ------------------------------------------------------------------
    // Leitura rótulo → valor
    // ------------------------------------------------------------------

    /**
     * Corta tudo a partir do início da seção do proprietário: nada dali
     * em diante é sequer interpretado.
     *
     * @param  array<int, array<int, array{x: float, texto: string}>>  $linhas
     * @return array<int, array<int, array{x: float, texto: string}>>
     */
    private function semSecaoDoProprietario(array $linhas): array
    {
        foreach ($linhas as $i => $linha) {
            $texto = $this->normalizar(implode(' ', array_column($linha, 'texto')));
            $titulo = count($linha) === 1 && str_word_count($texto) <= 5
                && preg_match('/\b(proprietari[oa]s?|locador(a|es)?|dados pessoais)\b/', $texto) === 1;
            $cabecalhoPessoal = $this->ehCabecalho($linha) && in_array('pessoal', $this->chaves($linha), true);
            if ($titulo || $cabecalhoPessoal) {
                $anterior = $i > 0 ? $this->normalizar(implode(' ', array_column($linhas[$i - 1], 'texto'))) : '';

                return array_slice($linhas, 0, in_array($anterior, ['dados do', 'dados da', 'dados dos', 'dados'], true) ? $i - 1 : $i);
            }
        }

        return $linhas;
    }

    /**
     * Tabelas no formato da ficha: uma linha de rótulos e, logo abaixo, a
     * linha de valores, casados pela posição horizontal de cada coluna.
     * Listas de opções marcadas continuam nas linhas seguintes. Também
     * aceita "Rótulo: valor" na mesma célula.
     *
     * @param  array<int, array<int, array{x: float, texto: string}>>  $linhas
     * @return array<string, array<int, string>>
     */
    private function valoresPorRotulo(array $linhas): array
    {
        $valores = [];
        $colunas = null;
        $primeiraLinha = false;

        foreach ($linhas as $linha) {
            if ($this->ehCabecalho($linha)) {
                $colunas = [];
                foreach ($linha as $celula) {
                    $colunas[] = ['x' => $celula['x'], 'chave' => self::ROTULOS[$this->normalizar($celula['texto'])]];
                }
                $primeiraLinha = true;

                continue;
            }

            if ($colunas !== null && $primeiraLinha) {
                foreach ($linha as $celula) {
                    $chave = $this->coluna($colunas, $celula['x']);
                    if ($chave !== null) {
                        $valores[$chave][] = $celula['texto'];
                    }
                }
                $primeiraLinha = false;
                $colunas = array_values(array_filter($colunas, fn (array $c) => in_array($c['chave'], self::MULTIPLAS, true))) ?: null;

                continue;
            }

            if ($colunas !== null) {
                $chaves = array_map(fn (array $c) => $this->coluna($colunas, $c['x']), $linha);
                $continua = ! in_array(null, $chaves, true) && array_filter($linha, fn (array $c) => ! $this->ehOpcaoDeLista($c['texto'])) === [];
                if ($continua) {
                    foreach ($linha as $k => $celula) {
                        $valores[$chaves[$k]][] = $celula['texto'];
                    }

                    continue;
                }
                $colunas = null;
            }

            foreach ($linha as $celula) {
                if (preg_match('/^([^:]{1,45}):\s*(.+)$/u', $celula['texto'], $m) === 1) {
                    $chave = self::ROTULOS[$this->normalizar($m[1])] ?? null;
                    if ($chave !== null) {
                        $valores[$chave][] = trim($m[2]);
                    }
                }
            }
        }

        unset($valores['pessoal'], $valores['ignorar']);

        return $valores;
    }

    /** @param  array<int, array{x: float, texto: string}>  $linha */
    private function ehCabecalho(array $linha): bool
    {
        foreach ($linha as $celula) {
            if (! isset(self::ROTULOS[$this->normalizar($celula['texto'])])) {
                return false;
            }
        }

        return $linha !== [];
    }

    /**
     * @param  array<int, array{x: float, texto: string}>  $linha
     * @return array<int, string>
     */
    private function chaves(array $linha): array
    {
        return array_map(fn (array $c) => self::ROTULOS[$this->normalizar($c['texto'])] ?? '', $linha);
    }

    /** @param  array<int, array{x: float, chave: string}>  $colunas */
    private function coluna(array $colunas, float $x): ?string
    {
        $escolhida = null;
        foreach ($colunas as $coluna) {
            if (abs($coluna['x'] - $x) <= 6) {
                return $coluna['chave'];
            }
            if ($coluna['x'] <= $x + 2 && ($escolhida === null || $coluna['x'] > $escolhida['x'])) {
                $escolhida = $coluna;
            }
        }

        return $escolhida['chave'] ?? null;
    }

    private function ehOpcaoDeLista(string $texto): bool
    {
        return mb_strlen($texto) <= 60 && ! str_ends_with($texto, '?') && ! str_ends_with($texto, ':')
            && ! isset(self::ROTULOS[$this->normalizar($texto)]);
    }

    // ------------------------------------------------------------------
    // Mapeamento para os campos do staging
    // ------------------------------------------------------------------

    /**
     * @param  array<string, array<int, string>>  $v
     * @return array<string, mixed>
     */
    private function mapear(array $v): array
    {
        $primeiro = fn (string $chave): ?string => isset($v[$chave][0]) && trim($v[$chave][0]) !== '' ? trim($v[$chave][0]) : null;
        $dados = [];
        $complementares = [];

        // --- Negociação, utilização e tipo --------------------------------
        $transacao = $this->normalizar((string) $primeiro('transacao'));
        $negociacao = match (true) {
            str_contains($transacao, 'venda') && (str_contains($transacao, 'loca') || str_contains($transacao, 'alug')) => 'venda_e_locacao',
            str_contains($transacao, 'venda') => 'venda',
            str_contains($transacao, 'loca') || str_contains($transacao, 'alug') => 'locacao',
            default => null,
        };
        $dados['negociacao'] = $negociacao;
        $finalidade = $this->normalizar((string) $primeiro('finalidade'));
        $dados['utilizacao'] = in_array($finalidade, ['residencial', 'comercial'], true) ? $finalidade : null;
        $dados['tipo_imovel'] = self::TIPOS[$this->normalizar((string) $primeiro('tipo'))] ?? null;

        // --- Endereço -----------------------------------------------------
        $dados['logradouro'] = $this->textoSeguro($primeiro('logradouro'));
        $numero = $primeiro('numero');
        $dados['numero'] = $numero !== null && preg_match('/^\d{1,6}[A-Za-z]?$/', $numero) === 1 ? $numero : null;
        $complemento = [];
        if (($unidade = $this->textoSeguro($primeiro('unidade'))) !== null) {
            $complemento[] = preg_match('/^\d+[A-Za-z]?$/', $unidade) === 1 ? "Apto {$unidade}" : $unidade;
        }
        if (($bloco = $this->textoSeguro($primeiro('bloco'))) !== null) {
            $complemento[] = preg_match('/^(bloco|torre)\b/iu', $bloco) === 1 ? $bloco : "Bloco/Torre {$bloco}";
        }
        $dados['complemento'] = $complemento === [] ? null : implode(', ', $complemento);
        $dados['bairro'] = $this->textoSeguro($primeiro('bairro'));
        $dados['cidade'] = $this->textoSeguro($primeiro('cidade'));
        $dados['estado'] = $this->uf($primeiro('uf'));
        $dados['cep'] = $this->cep($primeiro('cep'));
        $edificio = $this->textoSeguro($primeiro('edificio'));
        $dados['nome_edificio'] = $edificio !== null && mb_strlen($edificio) >= 2 && mb_strlen($edificio) <= StoreImovelStagingRequest::NOME_EDIFICIO_MAXIMO
            && preg_match(StoreImovelStagingRequest::PADRAO_NOME_EDIFICIO, $edificio) === 1
            && preg_match(StoreImovelStagingRequest::PADRAO_NOME_EDIFICIO_PROIBIDO, $edificio) !== 1 ? $edificio : null;

        // --- Áreas e ano ----------------------------------------------------
        $dados['metragem'] = $this->numeroDecimal($primeiro('area_util'));
        $dados['area_total'] = $this->numeroDecimal($primeiro('area_total'));
        $ano = $primeiro('ano');
        $dados['ano_construcao'] = $ano !== null && preg_match('/^\s*(\d{4})\s*$/', $ano, $m) === 1
            && (int) $m[1] >= 1850 && (int) $m[1] <= (int) date('Y') + 10 ? (int) $m[1] : null;

        // --- Cômodos ----------------------------------------------------------
        // "Banheiro" da ficha é o TOTAL do imóvel (já inclui os das suítes).
        $dados['quartos'] = $this->quantidade($primeiro('dormitorios'));
        $dados['suites'] = $this->quantidade($primeiro('suites'));
        $dados['banheiros'] = $this->quantidade($primeiro('banheiros'));
        $dados['salas'] = $this->quantidade($primeiro('salas'));
        $dados['vagas'] = $this->quantidade($primeiro('vagas'));

        $diferenciais = [];
        $lavabo = $this->quantidade($primeiro('lavabo'));
        if ($lavabo !== null) {
            $complementares[] = 'Lavabo: '.($lavabo === 0 ? 'não possui' : $lavabo).'.';
            if ($lavabo > 0) {
                $diferenciais[] = 'lavabo';
            }
        }
        if (($cozinha = $this->textoSeguro($primeiro('cozinha'))) !== null) {
            $complementares[] = 'Cozinha: '.mb_strtolower($cozinha).'.';
            if (str_contains($this->normalizar($cozinha), 'americana')) {
                $diferenciais[] = 'cozinha_americana';
            }
        }
        foreach (['area_servico' => 'Área de serviço', 'dependencia' => 'Dependência de serviço', 'banheiro_servico' => 'Banheiro de serviço'] as $chave => $rotulo) {
            $resposta = $this->simNao($primeiro($chave));
            if ($resposta !== null) {
                $complementares[] = "{$rotulo}: ".($resposta ? 'sim' : 'não possui').'.';
                if ($chave === 'dependencia' && $resposta) {
                    $diferenciais[] = 'dependencia_empregados';
                }
            }
        }

        // --- Garagem ----------------------------------------------------------
        $coberta = $this->simNao($primeiro('garagem_coberta'));
        $dados['vagas_cobertura'] = $coberta === null ? null : ($coberta ? 'coberta' : 'descoberta');
        $garagem = [];
        foreach (['garagem_coberta' => 'coberta', 'vaga_fixa' => 'fixa', 'vaga_presa' => 'presa'] as $chave => $rotulo) {
            $resposta = $this->simNao($primeiro($chave));
            if ($resposta !== null) {
                $garagem[] = "{$rotulo}: ".($resposta ? 'sim' : 'não');
            }
        }
        if ($garagem !== []) {
            $complementares[] = 'Vaga '.implode('; ', $garagem).'.';
        }

        // --- Valores ------------------------------------------------------------
        $locacao = $this->dinheiro($primeiro('valor_locacao'));
        $venda = $this->dinheiro($primeiro('valor_venda'));
        $dados['valor'] = match ($negociacao) {
            'locacao' => $locacao,
            'venda' => $venda,
            'venda_e_locacao' => null, // um só campo "valor": o corretor escolhe
            default => $locacao === null ? $venda : ($venda === null ? $locacao : null),
        };
        if ($dados['valor'] === null && $locacao !== null) {
            $complementares[] = 'Valor da locação: R$ '.number_format($locacao, 2, ',', '.').'.';
        }
        if ($dados['valor'] === null && $venda !== null) {
            $complementares[] = 'Valor de venda: R$ '.number_format($venda, 2, ',', '.').'.';
        }
        // Condomínio e IPTU: só o valor escrito; vazio continua vazio e o
        // IPTU nunca ganha periodicidade (mensal/anual) presumida.
        $dados['condominio'] = $this->dinheiro($primeiro('condominio'));
        $dados['iptu'] = $this->dinheiro($primeiro('iptu'));
        if ($dados['iptu'] === null && str_contains($this->normalizar((string) $primeiro('iptu')), 'isento')) {
            $dados['iptu_isento'] = true;
        }

        // --- Pet, conservação e mobília ------------------------------------
        $pet = $this->simNao($primeiro('pet'));
        if ($pet !== null) {
            $complementares[] = 'Aceita pet: '.($pet ? 'sim' : 'não').'.';
        }
        // "Reformado? Não" não diz se é novo ou usado: conservação fica vazia.
        $reformado = $this->simNao($primeiro('reformado'));
        $dados['estado_conservacao'] = $reformado === true ? 'reformado' : null;
        if ($reformado === false) {
            $complementares[] = 'Imóvel reformado: não.';
        }
        $dados['condicao_mobilia'] = $this->mobilia($primeiro('mobilia'));

        // Itens disponíveis: listados como a ficha diz, sem cômodo presumido.
        $itens = $this->lista($v['itens'] ?? []);
        if ($itens !== []) {
            $complementares[] = 'Itens disponíveis (cômodo não informado na ficha): '.implode(', ', $itens).'.';
        }

        $amenidades = $this->lista($v['amenidades'] ?? []);
        if ($amenidades !== []) {
            $complementares[] = 'Amenidades do condomínio: '.implode(', ', $amenidades).'.';
            foreach ($amenidades as $amenidade) {
                $n = $this->normalizar($amenidade);
                if (str_contains($n, 'piscina')) {
                    $diferenciais[] = 'piscina';
                }
                if (str_contains($n, 'portaria')) {
                    $diferenciais[] = 'portaria';
                }
                if (str_contains($n, 'churrasqueira')) {
                    $diferenciais[] = 'churrasqueira';
                }
            }
        }

        $dados = array_filter($dados, fn ($valor) => $valor !== null);
        if ($dados === []) {
            return [];
        }
        if ($diferenciais !== []) {
            $dados['diferenciais'] = array_values(array_unique($diferenciais));
        }
        if ($complementares !== []) {
            $dados['observacoes_corretor'] = "Informações da ficha técnica:\n- ".implode("\n- ", $complementares);
        }

        return $dados;
    }

    // ------------------------------------------------------------------
    // Normalizações
    // ------------------------------------------------------------------

    private function normalizar(string $texto): string
    {
        $texto = mb_strtolower(Str::ascii(str_replace(['º', '°', 'ª', '²'], ['o', 'o', 'a', '2'], $texto)));
        $texto = preg_replace('/[^a-z0-9]+/', ' ', $texto) ?? $texto;

        return trim($texto);
    }

    /**
     * Texto livre da ficha, descartado quando parece dado pessoal (e-mail,
     * CPF/CNPJ ou telefone) — defesa extra além do corte da seção.
     */
    private function textoSeguro(?string $texto): ?string
    {
        $texto = $texto === null ? '' : trim(preg_replace('/\s+/u', ' ', $texto) ?? '');
        if ($texto === '' || mb_strlen($texto) > 150 || self::pareceDadoPessoal($texto)) {
            return null;
        }

        return $texto;
    }

    public static function pareceDadoPessoal(string $texto): bool
    {
        return preg_match('/@|\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b|\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}\b|\(?\b\d{2}\)?[\s-]?9?\d{4}-\d{4}\b|\b\d{2}[\s-]9\d{4}[\s-]?\d{4}\b/u', $texto) === 1;
    }

    private function quantidade(?string $texto): ?int
    {
        if ($texto === null) {
            return null;
        }
        $n = $this->normalizar($texto);
        if (preg_match('/^(\d{1,2})\b/', $n, $m) === 1) {
            return (int) $m[1];
        }

        return preg_match('/^(nao possui|nao|nenhum|nenhuma|sem)\b/', $n) === 1 ? 0 : null;
    }

    private function simNao(?string $texto): ?bool
    {
        $n = $this->normalizar((string) $texto);

        return match (true) {
            $n === 'sim' || str_starts_with($n, 'sim ') || $n === 'possui' => true,
            $n === 'nao' || str_starts_with($n, 'nao ') => false,
            default => null,
        };
    }

    /** "R$ 5.200,00" → 5200.0; "1.000" → 1000.0; vazio/"-" → null. */
    private function dinheiro(?string $texto): ?float
    {
        if ($texto === null) {
            return null;
        }
        $limpo = preg_replace('/[^\d.,]/', '', $texto) ?? '';

        return $this->decimal($limpo);
    }

    private function numeroDecimal(?string $texto): ?float
    {
        if ($texto === null || preg_match('/^\s*[\d.,]+\s*(m2|m²|m)?\s*$/iu', $texto) !== 1) {
            return null;
        }

        return $this->decimal(preg_replace('/[^\d.,]/', '', $texto) ?? '');
    }

    private function decimal(string $limpo): ?float
    {
        if ($limpo === '' || preg_match('/\d/', $limpo) !== 1) {
            return null;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $limpo) === 1) {        // 1.000,00 / 5.200
            $limpo = str_replace(['.', ','], ['', '.'], $limpo);
        } elseif (preg_match('/^\d+(,\d{1,2})?$/', $limpo) === 1) {                // 370,00 / 66,5
            $limpo = str_replace(',', '.', $limpo);
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $limpo) === 1) {  // 1,000.00
            $limpo = str_replace(',', '', $limpo);
        } elseif (preg_match('/^\d+(\.\d{1,2})?$/', $limpo) !== 1) {               // 370.00
            return null;
        }

        return round((float) $limpo, 2);
    }

    private function uf(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }
        if (preg_match('/^\s*([A-Za-z]{2})\s*$/', $texto, $m) === 1) {
            $sigla = strtoupper($m[1]);

            return in_array($sigla, self::ESTADOS, true) ? $sigla : null;
        }

        return self::ESTADOS[$this->normalizar($texto)] ?? null;
    }

    private function cep(?string $texto): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $texto) ?? '';

        return strlen($digitos) === 8 ? substr($digitos, 0, 5).'-'.substr($digitos, 5) : null;
    }

    private function mobilia(?string $texto): ?string
    {
        $n = $this->normalizar((string) $texto);

        return match (true) {
            $n === '' => null,
            str_starts_with($n, 'semi') => 'semimobiliado',
            preg_match('/^(nao|sem mobilia|sem moveis|vazio|desmobiliado)\b/', $n) === 1 => 'sem_mobilia',
            str_starts_with($n, 'mobiliado') || $n === 'sim' || $n === 'totalmente mobiliado' => 'mobiliado',
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $valores
     * @return array<int, string>
     */
    private function lista(array $valores): array
    {
        $itens = [];
        foreach ($valores as $valor) {
            foreach (preg_split('/\s*[;,]\s*/u', $valor) ?: [] as $item) {
                $item = $this->textoSeguro($item);
                if ($item !== null && mb_strlen($item) <= 60) {
                    $itens[mb_strtolower($item)] = $this->rotuloItem($item);
                }
            }
        }

        return array_values($itens);
    }

    /** Mantém a palavra da ficha, em minúsculas, com "24hs" por extenso. */
    private function rotuloItem(string $item): string
    {
        $item = preg_replace('/(?<=\s|^)24\s*h(s|rs)?(?=\s|$)/iu', '24 horas', $item) ?? $item;
        $item = preg_replace('/^guarda\s+roupas?$/iu', 'guarda-roupas', $item) ?? $item;

        return mb_strtolower($item);
    }
}
