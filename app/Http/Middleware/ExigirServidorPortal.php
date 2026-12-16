<?php

namespace App\Http\Middleware;

use App\Services\PortalSsoService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rotas chamadas só pelo servidor do Portal, com o segredo compartilhado (sem sessão nem cookie). */
class ExigirServidorPortal
{
    public function __construct(private readonly PortalSsoService $portal) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->portal->ligado()) {
            return response()->json(['message' => 'Não encontrado.'], 404);
        }
        if (! hash_equals(config('portal.segredo'), (string) $request->bearerToken())) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }

        return $next($request)->setCache(['no_store' => true, 'private' => true]);
    }
}
