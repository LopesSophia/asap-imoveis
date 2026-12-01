<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Usado sempre depois de GarantirAcessoAutorizado. */
class ExigirAdministrador
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user || ! $user->ehAdministrador()) {
            abort(403, 'Acesso restrito ao administrador.');
        }

        return $next($request);
    }
}
