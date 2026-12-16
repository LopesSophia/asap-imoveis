<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\PortalSsoException;
use App\Http\Controllers\Controller;
use App\Models\DispositivoCorretor;
use App\Models\VinculoPortal;
use App\Services\DispositivoCorretorService;
use App\Services\EntradaCorretorService;
use App\Services\PortalSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Entrada pelo Portal do Corretor. Substitui só a digitação da senha:
 *
 *   SESSÃO DO PORTAL + VÍNCULO + CONTA ATIVA + NAVEGADOR APROVADO = acesso
 *
 * O primeiro navegador de uma conta que nunca teve um é aprovado pela
 * autorização do cadastro (uso único). Troca de navegador continua pedindo a
 * aprovação do administrador. Administradores entram só com senha.
 */
class PortalSsoController extends Controller
{
    public function __construct(
        private readonly PortalSsoService $portal,
        private readonly DispositivoCorretorService $navegadores,
        private readonly EntradaCorretorService $entrada,
    ) {}

    public function iniciar(Request $request): RedirectResponse
    {
        if (! $this->portal->ligado()) {
            return redirect('/asap');
        }

        $ida = ['state' => PortalSsoService::aleatorio(), 'verificador' => PortalSsoService::aleatorio(), 'expira' => now()->addMinutes(config('portal.ida_e_volta_minutos'))->getTimestamp()];
        $request->session()->put(PortalSsoService::CHAVE_IDA, $ida);

        return redirect()->away($this->portal->urlDeAutorizacao($ida['state'], $ida['verificador']));
    }

    public function retorno(Request $request): RedirectResponse|Response
    {
        $ida = $request->session()->pull(PortalSsoService::CHAVE_IDA);
        $state = $request->query('state');
        $codigo = $request->query('codigo');

        if (! is_array($ida) || ! is_string($state) || ! is_string($codigo)
            || $ida['expira'] < now()->getTimestamp() || ! hash_equals($ida['state'], $state)) {
            return $this->recusar('O pedido de entrada expirou ou não foi iniciado neste navegador. Abra o ASAP de novo pelo Portal.');
        }

        try {
            $pessoa = $this->portal->trocarCodigo($codigo, $ida['verificador']);
        } catch (PortalSsoException $e) {
            return $this->recusar($e->getMessage(), 503);
        }

        $vinculo = VinculoPortal::with('user')->where('portal_user_id', $pessoa['id'])->first();
        $user = $vinculo?->user;

        if (! $user) {
            Log::info('portal.sso.sem_vinculo', ['portal_user_id' => $pessoa['id']]);

            return $this->recusar('Seu usuário do Portal ainda não está vinculado a uma conta do ASAP. Peça o vínculo ao administrador.');
        }
        if (! $user->ativo || $user->ehAdministrador()) {
            Log::info('portal.sso.conta_recusada', ['user_id' => $user->id]);

            return $this->recusar('Sua conta do ASAP não pode entrar pelo Portal. Fale com o administrador.');
        }

        // Quem estava logado neste navegador com outra conta sai por completo.
        if (Auth::check() && ! Auth::user()->is($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $token = $request->cookie(config('acesso.cookie_navegador'));
        $navegador = $this->navegadores->navegadorDe($user, $token);
        $cookie = null;

        if ($navegador?->status !== DispositivoCorretor::STATUS_ATIVO
            && $liberado = $this->portal->liberarPrimeiroNavegador($vinculo, $token, $request->ip(), $request->userAgent())) {
            [$navegador, $token] = $liberado;
            $cookie = DispositivoCorretorService::cookie($token);
        }

        if ($navegador?->status === DispositivoCorretor::STATUS_PENDENTE) {
            return redirect()->route('acesso.pendente');
        }
        if ($navegador?->status !== DispositivoCorretor::STATUS_ATIVO) {
            // Mesma etapa do login com senha: solicitar e aguardar o administrador.
            $this->navegadores->abrirPedidoDeLiberacao($request, $user, $navegador);

            return redirect()->route('login.navegador');
        }

        $this->entrada->entrar($request, $user, $navegador, $vinculo);
        Log::info('portal.sso.entrada', ['user_id' => $user->id, 'dispositivo_id' => $navegador->id, 'ip' => $request->ip()]);

        $destino = redirect(url('/asap'));

        return $cookie ? $destino->withCookie($cookie) : $destino;
    }

    private function recusar(string $mensagem, int $status = 403): Response
    {
        return response()->view('auth.portal-recusado', ['mensagem' => $mensagem], $status);
    }
}
