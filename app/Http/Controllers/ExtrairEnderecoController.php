<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExtrairEnderecoRequest;
use App\Services\EnderecoValidator;
use App\Services\ExtracaoEnderecoService;
use App\Support\EnderecoTexto;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Endereço do campo próprio da tela inicial → componentes para a revisão.
 *
 * O texto digitado nunca se perde:
 *  - IA disponível: o resultado dela vale; campos que ela deixar vazios são
 *    completados com o que está literalmente no texto (EnderecoTexto);
 *  - IA indisponível ou com resposta inválida: responde 200 com o que der
 *    para identificar do próprio texto e sinaliza "consulta_indisponivel";
 *  - em todos os casos devolve "endereco_informado" (o texto original).
 */
class ExtrairEnderecoController extends Controller
{
    private const CAMPOS = ['logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'estado', 'cep'];

    public function __invoke(ExtrairEnderecoRequest $request, ExtracaoEnderecoService $service): JsonResponse
    {
        $texto = (string) $request->validated('texto');
        $doTexto = EnderecoTexto::interpretar($texto);

        try {
            $endereco = $service->extrair($texto);
            $origem = 'ia';
        } catch (Throwable $e) {
            Log::warning('ExtrairEnderecoController: extração por IA indisponível; usando o texto digitado.', [
                'mensagem' => $e->getMessage(),
            ]);

            $endereco = $doTexto + ['confianca' => 'baixa'];
            $origem = 'texto';
        }

        foreach (self::CAMPOS as $campo) {
            $valor = $endereco[$campo] ?? null;
            if ($valor === null || (is_string($valor) && trim($valor) === '')) {
                $endereco[$campo] = $doTexto[$campo];
            }
        }
        if (empty($endereco['numero']) && $doTexto['sem_numero']) {
            $endereco['sem_numero'] = true;
        }
        if (! empty($endereco['estado'])) {
            $endereco['estado'] = mb_strtoupper(mb_substr(trim((string) $endereco['estado']), 0, 2));
        }

        $endereco['completo'] = $origem === 'ia' && EnderecoValidator::completo($endereco);
        $endereco['origem'] = $origem;
        $endereco['consulta_indisponivel'] = $origem === 'texto';
        $endereco['endereco_informado'] = $texto;

        return response()->json($endereco, 200);
    }
}
