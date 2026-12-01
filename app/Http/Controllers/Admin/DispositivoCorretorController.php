<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\DispositivoCorretorException;
use App\Http\Controllers\Controller;
use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Services\DispositivoCorretorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DispositivoCorretorController extends Controller
{
    public function __construct(private readonly DispositivoCorretorService $dispositivos) {}

    public function index(): View
    {
        $pendentes = DispositivoCorretor::with('user')
            ->where('status', DispositivoCorretor::STATUS_PENDENTE)
            ->orderBy('solicitado_em')
            ->get();

        $ativos = DispositivoCorretor::with(['user', 'decididoPor'])
            ->where('status', DispositivoCorretor::STATUS_ATIVO)
            ->orderByDesc('decidido_em')
            ->get();

        $ativosPorUsuario = $ativos->keyBy('user_id');

        $recusados = DispositivoCorretor::with(['user', 'decididoPor'])
            ->where('status', DispositivoCorretor::STATUS_RECUSADO)
            ->orderByDesc('decidido_em')
            ->limit(30)
            ->get();

        $auditoria = AuditoriaAcesso::with(['user', 'admin'])
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return view('admin.acessos', compact('pendentes', 'ativos', 'ativosPorUsuario', 'recusados', 'auditoria'));
    }

    /** Indicador do botão "Liberar acesso" (consultado periodicamente pelo painel). */
    public function pendentes(): JsonResponse
    {
        return response()
            ->json(['pendentes' => DispositivoCorretor::where('status', DispositivoCorretor::STATUS_PENDENTE)->count()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function aprovar(Request $request, DispositivoCorretor $dispositivo): RedirectResponse|JsonResponse
    {
        $dados = $request->validate(['substituir_dispositivo_id' => ['nullable', 'integer']]);
        $substituir = isset($dados['substituir_dispositivo_id']) ? (int) $dados['substituir_dispositivo_id'] : null;

        return $this->executar(
            $request,
            fn (User $admin) => $this->dispositivos->aprovar($dispositivo, $admin, $substituir, $request->ip()),
            "Navegador \"{$dispositivo->rotulo()}\" autorizado.",
        );
    }

    public function recusar(Request $request, DispositivoCorretor $dispositivo): RedirectResponse|JsonResponse
    {
        return $this->executar(
            $request,
            fn (User $admin) => $this->dispositivos->recusar($dispositivo, $admin),
            "Pedido do navegador \"{$dispositivo->rotulo()}\" recusado.",
        );
    }

    public function revogar(Request $request, DispositivoCorretor $dispositivo): RedirectResponse|JsonResponse
    {
        return $this->executar(
            $request,
            fn (User $admin) => $this->dispositivos->revogar($dispositivo, $admin, $request->ip()),
            "Navegador \"{$dispositivo->rotulo()}\" revogado.",
        );
    }

    private function executar(Request $request, callable $acao, string $sucesso): RedirectResponse|JsonResponse
    {
        try {
            $acao($request->user());
        } catch (DispositivoCorretorException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('erro', $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $sucesso]);
        }

        return back()->with('sucesso', $sucesso);
    }
}
