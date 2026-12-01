<?php

namespace App\Services;

use App\Exceptions\ExtracaoImovelException;
use Illuminate\Support\Facades\Http;

class ExtracaoImovelService
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const ANTHROPIC_VERSION = '2023-06-01';

    private const TOOL_NAME = 'extrair_dados_imovel';

    /**
     * Extrai os dados estruturados do imóvel a partir do texto livre do corretor.
     *
     * @return array<string, mixed>
     */
    public function extrair(string $textoLivre): array
    {
        $apiKey = config('services.anthropic.key');

        if (empty($apiKey)) {
            throw new ExtracaoImovelException('ANTHROPIC_API_KEY não está configurada no .env.');
        }

        $resposta = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => self::ANTHROPIC_VERSION,
            'content-type' => 'application/json',
        ])->post(self::ENDPOINT, [
            'model' => config('services.anthropic.model'),
            'max_tokens' => 1024,
            'system' => $this->systemPrompt(),
            'messages' => [
                ['role' => 'user', 'content' => $textoLivre],
            ],
            'tools' => [
                [
                    'name' => self::TOOL_NAME,
                    'description' => 'Extrai os dados estruturados do imóvel a partir da fala do corretor.',
                    'input_schema' => $this->inputSchema(),
                ],
            ],
            'tool_choice' => ['type' => 'tool', 'name' => self::TOOL_NAME],
        ]);

        if ($resposta->failed()) {
            $mensagem = $resposta->json('error.message') ?? $resposta->body();

            throw new ExtracaoImovelException(
                "Falha ao chamar a API da Anthropic (HTTP {$resposta->status()}): {$mensagem}"
            );
        }

        $blocoToolUse = collect($resposta->json('content', []))
            ->firstWhere('type', 'tool_use');

        if (! $blocoToolUse || ! isset($blocoToolUse['input'])) {
            throw new ExtracaoImovelException('A resposta da Anthropic não trouxe o tool_use esperado.');
        }

        return self::normalizarCondicaoMobilia($blocoToolUse['input'], $textoLivre);
    }

    /**
     * Rede de segurança determinística sobre a condição de mobília
     * extraída pela IA (a fala do corretor prevalece sobre a IA):
     *
     *  - "semimobiliado" / "semi mobiliado" / "parcialmente mobiliado" no
     *    texto → semimobiliado, sempre (nunca mobiliado=true);
     *  - "sem mobília" / "sem móveis" / "imóvel vazio" / "não é
     *    mobiliado" → sem_mobilia;
     *  - "mobiliado" isolado / "vem com os móveis" → mobiliado;
     *  - nenhuma declaração sobre mobília → null, mesmo que a IA tenha
     *    deduzido algo de armários planejados ou guarda-roupas.
     *
     * O booleano legado "mobiliado" nunca sai da extração: ele é derivado
     * da condição canônica ao salvar.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public static function normalizarCondicaoMobilia(array $dados, string $texto): array
    {
        $legado = $dados['mobiliado'] ?? null;
        unset($dados['mobiliado']);

        $sugerida = $dados['condicao_mobilia'] ?? ($legado === true ? 'mobiliado' : null);
        $dados['condicao_mobilia'] = self::condicaoMobiliaDoTexto($texto)
            ?? (in_array($sugerida, ['mobiliado', 'semimobiliado', 'sem_mobilia'], true)
                && preg_match('/\b(mobiliad\p{L}*|mob[ií]lia|m[oó]veis)\b/iu', $texto)
                ? $sugerida
                : null);

        return $dados;
    }

    /** Condição de mobília DECLARADA no texto, ou null se não houver declaração. */
    public static function condicaoMobiliaDoTexto(string $texto): ?string
    {
        if (preg_match('/\bsemi[\s-]?mobiliad[oa]s?\b|\b(parcialmente|meio)\s+mobiliad[oa]s?\b/iu', $texto)) {
            return 'semimobiliado';
        }
        if (preg_match('/\bsem\s+(nenhum\s+|nenhuma\s+)?(m[oó]veis|mob[ií]lia)\b|\bn[aã]o\s+(é\s+|est[aá]\s+|vem\s+)?mobiliad[oa]\b|\bdesmobiliad[oa]\b|\b(im[oó]vel|apartamento|apto|ap[eê]|unidade|casa)\s+(est[aá]\s+|é\s+|entregue\s+)?vazi[oa]\b/iu', $texto)) {
            return 'sem_mobilia';
        }
        if (preg_match('/(?<![\p{L}-])mobiliad[oa]s?\b|\bvem\s+com\s+(os\s+|todos\s+os\s+)?m[oó]veis\b|\bcom\s+(toda\s+a\s+)?mob[ií]lia\b/iu', $texto)) {
            return 'mobiliado';
        }

        return null;
    }

    private function systemPrompt(): string
    {
        return file_get_contents(resource_path('prompts/extracao_imovel_etapa1.md'));
    }

    /**
     * @return array<string, mixed>
     */
    private function inputSchema(): array
    {
        return json_decode(
            file_get_contents(app_path('Schemas/imovel_extracao.schema.json')),
            true
        );
    }
}
