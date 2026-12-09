<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\DispositivoCorretorException;
use App\Http\Controllers\Controller;
use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Services\DispositivoCorretorService;
use App\Services\SenhaUsuarioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Login do ASAP.
 *
 * Administrador: e-mail + senha.
 * Corretor: e-mail + senha, aceitos só a partir do navegador aprovado
 * (cookie persistente). Em navegador novo, a senha correta leva a
 * "Solicitar liberação deste navegador" e nenhuma sessão é emitida até a
 * aprovação do administrador.
 */
class LoginController extends Controller
{
    public function __construct(
        private readonly DispositivoCorretorService $navegadores,
        private readonly SenhaUsuarioService $senhas,
    ) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = User::query()->where('email', mb_strtolower(trim($dados['email'])))->first();

        // Mensagem única para conta inexistente, senha errada ou conta inativa
        // (não facilitar enumeração de contas).
        if (! $user || ! $user->ativo || ! Hash::check($dados['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Credenciais inválidas.']);
        }

        $request->session()->regenerate();

        if ($user->ehAdministrador()) {
            Auth::guard('web')->login($user);
            $this->senhas->marcarSessao($request, $user);

            return $user->senha_temporaria
                ? redirect()->route('minha-conta.senha.edit')
                : redirect()->intended(route('admin.acessos.index'));
        }

        $navegador = $this->navegadores->navegadorDe($user, $this->tokenDoCookie($request));

        if ($navegador?->status === DispositivoCorretor::STATUS_ATIVO) {
            return $this->entrarCorretor($request, $user, $navegador);
        }

        if ($navegador?->status === DispositivoCorretor::STATUS_PENDENTE) {
            return redirect()->route('acesso.pendente');
        }

        // Navegador novo (ou pedido recusado): só a etapa de solicitar.
        $request->session()->put(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE, [
            'user_id' => $user->id,
            'recusado' => $navegador?->status === DispositivoCorretor::STATUS_RECUSADO,
            'expira' => now()->addMinutes((int) config('acesso.login_pendente_minutos'))->getTimestamp(),
        ]);

        return redirect()->route('login.navegador');
    }

    public function navegador(Request $request): View|RedirectResponse
    {
        $user = $this->usuarioDaEtapa($request);
        if (! $user) {
            return redirect()->route('login')->with('aviso', 'Entre novamente com e-mail e senha.');
        }

        return view('auth.login-navegador', [
            'nome' => $user->name,
            'recusado' => (bool) ($request->session()->get(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE)['recusado'] ?? false),
            'mensagemRecusado' => DispositivoCorretorService::MENSAGEM_RECUSADO,
        ]);
    }

    public function solicitar(Request $request): RedirectResponse
    {
        $user = $this->usuarioDaEtapa($request);
        if (! $user) {
            return redirect()->route('login')->with('aviso', 'Entre novamente com e-mail e senha.');
        }

        $request->validate(['nome' => ['nullable', 'string', 'max:120']]);

        try {
            [, $token] = $this->navegadores->solicitar($user, $this->tokenDoCookie($request), $request->input('nome'), $request->ip(), $request->userAgent());
        } catch (DispositivoCorretorException $e) {
            $request->session()->forget(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE);

            return redirect()->route('login')->with('aviso', $e->getMessage().' Entre novamente.');
        }

        $request->session()->forget(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE);

        return redirect()->route('acesso.pendente')->withCookie($this->cookieDoNavegador($token));
    }

    public function pendente(): View
    {
        return view('auth.acesso-pendente', ['mensagem' => DispositivoCorretorService::MENSAGEM_AGUARDANDO]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        // O cookie do navegador fica: sair não desfaz a aprovação.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    // ------------------------------------------------------------------

    private function entrarCorretor(Request $request, User $user, DispositivoCorretor $navegador): RedirectResponse
    {
        $request->session()->forget(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(DispositivoCorretorService::CHAVE_SESSAO, $navegador->id);
        $this->navegadores->registrarSessao($navegador, $request->session()->getId(), $request->ip());
        $this->senhas->marcarSessao($request, $user);

        return $user->senha_temporaria
            ? redirect()->route('minha-conta.senha.edit')
            : redirect()->intended(url('/asap'));
    }

    private function usuarioDaEtapa(Request $request): ?User
    {
        $etapa = $request->session()->get(DispositivoCorretorService::CHAVE_LOGIN_PENDENTE);

        if (! is_array($etapa) || ($etapa['expira'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        $user = User::find($etapa['user_id'] ?? null);

        return $user && $user->ativo && ! $user->ehAdministrador() ? $user : null;
    }

    private function tokenDoCookie(Request $request): ?string
    {
        $valor = $request->cookie(config('acesso.cookie_navegador'));

        return is_string($valor) ? $valor : null;
    }

    /** Persistente, HttpOnly, SameSite; Secure em produção (ou se configurado). */
    private function cookieDoNavegador(string $token): Cookie
    {
        $secure = config('acesso.cookie_secure') ?? app()->isProduction();

        return cookie(
            config('acesso.cookie_navegador'),
            $token,
            (int) config('acesso.cookie_dias') * 24 * 60,
            '/',
            null,
            $secure,
            true,
            false,
            config('acesso.cookie_same_site', 'lax'),
        );
    }
}
