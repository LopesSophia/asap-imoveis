<?php

namespace App\Services\RelevanciaCondominio;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Busca web (ferramenta web_search da Anthropic) por fontes públicas sobre
 * o edifício/condomínio. Proteção contra invenção: uma evidência só é
 * aceita se a URL estiver entre os resultados que a busca DEVOLVEU de fato
 * (blocos web_search_tool_result) — URL citada pela IA sem ter vindo da
 * busca é descartada. Volume de buscas nunca é obtido daqui (não é um
 * provedor autorizado desse dado).
 *
 * Usa a versão básica da ferramenta (web_search_20250305), como o
 * BuscaAnoConstrucaoService: os resultados chegam em blocos
 * web_search_tool_result com as URLs, o que permite a verificação acima.
 */
class AnthropicWebSearchCondominioProvider implements ProvedorRelevanciaCondominio
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const ANTHROPIC_VERSION = '2023-06-01';

    private const TOOL_REGISTRO = 'registrar_evidencias';

    private const TIPOS = ['avaliacoes', 'noticia', 'guia_ou_diretorio', 'site_oficial', 'portal_imobiliario', 'rede_social', 'outro'];

    public function nome(): string
    {
        return 'anthropic_web_search';
    }

    public function disponivel(): bool
    {
        return (bool) config('condominio_relevancia.provedores.anthropic_web_search.habilitado')
            && ! empty(config('services.anthropic.key'));
    }

    public function pesquisar(ConsultaCondominio $consulta): ResultadoProvedor
    {
        if (! $this->disponivel()) {
            return ResultadoProvedor::naoExecutado($this->nome(), 'ANTHROPIC_API_KEY não configurada ou provedor desabilitado.');
        }

        $mensagens = [['role' => 'user', 'content' => $this->pedido($consulta)]];
        $urlsDaBusca = [];
        $registro = null;
        $maxContinuacoes = (int) config('condominio_relevancia.provedores.anthropic_web_search.max_continuacoes', 2);

        for ($chamada = 0; $chamada <= $maxContinuacoes; $chamada++) {
            try {
                $resposta = Http::timeout((int) config('condominio_relevancia.provedores.anthropic_web_search.timeout', 120))
                    ->withHeaders([
                        'x-api-key' => config('services.anthropic.key'),
                        'anthropic-version' => self::ANTHROPIC_VERSION,
                        'content-type' => 'application/json',
                    ])
                    ->post(self::ENDPOINT, [
                        'model' => config('services.anthropic.model'),
                        'max_tokens' => 4096,
                        'system' => $this->systemPrompt(),
                        'messages' => $mensagens,
                        'tools' => [
                            [
                                'type' => 'web_search_20250305',
                                'name' => 'web_search',
                                'max_uses' => (int) config('condominio_relevancia.provedores.anthropic_web_search.max_buscas', 5),
                            ],
                            [
                                'name' => self::TOOL_REGISTRO,
                                'description' => 'Registra, ao final da pesquisa, as evidências públicas encontradas sobre o edifício/condomínio.',
                                'input_schema' => $this->schemaRegistro(),
                            ],
                        ],
                    ]);
            } catch (Throwable $e) {
                Log::warning('AnthropicWebSearchCondominioProvider: falha de conexão.', ['mensagem' => $e->getMessage()]);

                return ResultadoProvedor::naoExecutado($this->nome(), 'Falha de conexão com a pesquisa web.');
            }

            if ($resposta->failed()) {
                return ResultadoProvedor::naoExecutado($this->nome(), 'Pesquisa web respondeu HTTP '.$resposta->status().'.');
            }

            $conteudo = (array) $resposta->json('content', []);
            foreach ($conteudo as $bloco) {
                // Erro da ferramenta vem como objeto (não lista) em content.
                if (($bloco['type'] ?? '') === 'web_search_tool_result' && is_array($bloco['content'] ?? null) && array_is_list($bloco['content'])) {
                    foreach ($bloco['content'] as $resultado) {
                        if (! empty($resultado['url'])) {
                            $urlsDaBusca[self::normalizarUrl((string) $resultado['url'])] = true;
                        }
                    }
                }
                if (($bloco['type'] ?? '') === 'tool_use' && ($bloco['name'] ?? '') === self::TOOL_REGISTRO) {
                    $registro = (array) ($bloco['input'] ?? []);
                }
            }

            if ($registro !== null || $resposta->json('stop_reason') !== 'pause_turn') {
                break;
            }

            // pause_turn: reenvia o turno do assistente para a busca continuar.
            $mensagens[] = ['role' => 'assistant', 'content' => $conteudo];
        }

        if ($registro === null) {
            return ResultadoProvedor::naoExecutado($this->nome(), 'A pesquisa web não devolveu um registro de evidências.');
        }

        $evidencias = [];
        $descartadas = 0;
        foreach ((array) ($registro['evidencias'] ?? []) as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '' || ! isset($urlsDaBusca[self::normalizarUrl($url)])) {
                $descartadas++;

                continue;
            }
            $tipo = in_array($item['tipo'] ?? null, self::TIPOS, true) ? $item['tipo'] : 'outro';
            $evidencias[] = [
                'url' => $url,
                'dominio' => ResultadoProvedor::dominioDe($url),
                'tipo' => $tipo,
                'descricao' => mb_substr(trim((string) ($item['descricao'] ?? '')), 0, 300),
                'endereco_confere' => ($item['endereco_confere'] ?? false) === true,
                'avaliacoes' => is_numeric($item['quantidade_avaliacoes'] ?? null) ? (int) $item['quantidade_avaliacoes'] : null,
                'nota' => is_numeric($item['nota'] ?? null) ? (float) $item['nota'] : null,
                'volume_buscas' => null,
            ];
        }

        return new ResultadoProvedor($this->nome(), true, $evidencias, null, $descartadas);
    }

    private function pedido(ConsultaCondominio $consulta): string
    {
        return "Edifício/condomínio: {$consulta->nome}\nEndereço do cadastro: {$consulta->endereco()}\n"
            .'Pesquise fontes públicas sobre ESTE empreendimento (no endereço acima) e registre as evidências com a ferramenta '.self::TOOL_REGISTRO.'.';
    }

    private function systemPrompt(): string
    {
        return 'Você coleta evidências públicas e verificáveis sobre um edifício/condomínio residencial no Brasil, para uma análise interna. '
            .'Busque pelo nome combinado com o endereço, bairro e cidade, para não confundir com homônimos. '
            .'Registre somente páginas que a busca retornou, com a URL exata. Para cada uma, informe o tipo da fonte, uma descrição curta do que a página mostra '
            .'e se o endereço da página confere com o do cadastro (endereco_confere). '
            .'Anúncios de venda ou locação em portais imobiliários devem ser marcados como portal_imobiliario. '
            .'Informe quantidade de avaliações e nota SOMENTE quando a página mostrar esses números; caso contrário, use null. Nunca estime números nem volume de buscas. '
            .'Se não encontrar o empreendimento no endereço informado, registre evidencias vazio e identidade_confirmada false. '
            .'Ao terminar, chame '.self::TOOL_REGISTRO.' uma única vez.';
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaRegistro(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'identidade_confirmada' => ['type' => 'boolean'],
                'evidencias' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'url' => ['type' => 'string'],
                            'tipo' => ['type' => 'string', 'enum' => self::TIPOS],
                            'descricao' => ['type' => 'string'],
                            'endereco_confere' => ['type' => 'boolean'],
                            'quantidade_avaliacoes' => ['type' => ['integer', 'null']],
                            'nota' => ['type' => ['number', 'null']],
                        ],
                        'required' => ['url', 'tipo', 'descricao', 'endereco_confere'],
                    ],
                ],
            ],
            'required' => ['identidade_confirmada', 'evidencias'],
        ];
    }

    private static function normalizarUrl(string $url): string
    {
        $url = mb_strtolower(trim($url));
        $url = (string) preg_replace('#^https?://(www\.)?#', '', $url);

        return rtrim((string) preg_replace('/[?#].*$/', '', $url), '/');
    }
}
