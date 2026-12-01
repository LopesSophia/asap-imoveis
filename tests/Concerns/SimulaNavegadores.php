<?php

namespace Tests\Concerns;

use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Services\DispositivoCorretorService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;

/**
 * Navegadores independentes para testes de acesso: cada um com o próprio
 * pote de cookies (sessão + cookie persistente do navegador); cada
 * requisição começa com guard/sessão/redirector zerados, como requisições
 * HTTP reais.
 */
trait SimulaNavegadores
{
    /** @var array<string, array<string, string>> nome do navegador => [cookie => valor] */
    private array $potes = [];

    protected function prepararNavegadores(): void
    {
        config(['session.driver' => 'database']);

        // Os fluxos repetem o login muitas vezes no mesmo minuto; o limite de
        // tentativas não é o assunto destes testes.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function senhaDe(string $nav, string $ip, User $user, string $senha): TestResponse
    {
        return $this->req($nav, $ip, 'POST', route('login.store'), ['email' => $user->email, 'password' => $senha]);
    }

    /** Senha correta em navegador novo + clique em "Solicitar liberação deste navegador". */
    protected function solicitarNavegadorDe(string $nav, User $user, string $senha, ?string $nome, string $ip = '203.0.113.10'): TestResponse
    {
        $this->senhaDe($nav, $ip, $user, $senha)->assertRedirect(route('login.navegador'));

        return $this->req($nav, $ip, 'POST', route('login.navegador.solicitar'), ['nome' => $nome]);
    }

    /** Solicita pelo fluxo real e aprova direto no serviço. */
    protected function autorizarNavegadorDe(string $nav, User $user, string $senha, string $nome, User $admin): DispositivoCorretor
    {
        $this->solicitarNavegadorDe($nav, $user, $senha, $nome)->assertRedirect(route('acesso.pendente'));
        $pedido = DispositivoCorretor::where('user_id', $user->id)->where('status', 'pendente')->sole();
        $atual = DispositivoCorretor::where('user_id', $user->id)->where('status', 'ativo')->first();

        return app(DispositivoCorretorService::class)->aprovar($pedido, $admin, $atual?->id, '192.0.2.1');
    }

    /** Senha no navegador aprovado: entra direto (sem PIN, sem chave de acesso). */
    protected function entrarDe(string $nav, User $user, string $senha, string $ip = '203.0.113.10'): TestResponse
    {
        return $this->senhaDe($nav, $ip, $user, $senha)->assertRedirect(url('/asap'));
    }

    protected function cookieDe(string $nav, string $nome): ?string
    {
        return $this->potes[$nav][$nome] ?? null;
    }

    protected function definirCookie(string $nav, string $nome, ?string $valor): void
    {
        if ($valor === null) {
            unset($this->potes[$nav][$nome]);
        } else {
            $this->potes[$nav][$nome] = $valor;
        }
    }

    /** Fecha o navegador: some o cookie de sessão; o persistente fica. */
    protected function fecharNavegador(string $nav): void
    {
        $this->definirCookie($nav, config('session.cookie'), null);
    }

    /** Requisição isolada: guard/sessão/redirector zerados, só os cookies deste navegador. */
    protected function req(string $nav, string $ip, string $metodo, string $uri, array $dados = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('redirect');
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->serverVariables = ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/158.0 Teste'];
        $this->withCredentials();

        foreach ($this->potes[$nav] ?? [] as $nome => $valor) {
            $this->withCookie($nome, $valor);
        }

        $resposta = match ($metodo) {
            'GET' => $this->get($uri),
            'POST' => $this->post($uri, $dados),
            'GETJSON' => $this->getJson($uri),
            'POSTJSON' => $this->postJson($uri, $dados),
            'PUTJSON' => $this->putJson($uri, $dados),
            'DELETEJSON' => $this->deleteJson($uri, $dados),
        };

        foreach ($resposta->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->potes[$nav][$cookie->getName()]);
            } elseif (in_array($cookie->getName(), [config('session.cookie'), config('acesso.cookie_navegador')], true)) {
                $this->potes[$nav][$cookie->getName()] = $resposta->getCookie($cookie->getName())->getValue();
            }
        }

        return $resposta;
    }
}
