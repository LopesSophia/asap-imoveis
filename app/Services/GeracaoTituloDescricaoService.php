<?php

namespace App\Services;

use App\Exceptions\GeracaoTituloDescricaoException;
use App\Models\ImovelStaging;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeracaoTituloDescricaoService
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const ANTHROPIC_VERSION = '2023-06-01';

    private const TOOL_NAME = 'gerar_descricao_imovel';

    /**
     * A resposta traz só o texto final da descrição — 4096 tokens dão folga
     * real mesmo para imóveis com entorno completo.
     */
    private const MAX_TOKENS = 4096;

    /**
     * Uma geração com o script oficial completo pode passar do
     * timeout padrão de 30s do Laravel (causa raiz do antigo "cURL error
     * 28"). 150s dá folga real, e o job assíncrono (GerarDescricaoImovelJob)
     * que chama este método não tem o limite de uma requisição síncrona.
     */
    private const TIMEOUT_SEGUNDOS = 150;

    /**
     * UMA chamada à IA por geração — sem revisão automática nem nova
     * tentativa. O texto utilizável é sempre salvo; divergências viram
     * pontos de revisão para o corretor (ValidadorDescricaoService::
     * revisaoParaCorretor), sem custo de IA.
     */
    public const MAX_CHAMADAS_IA = 1;

    /**
     * Título DETERMINÍSTICO — nunca depende da IA. Estrutura do script
     * oficial §3 (tipo + metragem + quartos + vagas + finalidade + bairro):
     * "Apartamento 59 m², 2 quartos, 2 vagas, locação no Tatuapé"
     * (residencial; vagas só quando existem) ou "Comercial 120 m², 3 vagas,
     * locação no Centro". O nome do edifício/condomínio NUNCA entra.
     * Retorna null se faltar algum dado obrigatório (nunca gera um título
     * incompleto ou com placeholder).
     */
    public function gerarTitulo(ImovelStaging $imovelStaging): ?string
    {
        $tipo = $this->rotuloTipoImovel($imovelStaging->tipo_imovel);
        $metragem = $imovelStaging->metragem;
        $bairro = trim((string) $imovelStaging->bairro);
        $negociacaoTexto = $this->textoNegociacao($imovelStaging->negociacao);

        if ($tipo === null || $metragem === null || $bairro === '' || $negociacaoTexto === null) {
            return null;
        }

        $partes = ["{$tipo} ".$this->formatarNumero((float) $metragem).' m²'];

        if ($this->ehComercial($imovelStaging)) {
            if ($imovelStaging->vagas === null) {
                return null;
            }
            $partes[] = $this->quantidade((int) $imovelStaging->vagas, 'vaga');
        } else {
            if ($imovelStaging->quartos === null) {
                return null;
            }
            $partes[] = $this->quantidade((int) $imovelStaging->quartos, 'quarto');
            if ((int) $imovelStaging->vagas > 0) {
                $partes[] = $this->quantidade((int) $imovelStaging->vagas, 'vaga');
            }
        }

        $partes[] = "{$negociacaoTexto} ".self::preposicaoBairro($bairro)." {$bairro}";

        return implode(', ', $partes);
    }

    private function quantidade(int $quantidade, string $unidade): string
    {
        return "{$quantidade} ".($quantidade === 1 ? $unidade : $unidade.'s');
    }

    /**
     * "no Tatuapé", "na Vila Mariana", "em Moema" — listas em
     * config/titulo_anuncio.php; bairro desconhecido usa "em".
     */
    public static function preposicaoBairro(string $bairro): string
    {
        $normalizado = mb_strtolower(trim($bairro));
        $normalizado = strtr($normalizado, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
        $primeira = explode(' ', $normalizado)[0];

        foreach (['nos' => 'prefixos_nos', 'na' => 'prefixos_na', 'no' => 'prefixos_no'] as $preposicao => $chave) {
            if (in_array($primeira, (array) config('titulo_anuncio.'.$chave, []), true)) {
                return $preposicao;
            }
        }

        return (string) config('titulo_anuncio.preposicao_padrao', 'em');
    }

    /**
     * Gera a descrição com UMA chamada à IA e devolve o texto para ser
     * salvo imediatamente. Nunca descarta por divergência do validador:
     * o validador roda depois (de graça) e só orienta a revisão manual do
     * corretor; quem impede concluir é o finalizar().
     *
     * Falha (e o job preserva a descrição anterior) somente quando: a API
     * não responde, há erro técnico de comunicação, a resposta vem sem a
     * ferramenta ou com descrição vazia.
     *
     * @throws GeracaoTituloDescricaoException
     */
    public function gerarDescricao(ImovelStaging $imovelStaging): string
    {
        $apiKey = config('services.anthropic.key');

        if (empty($apiKey)) {
            throw new GeracaoTituloDescricaoException('ANTHROPIC_API_KEY não está configurada no .env.');
        }

        $fatos = $this->consolidacao()->consolidar($imovelStaging);
        $autorizados = app(FatosAutorizadosService::class)->montar($imovelStaging, $fatos);

        $resultado = $this->chamarIa(
            $imovelStaging,
            $this->systemPrompt(),
            $this->contexto($fatos, $autorizados),
            self::TOOL_NAME,
            'Entrega a descrição final do anúncio, escrita segundo o script oficial a partir dos fatos autorizados do imóvel.',
            'geracao',
            1
        );

        if ($resultado['falha'] === 'definitiva') {
            throw new GeracaoTituloDescricaoException($this->mensagemAmigavelParaFalhaHttp($resultado['status']));
        }
        if ($resultado['falha'] !== null) {
            throw new GeracaoTituloDescricaoException('Não foi possível gerar a descrição no momento: o serviço não respondeu. Nenhum texto novo foi salvo. Tente novamente.');
        }
        $descricao = (string) $resultado['descricao'];
        if (trim($descricao) === '') {
            throw new GeracaoTituloDescricaoException('A IA não devolveu uma descrição aproveitável. Nenhum texto novo foi salvo. Tente novamente.');
        }

        // Validação gratuita, só para o registro interno: nada é descartado.
        $this->registrarAvisos($imovelStaging, $this->mensagens(app(ValidadorDescricaoService::class)->validar($imovelStaging, $descricao, $fatos)));

        return $descricao;
    }

    /**
     * Uma chamada à IA. Nunca repete.
     *
     * @param  array<int, array{type: string, text: string}>  $system
     * @param  array<string, mixed>  $conteudo
     * @return array{descricao: ?string, falha: ?string, status: int}
     */
    private function chamarIa(ImovelStaging $imovelStaging, array $system, array $conteudo, string $ferramenta, string $descricaoFerramenta, string $etapa, int $chamada): array
    {
        try {
            $resposta = Http::timeout(self::TIMEOUT_SEGUNDOS)
                ->withHeaders([
                    'x-api-key' => config('services.anthropic.key'),
                    'anthropic-version' => self::ANTHROPIC_VERSION,
                    'content-type' => 'application/json',
                ])
                ->post(self::ENDPOINT, [
                    'model' => config('services.anthropic.model'),
                    'max_tokens' => self::MAX_TOKENS,
                    'system' => $system,
                    'messages' => [
                        ['role' => 'user', 'content' => json_encode($conteudo, JSON_UNESCAPED_UNICODE)],
                    ],
                    'tools' => [
                        [
                            'name' => $ferramenta,
                            'description' => $descricaoFerramenta,
                            'input_schema' => $this->inputSchema(),
                        ],
                    ],
                    'tool_choice' => ['type' => 'tool', 'name' => $ferramenta],
                ]);
        } catch (ConnectionException $e) {
            Log::warning('GeracaoTituloDescricaoService: falha de conexão ao chamar a Anthropic.', [
                'imovel_staging_id' => $imovelStaging->id,
                'etapa' => $etapa,
                'chamada' => $chamada,
                'mensagem' => $e->getMessage(),
            ]);

            return ['descricao' => null, 'falha' => 'transitoria', 'status' => 0];
        }

        if ($resposta->failed()) {
            $definitiva = ! $this->falhaTransitoria($resposta);
            Log::warning('GeracaoTituloDescricaoService: falha HTTP ao chamar a Anthropic.', [
                'imovel_staging_id' => $imovelStaging->id,
                'etapa' => $etapa,
                'chamada' => $chamada,
                'status_http' => $resposta->status(),
                'definitiva' => $definitiva,
                'mensagem' => $resposta->json('error.message') ?? $resposta->body(),
            ]);

            return ['descricao' => null, 'falha' => $definitiva ? 'definitiva' : 'transitoria', 'status' => $resposta->status()];
        }

        $bloco = collect($resposta->json('content', []))->firstWhere('type', 'tool_use');
        if (! $bloco || ! isset($bloco['input']['descricao'])) {
            Log::warning('GeracaoTituloDescricaoService: resposta da Anthropic sem a descrição esperada.', [
                'imovel_staging_id' => $imovelStaging->id,
                'etapa' => $etapa,
                'chamada' => $chamada,
            ]);

            return ['descricao' => null, 'falha' => 'sem_ferramenta', 'status' => $resposta->status()];
        }

        return ['descricao' => self::normalizarGrafias(trim((string) $bloco['input']['descricao'])), 'falha' => null, 'status' => $resposta->status()];
    }

    /** @param  string[]  $pontos */
    private function registrarAvisos(ImovelStaging $imovelStaging, array $pontos): void
    {
        if ($pontos !== []) {
            Log::info('GeracaoTituloDescricaoService: descrição salva com pontos para o corretor revisar.', [
                'imovel_staging_id' => $imovelStaging->id,
                'pontos' => $pontos,
            ]);
        }
    }

    /**
     * Normalização determinística de grafia aplicada ao texto da IA antes
     * de validar/persistir (nunca ao texto editado pelo corretor):
     * "semi mobiliado"/"semi-mobiliado" → "semimobiliado".
     */
    public static function normalizarGrafias(string $descricao): string
    {
        return (string) preg_replace_callback(
            '/\b(semi)[\s-](mobiliad[oa]s?)\b/iu',
            fn (array $m) => $m[1].mb_strtolower($m[2]),
            $descricao
        );
    }

    /**
     * @param  array<int, array{mensagem: string}>  $violacoes
     * @return string[]
     */
    private function mensagens(array $violacoes): array
    {
        return array_values(array_unique(array_map(fn (array $v) => $v['mensagem'], $violacoes)));
    }

    /**
     * Só 429 (limite de taxa) ou 5xx (erro do lado da Anthropic) são
     * transitórios o suficiente para justificar nova tentativa — qualquer
     * outro 4xx (401, 403, 400, 404...) é tratado como falha definitiva,
     * já que repetir não mudaria o resultado.
     */
    private function falhaTransitoria(Response $resposta): bool
    {
        return $resposta->status() === 429 || $resposta->status() >= 500;
    }

    /**
     * Traduz uma falha HTTP definitiva para uma mensagem curta e segura em
     * português — nunca o texto bruto retornado pela Anthropic.
     */
    private function mensagemAmigavelParaFalhaHttp(int $statusHttp): string
    {
        if (in_array($statusHttp, [401, 403], true)) {
            return 'O serviço de geração de descrição não está disponível no momento. Avise o suporte.';
        }

        return 'Não foi possível gerar a descrição no momento. Tente novamente.';
    }

    /**
     * Validação programática do contrato editorial — delegada a
     * ValidadorDescricaoService (o mesmo motor usado no relatório de
     * qualidade, para as duas checagens nunca divergirem).
     *
     * @param  array<string, mixed>|null  $fatos
     * @return string[] Violações do contrato — vazio significa que a
     *                  descrição está dentro do esperado.
     */
    public function validarDescricao(ImovelStaging $imovelStaging, string $descricao, ?array $fatos = null): array
    {
        return array_values(array_unique(array_map(
            fn (array $violacao) => $violacao['mensagem'],
            app(ValidadorDescricaoService::class)->validar($imovelStaging, $descricao, $fatos)
        )));
    }

    /**
     * Resolvido sob demanda (nunca por construtor): os testes usam
     * partialMock() desta classe, que não executa o construtor.
     */
    private function consolidacao(): ConsolidacaoFatosImovelService
    {
        return app(ConsolidacaoFatosImovelService::class);
    }

    private function ehComercial(ImovelStaging $imovelStaging): bool
    {
        if ($imovelStaging->utilizacao === 'comercial') {
            return true;
        }

        if ($imovelStaging->utilizacao === 'residencial') {
            return false;
        }

        return $imovelStaging->tipo_imovel === 'comercial';
    }

    private function rotuloTipoImovel(?string $tipoImovel): ?string
    {
        $rotulos = [
            'apartamento' => 'Apartamento',
            'casa' => 'Casa',
            'terreno' => 'Terreno',
            'comercial' => 'Comercial',
            'cobertura' => 'Cobertura',
        ];

        return $tipoImovel === null ? null : ($rotulos[$tipoImovel] ?? ucfirst($tipoImovel));
    }

    private function textoNegociacao(?string $negociacao): ?string
    {
        return match ($negociacao) {
            'venda' => 'venda',
            'locacao' => 'locação',
            'venda_e_locacao' => 'venda e locação',
            default => null,
        };
    }

    /**
     * Formata sem decimais quando o valor é inteiro (78 → "78"), com
     * decimais (vírgula, padrão pt-BR) só quando há fração de verdade
     * (75.5 → "75,5").
     */
    private function formatarNumero(float $valor): string
    {
        if ($valor == floor($valor)) {
            return number_format($valor, 0, ',', '.');
        }

        return rtrim(number_format($valor, 2, ',', '.'), '0');
    }

    /**
     * Contexto enviado à IA = fatos CONSOLIDADOS (nunca os campos crus).
     * As observações brutas das fotos, o corpus interno do corretor, as
     * contradições e a análise de relevância do condomínio (métricas,
     * fontes, justificativa) NUNCA são enviados — do condomínio vai só o
     * nome e se ele pode ser destacado na abertura. Entorno só com as
     * categorias que têm dado real; o que estiver em conflito aparece
     * apenas em "omitir".
     *
     * Diferenciais, observações do corretor, observações fotográficas e
     * localização informada pelo corretor NÃO vão como texto bruto: chegam
     * como "fatos_autorizados" normalizados (FatosAutorizadosService),
     * com origem, escopo, ambiente e abrangência; "abertura_obrigatoria"
     * lista o que não pode faltar no primeiro parágrafo.
     *
     * @param  array<string, mixed>  $fatos
     * @param  array{abertura_obrigatoria: array<int, array<string, mixed>>, fatos_autorizados: array<int, array<string, mixed>>}  $autorizados
     * @return array<string, mixed>
     */
    private function contexto(array $fatos, array $autorizados): array
    {
        return [
            'imovel' => $fatos['imovel'],
            // Nome do edifício só chega à IA com relevância confirmada.
            'condominio' => [
                'nome' => ($fatos['condominio']['nome_na_abertura'] ?? false) ? $fatos['condominio']['nome'] : null,
                'nome_na_abertura' => (bool) ($fatos['condominio']['nome_na_abertura'] ?? false),
            ],
            'abertura_obrigatoria' => array_column($autorizados['abertura_obrigatoria'], 'fato'),
            'fatos_autorizados' => array_map(
                fn (array $f) => array_diff_key($f, ['campo' => 0]),
                $autorizados['fatos_autorizados']
            ),
            // "privativos" só com o que o CORRETOR informou como da unidade:
            // item visto apenas nas fotos não chega à IA como fato.
            'lazer_condominio' => isset($fatos['lazer_condominio']) ? [
                'confirmados' => $fatos['lazer_condominio']['confirmados'],
                'adicionais' => $fatos['lazer_condominio']['adicionais'],
                'externos' => $fatos['lazer_condominio']['externos'],
                'privativos' => $fatos['lazer_condominio']['privativos_corretor'] ?? [],
            ] : null,
            'entorno' => (object) $fatos['entorno'],
            'secoes_entorno_permitidas' => $fatos['secoes_entorno_permitidas'],
            'permissoes' => $fatos['permissoes'],
            'omitir' => $fatos['omitir'],
        ];
    }

    /**
     * System prompt em DOIS blocos: [0] o script oficial INTEGRAL, byte a
     * byte igual ao arquivo canônico (verificado por hash nos testes);
     * [1] o adaptador técnico do ASAP (campos de entrada, limites factuais
     * e a seção COMO ESCREVER, que aplica o estilo do script).
     *
     * @return array<int, array{type: string, text: string}>
     */
    private function systemPrompt(): array
    {
        return [
            ['type' => 'text', 'text' => self::scriptOficial()],
            ['type' => 'text', 'text' => (string) file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'))],
        ];
    }

    public static function caminhoScriptOficial(): string
    {
        return resource_path('prompts/script_oficial_descricao.md');
    }

    public static function scriptOficial(): string
    {
        $texto = @file_get_contents(self::caminhoScriptOficial());
        if ($texto === false || trim($texto) === '') {
            throw new GeracaoTituloDescricaoException('Script oficial de descrição não encontrado.');
        }

        return $texto;
    }

    /**
     * @return array<string, mixed>
     */
    private function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'descricao' => [
                    'type' => 'string',
                    'description' => 'Descrição final do anúncio, pronta para publicar, seguindo o script oficial.',
                ],
            ],
            'required' => ['descricao'],
        ];
    }
}
