<?php

namespace App\Http\Middleware;

use App\Models\ImovelStaging;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolamento por rascunho (proteção contra IDOR), como VistoriaAccessService
 * no APP Vistoria: toda rota com {imovelStaging} — inclusive fotos, edições,
 * descrição, pacote e arquivos de imagem — só atende o corretor dono do
 * rascunho (ou o administrador). Para os demais responde 404, sem revelar
 * se o rascunho existe.
 *
 * Sempre depois de GarantirAcessoAutorizado (usuário já autenticado).
 */
class GarantirDonoRascunho
{
    public function handle(Request $request, Closure $next): Response
    {
        $parametro = $request->route('imovelStaging');

        if ($parametro === null) {
            return $next($request);
        }

        $staging = $parametro instanceof ImovelStaging
            ? $parametro
            : ImovelStaging::query()->whereKey($parametro)->first(['id', 'corretor_id']);

        /** @var User|null $user */
        $user = $request->user();

        if (! $user || ! $staging || ! $this->podeAcessar($user, $staging)) {
            abort(404);
        }

        return $next($request);
    }

    private function podeAcessar(User $user, ImovelStaging $staging): bool
    {
        return $user->ehAdministrador() || (int) $staging->corretor_id === (int) $user->id;
    }
}
