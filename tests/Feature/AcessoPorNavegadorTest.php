<?php

namespace Tests\Feature;

use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\SessaoDispositivo;
use App\Models\User;
use App\Services\DispositivoCorretorService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RotaLaravel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * Acesso por e-mail + senha + navegador aprovado pelo administrador.
 */
class AcessoPorNavegadorTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private User $corretor;

    private User $admin;

    private ImovelStaging $staging;

    private ImovelStagingFoto $foto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();

        $this->corretor = User::factory()->create(['email' => 'corretor@asap.test', 'password' => 'senha-corretor']);
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@asap.test', 'password' => 'senha-admin']);
        $this->staging = ImovelStaging::create(['corretor_id' => $this->corretor->id, 'tipo_imovel' => 'apartamento', 'status_propagacao' => 'rascunho']);
        Storage::disk('local')->put('imoveis/'.$this->staging->id.'/sala.jpg', "\xFF\xD8\xFF\xE0teste");
        $this->foto = ImovelStagingFoto::create(['imovel_staging_id' => $this->staging->id, 'caminho' => 'imoveis/'.$this->staging->id.'/sala.jpg', 'ordem' => 1]);
    }

    // ------------------------------------------------------------------
    // Primeira aprovação
    // ------------------------------------------------------------------

    public function test_senha_correta_em_navegador_novo_exige_pedido_e_aprovacao(): void
    {
        // Senha correta não emite sessão: leva à tela de pedido.
        $this->senha('A')->assertRedirect(route('login.navegador'));
        $this->req('A', '203.0.113.10', 'GET', route('login.navegador'))
            ->assertOk()->assertSee('Solicitar liberação deste navegador');
        $this->assertSemAcesso('A');

        $resposta = $this->req('A', '203.0.113.10', 'POST', route('login.navegador.solicitar'), ['nome' => 'Chrome perfil A']);
        $resposta->assertRedirect(route('acesso.pendente'));

        // Cookie persistente protegido; o servidor só tem o hash.
        $cookie = collect($resposta->headers->getCookies())->first(fn ($c) => $c->getName() === config('acesso.cookie_navegador'));
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertFalse($cookie->isSecure(), 'fora de produção o cookie não exige HTTPS');
        $this->assertGreaterThan(now()->addDays(390)->getTimestamp(), $cookie->getExpiresTime());

        $token = $this->cookieDe('A', config('acesso.cookie_navegador'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $pedido = DispositivoCorretor::sole();
        $this->assertSame('pendente', $pedido->status);
        $this->assertSame(hash('sha256', $token), $pedido->token_hash);
        $this->assertSame(0, DB::table('dispositivos_corretor')->where('token_hash', $token)->count());
        $this->assertStringNotContainsString($token, json_encode(DB::table('dispositivos_corretor')->get()));

        $this->req('A', '203.0.113.10', 'GET', route('acesso.pendente'))
            ->assertOk()->assertSee('Seu acesso aguarda liberação do administrador.');

        // Pendente: nenhuma página, API ou foto — nem depois de nova senha.
        $this->assertSemAcesso('A');
        $this->senha('A')->assertRedirect(route('acesso.pendente'));
        $this->assertSemAcesso('A');
        $this->assertSame(1, DispositivoCorretor::count());

        // Administrador aprova pelo painel.
        $this->entrarComoAdmin();
        $this->req('adm', '192.0.2.1', 'GET', route('admin.acessos.index'))->assertOk()->assertSee('Chrome perfil A');
        $this->req('adm', '192.0.2.1', 'POST', route('admin.dispositivos.aprovar', $pedido))->assertRedirect();
        $this->assertSame('ativo', $pedido->fresh()->status);

        // Só senha: entra.
        $this->senha('A')->assertRedirect(url('/asap'));
        $this->req('A', '203.0.113.10', 'GET', '/asap')->assertOk();
        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertOk();
        $this->req('A', '203.0.113.10', 'GET', $this->foto->url)->assertOk();
    }

    public function test_navegador_aprovado_entra_so_com_senha_depois_de_fechado(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        $this->fecharNavegador('A');
        $this->req('A', '203.0.113.10', 'GET', '/asap')->assertRedirect(route('login'));

        $this->entrarDe('A', $this->corretor, 'senha-corretor', '198.51.100.77');
        $this->req('A', '198.51.100.77', 'GETJSON', $this->urlApi())->assertOk();

        // Sair não desfaz a aprovação do navegador.
        $this->req('A', '198.51.100.77', 'POST', route('logout'))->assertRedirect(route('login'));
        $this->assertSemAcesso('A');
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
    }

    // ------------------------------------------------------------------
    // Troca de navegador
    // ------------------------------------------------------------------

    public function test_troca_remove_o_antigo_e_derruba_a_sessao_dele_na_hora(): void
    {
        $antigo = $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
        $sessaoAntiga = SessaoDispositivo::where('dispositivo_id', $antigo->id)->sole()->session_id;

        // Perfil B: senha certa, pedido pendente; A continua autorizado.
        $this->solicitarNavegador('B', 'Chrome B', '198.51.100.20')->assertRedirect(route('acesso.pendente'));
        $this->assertSemAcesso('B');
        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertOk();
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        $novo = DispositivoCorretor::where('status', 'pendente')->sole();
        $this->entrarComoAdmin();

        // Aprovar sem confirmar qual sai é recusado.
        $this->req('adm', '192.0.2.1', 'POSTJSON', route('admin.dispositivos.aprovar', $novo))->assertStatus(422);
        $this->assertSame('pendente', $novo->fresh()->status);

        $this->req('adm', '192.0.2.1', 'GET', route('admin.acessos.index'))->assertSee('Aprovar troca');
        $this->req('adm', '192.0.2.1', 'POSTJSON', route('admin.dispositivos.aprovar', $novo), ['substituir_dispositivo_id' => $antigo->id])->assertOk();

        // O antigo some (linha e sessões), o novo é o único ativo.
        $this->assertNull($antigo->fresh());
        $this->assertSame(0, SessaoDispositivo::where('dispositivo_id', $antigo->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('id', $sessaoAntiga)->count());
        $this->assertSame([$novo->id], DispositivoCorretor::where('user_id', $this->corretor->id)->pluck('id')->all());
        $this->req('adm', '192.0.2.1', 'GET', route('admin.acessos.index'))
            ->assertViewHas('ativos', fn ($ativos) => $ativos->pluck('nome')->all() === ['Chrome B'])
            ->assertViewHas('pendentes', fn ($p) => $p->isEmpty())
            ->assertSee('Troca de navegador');

        // Auditoria: só o evento da troca, sem o token.
        $ev = AuditoriaAcesso::sole();
        $this->assertSame(AuditoriaAcesso::TIPO_DISPOSITIVO_TROCADO, $ev->tipo);
        $this->assertSame('Chrome A', $ev->dados['dispositivo_removido']['nome']);
        $this->assertSame('Chrome B', $ev->dados['dispositivo_autorizado']['nome']);
        $this->assertArrayNotHasKey('token_hash', $ev->dados['dispositivo_removido']);

        // Sessão antiga aberta perde acesso na próxima requisição.
        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertStatus(401);
        $this->req('A', '203.0.113.10', 'GET', '/asap')->assertRedirect(route('login'));
        $this->req('A', '203.0.113.10', 'GET', $this->foto->url)->assertStatus(401);

        // A só volta com novo pedido e nova aprovação.
        $this->senha('A')->assertRedirect(route('login.navegador'));
        $this->assertSemAcesso('A');

        // B entra só com a senha.
        $this->entrarDe('B', $this->corretor, 'senha-corretor', '198.51.100.20');
        $this->req('B', '198.51.100.20', 'GETJSON', $this->urlApi())->assertOk();
    }

    public function test_sessao_antiga_bloqueada_mesmo_se_o_registro_de_sessao_falhasse(): void
    {
        // Segunda barreira: mesmo sem destruir a sessão, o middleware confere o navegador ativo.
        $antigo = $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
        SessaoDispositivo::query()->delete();

        $this->solicitarNavegador('B', 'B', '198.51.100.20');
        app(DispositivoCorretorService::class)->aprovar(DispositivoCorretor::where('status', 'pendente')->sole(), $this->admin, $antigo->id, null);

        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertStatus(403)->assertJsonPath('codigo', 'navegador_nao_autorizado');
    }

    public function test_recusa_mantem_o_navegador_atual_e_permite_novo_pedido(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
        $this->solicitarNavegador('B', 'B', '198.51.100.20');
        $pedido = DispositivoCorretor::where('status', 'pendente')->sole();

        $this->entrarComoAdmin();
        $this->req('adm', '192.0.2.1', 'POST', route('admin.dispositivos.recusar', $pedido))->assertRedirect();
        $this->assertSame('recusado', $pedido->fresh()->status);

        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertOk();
        $this->assertSemAcesso('B');

        $this->senha('B', '198.51.100.20')->assertRedirect(route('login.navegador'));
        $this->req('B', '198.51.100.20', 'GET', route('login.navegador'))->assertSee('foi recusada pelo administrador');
        $this->req('B', '198.51.100.20', 'POST', route('login.navegador.solicitar'))->assertRedirect(route('acesso.pendente'));
        $this->assertSame(['ativo', 'pendente'], DispositivoCorretor::orderBy('status')->pluck('status')->all());
        $this->assertSemAcesso('B');
    }

    public function test_novo_pedido_substitui_o_pendente_anterior(): void
    {
        $this->solicitarNavegador('B', 'B');
        $this->solicitarNavegador('C', 'C');
        $this->assertSame(['C'], DispositivoCorretor::pluck('nome')->all());
        // Clique repetido no mesmo navegador não duplica.
        $this->req('C', '203.0.113.10', 'POST', route('login.navegador.solicitar'))->assertRedirect(route('login'));
        $this->senha('C')->assertRedirect(route('acesso.pendente'));
        $this->assertSame(1, DispositivoCorretor::count());
    }

    // ------------------------------------------------------------------
    // Cookie, sessão e token
    // ------------------------------------------------------------------

    public function test_sessao_sem_o_cookie_do_navegador_nao_entra(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        // Cookie de sessão levado para outro navegador, sem o cookie persistente.
        $this->definirCookie('X', config('session.cookie'), $this->cookieDe('A', config('session.cookie')));
        $this->req('X', '198.51.100.9', 'GETJSON', $this->urlApi())->assertStatus(403)->assertJsonPath('codigo', 'navegador_nao_autorizado');
    }

    public function test_cookie_de_navegador_vale_por_conta_e_token_invalido_e_ignorado(): void
    {
        $outro = User::factory()->create(['email' => 'outro@asap.test', 'password' => 'senha-outro']);
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);

        // Outra conta no mesmo navegador precisa do próprio pedido (o token é reaproveitado).
        $this->senhaDe('A', '203.0.113.10', $outro, 'senha-outro')->assertRedirect(route('login.navegador'));
        $tokenAntes = $this->cookieDe('A', config('acesso.cookie_navegador'));
        $this->req('A', '203.0.113.10', 'POST', route('login.navegador.solicitar'))->assertRedirect(route('acesso.pendente'));
        $this->assertSame($tokenAntes, $this->cookieDe('A', config('acesso.cookie_navegador')));
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        // Token inventado: tratado como navegador novo.
        $this->definirCookie('Z', config('acesso.cookie_navegador'), 'nao-e-um-token');
        $this->senha('Z')->assertRedirect(route('login.navegador'));
        $this->definirCookie('Y', config('acesso.cookie_navegador'), str_repeat('a', 64));
        $this->senha('Y')->assertRedirect(route('login.navegador'));
    }

    public function test_cookie_e_secure_em_producao(): void
    {
        $this->app['env'] = 'production';
        // Em "production" o bypass de CSRF dos testes deixa de valer; o assunto aqui é o cookie.
        $this->withoutMiddleware([
            ValidateCsrfToken::class,
            PreventRequestForgery::class,
        ]);
        $this->senha('A')->assertRedirect(route('login.navegador'));
        $resposta = $this->req('A', '203.0.113.10', 'POST', route('login.navegador.solicitar'));
        $cookie = collect($resposta->headers->getCookies())->first(fn ($c) => $c->getName() === config('acesso.cookie_navegador'));
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_ip_e_so_auditoria(): void
    {
        $nav = $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor', '203.0.113.10');
        $this->req('A', '198.51.100.200', 'GETJSON', $this->urlApi())->assertOk();
        $this->assertSame('198.51.100.200', $nav->fresh()->ultimo_ip);
        $this->entrarDe('A', $this->corretor, 'senha-corretor', '192.0.2.99');
    }

    // ------------------------------------------------------------------
    // Conta, administração e cobertura
    // ------------------------------------------------------------------

    public function test_credenciais_invalidas_ou_conta_inativa_tem_erro_generico(): void
    {
        $this->req('a', '203.0.113.10', 'POST', route('login.store'), ['email' => 'corretor@asap.test', 'password' => 'errada'])
            ->assertSessionHasErrors(['email' => 'Credenciais inválidas.']);
        User::factory()->inativo()->create(['email' => 'inativo@asap.test', 'password' => 'senha']);
        $this->req('a', '203.0.113.10', 'POST', route('login.store'), ['email' => 'inativo@asap.test', 'password' => 'senha'])
            ->assertSessionHasErrors(['email' => 'Credenciais inválidas.']);
        // Sem senha validada não há pedido.
        $this->req('a', '203.0.113.10', 'POST', route('login.navegador.solicitar'))->assertRedirect(route('login'));
        $this->assertSame(0, DispositivoCorretor::count());
    }

    public function test_desativar_conta_derruba_sessao_aberta(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        $this->artisan('asap:usuario', ['acao' => 'desativar', 'email' => 'corretor@asap.test'])->assertSuccessful();

        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertStatus(401)->assertJsonPath('codigo', 'conta_inativa');
    }

    public function test_revogar_remove_navegador_e_derruba_sessao(): void
    {
        $nav = $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        $this->entrarComoAdmin();
        $this->req('adm', '192.0.2.1', 'POSTJSON', route('admin.dispositivos.revogar', $nav))->assertOk();

        $this->assertNull($nav->fresh());
        $this->req('A', '203.0.113.10', 'GETJSON', $this->urlApi())->assertStatus(401);
        $this->senha('A')->assertRedirect(route('login.navegador'));
        $this->assertSame(AuditoriaAcesso::TIPO_DISPOSITIVO_REVOGADO, AuditoriaAcesso::sole()->tipo);
    }

    public function test_corretor_nao_acessa_area_administrativa(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
        $this->solicitarNavegador('B', 'B', '198.51.100.20');
        $pendente = DispositivoCorretor::where('status', 'pendente')->sole();

        $this->req('A', '203.0.113.10', 'GET', route('admin.acessos.index'))->assertForbidden();
        $this->req('A', '203.0.113.10', 'POSTJSON', route('admin.dispositivos.aprovar', $pendente))->assertForbidden();
        $this->assertSame('pendente', $pendente->fresh()->status);
    }

    public function test_banco_impede_dois_navegadores_ativos_na_mesma_conta(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'A', $this->admin);

        $this->expectException(QueryException::class);
        DispositivoCorretor::create([
            'user_id' => $this->corretor->id, 'status' => 'ativo', 'ativo_chave' => $this->corretor->id,
            'token_hash' => hash('sha256', 'x'),
        ]);
    }

    public function test_auditoria_e_append_only(): void
    {
        $ev = AuditoriaAcesso::create(['tipo' => AuditoriaAcesso::TIPO_DISPOSITIVO_TROCADO, 'user_id' => $this->corretor->id]);

        $this->expectException(\LogicException::class);
        $ev->delete();
    }

    public function test_todas_as_rotas_do_asap_passam_pela_porta_de_acesso(): void
    {
        $publicas = ['/', 'login', 'login/navegador', 'login/navegador/solicitar', 'sso/portal', 'sso/portal/retorno', 'acesso-pendente', 'logout', 'up', 'storage/{path}',
            // Pública por definição: só serve foto de anúncio publicado (testado em AcessoRascunhoTest).
            'anuncios/fotos/{foto}'];

        $semPorta = collect(Route::getRoutes()->getRoutes())
            ->reject(fn (RotaLaravel $r) => in_array($r->uri(), $publicas, true))
            ->reject(fn (RotaLaravel $r) => array_intersect(['acesso.autorizado', 'portal.servidor'], $r->gatherMiddleware()) !== [])
            ->map(fn (RotaLaravel $r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $semPorta, 'Rotas sem a porta de acesso: '.implode(', ', $semPorta));
        $this->assertGreaterThan(20, count(Route::getRoutes()->getRoutes()));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function urlApi(): string
    {
        return "/api/imoveis-staging/{$this->staging->id}";
    }

    private function senha(string $nav, string $ip = '203.0.113.10')
    {
        return $this->senhaDe($nav, $ip, $this->corretor, 'senha-corretor');
    }

    private function solicitarNavegador(string $nav, ?string $nome, string $ip = '203.0.113.10')
    {
        return $this->solicitarNavegadorDe($nav, $this->corretor, 'senha-corretor', $nome, $ip);
    }

    private function assertSemAcesso(string $nav): void
    {
        $this->req($nav, '203.0.113.10', 'GET', '/asap')->assertRedirect(route('login'));
        $this->req($nav, '203.0.113.10', 'GETJSON', $this->urlApi())->assertStatus(401);
        $this->req($nav, '203.0.113.10', 'GET', $this->foto->url)->assertStatus(401);
    }

    private function entrarComoAdmin(): void
    {
        $this->req('adm', '192.0.2.1', 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => 'senha-admin'])
            ->assertRedirect(route('admin.acessos.index'));
    }
}
