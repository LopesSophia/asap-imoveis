<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\VinculoPortal;
use App\Services\DispositivoCorretorService;
use App\Services\PortalSsoService;
use App\Services\SenhaUsuarioService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Porta única de todas as páginas e APIs protegidas do ASAP.
 *
 * A cada requisição (inclusive em sessões já abertas e links diretos):
 *  - exige usuário autenticado e ativo;
 *  - para corretor, exige que o navegador gravado na sessão continue sendo
 *    o navegador ativo da conta e que a requisição traga o cookie dele.
 *    Troca ou revogação apagam o navegador antigo e destroem as sessões
 *    dele no servidor; esta checagem é a segunda barreira.
 * O IP ($request->ip(), via proxies confiáveis) é só registrado para auditoria.
 */
class GarantirAcessoAutorizado
{
    /** Rotas liberadas enquanto a conta ainda usa senha temporária. */
    private const ROTAS_TROCA_DE_SENHA = ['minha-conta.senha.edit', 'minha-conta.senha.update'];

    public function __construct(
        private readonly DispositivoCorretorService $dispositivos,
        private readonly SenhaUsuarioService $senhas,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            return $this->negar($request, 'Faça login para continuar.', 'nao_autenticado', 401);
        }

        if (! $user->ativo) {
            $this->encerrarSessao($request);

            return $this->negar($request, 'Credenciais inválidas.', 'conta_inativa', 401);
        }

        // Senha trocada ou redefinida depois que esta sessão foi aberta.
        if (! $this->senhas->sessaoEmDia($request, $user)) {
            $this->encerrarSessao($request);

            return $this->negar($request, 'Sua senha foi alterada. Entre novamente com a senha nova.', 'senha_alterada', 401);
        }

        if (! $user->ehAdministrador()) {
            $token = $request->cookie(config('acesso.cookie_navegador'));

            if (! $this->dispositivos->sessaoValida($user, $request->session()->get(DispositivoCorretorService::CHAVE_SESSAO), $token, $request->ip())) {
                $this->encerrarSessao($request);

                return $this->negar($request, 'Este navegador não está mais autorizado. Entre novamente para solicitar liberação.', 'navegador_nao_autorizado', 403);
            }
        }

        // Sessão aberta pelo Portal: só vale enquanto o vínculo que a abriu existir.
        $vinculoId = $user->ehAdministrador() ? null : $request->session()->get(PortalSsoService::CHAVE_SESSAO);
        if ($vinculoId !== null && ! VinculoPortal::whereKey($vinculoId)->where('user_id', $user->id)->exists()) {
            $this->encerrarSessao($request);

            return $this->negar($request, 'Seu acesso pelo Portal foi removido. Entre com seu e-mail e senha do ASAP.', 'vinculo_portal_removido', 401);
        }

        // Senha inicial ou redefinida pelo administrador: primeiro a senha pessoal.
        // (quem entrou pelo Portal não usa a senha do ASAP.)
        if ($user->senha_temporaria && $vinculoId === null && ! $request->routeIs(...self::ROTAS_TROCA_DE_SENHA)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Escolha sua senha pessoal para continuar.',
                    'codigo' => 'troca_de_senha_obrigatoria',
                    'url' => route('minha-conta.senha.edit'),
                ], 403);
            }

            return redirect()->route('minha-conta.senha.edit');
        }

        return $next($request);
    }

    private function encerrarSessao(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function negar(Request $request, string $mensagem, string $codigo, int $status): Response
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $mensagem,
                'codigo' => $codigo,
                'login_url' => route('login'),
            ], $status);
        }

        return redirect()->guest(route('login'))->with('aviso', $codigo === 'nao_autenticado' ? null : $mensagem);
    }
}
