<?php

namespace App\Services;

use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Models\VinculoPortal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Abre a sessão do corretor no navegador aprovado. Caminho único do login
 * com senha e da entrada pelo Portal: quem chama já conferiu a identidade, a
 * conta ativa e o navegador.
 */
class EntradaCorretorService
{
    public function __construct(
        private readonly DispositivoCorretorService $navegadores,
        private readonly SenhaUsuarioService $senhas,
    ) {}

    public function entrar(Request $request, User $user, DispositivoCorretor $navegador, ?VinculoPortal $vinculo = null): void
    {
        $sessao = $request->session();
        $sessao->forget([DispositivoCorretorService::CHAVE_LOGIN_PENDENTE, PortalSsoService::CHAVE_SESSAO]);
        Auth::guard('web')->login($user);
        $sessao->regenerate();
        $sessao->put(DispositivoCorretorService::CHAVE_SESSAO, $navegador->id);
        if ($vinculo) {
            $sessao->put(PortalSsoService::CHAVE_SESSAO, $vinculo->id);
        }
        $this->navegadores->registrarSessao($navegador, $sessao->getId(), $request->ip());
        $this->senhas->marcarSessao($request, $user);
    }
}
