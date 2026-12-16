<?php

namespace App\Http\Controllers;

use App\Services\ProvisionamentoPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Contas de corretor autorizadas no cadastro do Portal (rotas sob portal.servidor). */
class ProvisionamentoPortalController extends Controller
{
    public function __construct(private readonly ProvisionamentoPortalService $contas) {}

    public function previa(Request $request): JsonResponse
    {
        $dados = $request->validate(['pessoas' => ['present', 'array', 'max:500'], ...$this->regrasPessoa('pessoas.*')]);

        return response()->json(['resultados' => array_map(
            fn (array $p) => ['id' => $p['id'], ...$this->contas->avaliar($p)],
            $dados['pessoas'],
        )]);
    }

    public function liberar(Request $request): JsonResponse
    {
        $dados = $request->validate([
            ...$this->regrasPessoa('pessoa'),
            'autorizado_por' => ['required', 'string', 'max:100'],
            'esperado' => ['nullable', 'array'],
            'esperado.acao' => ['required_with:esperado', 'string'],
            'esperado.conta_id' => ['nullable', 'integer'],
        ]);
        $esperado = isset($dados['esperado'])
            ? ['acao' => $dados['esperado']['acao'], 'conta_id' => $dados['esperado']['conta_id'] ?? null]
            : null;

        $r = $this->contas->liberar($dados['pessoa'], $esperado, $dados['autorizado_por'], $request->ip());
        Log::info('portal.provisionamento', ['portal_user_id' => $dados['pessoa']['id'], 'acao' => $r['acao'], 'motivo' => $r['motivo'], 'user_id' => $r['conta']['id'] ?? null]);

        return response()->json(['id' => $dados['pessoa']['id'], ...$r]);
    }

    private function regrasPessoa(string $campo): array
    {
        return [
            $campo => ['required', 'array'],
            "$campo.id" => ['required', 'integer:strict', 'min:1'],
            "$campo.usuario" => ['required', 'string', 'max:100'],
            "$campo.nome" => ['required', 'string', 'max:255'],
            "$campo.email" => ['present', 'nullable', 'string', 'email', 'max:255'],
        ];
    }
}
