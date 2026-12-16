<?php

namespace Tests\Feature;

use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\ImovelStaging;
use App\Models\User;
use App\Models\VinculoPortal;
use App\Services\DispositivoCorretorService;
use App\Services\PortalSsoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * Login único com o Portal: substitui só a senha. Vínculo, conta ativa e
 * navegador aprovado continuam obrigatórios.
 */
class PortalSsoTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private const IP = '203.0.113.10';

    private User $corretor;

    private User $admin;

    /** Resposta do Portal à troca do código. */
    private int $statusPortal = 200;

    private array $pessoa = ['id' => 77, 'usuario' => 'corretor_portal', 'nome' => 'Corretor do Portal'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();
        config(['portal.url' => 'https://portal.test', 'portal.segredo' => str_repeat('s', 40)]);

        $this->corretor = User::factory()->create(['email' => 'corretor@asap.test', 'password' => 'senha-corretor']);
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@asap.test', 'password' => 'senha-admin']);

        Http::preventStrayRequests();
        Http::fake([
            'portal.test/api/sso/asap/trocar' => fn () => Http::response($this->statusPortal === 200 ? $this->pessoa : ['erro' => 'x'], $this->statusPortal),
            'portal.test/api/sso/asap/usuario*' => fn (PedidoHttp $r) => str_contains($r->url(), 'usuario=corretor_portal')
                ? Http::response($this->pessoa) : Http::response(['erro' => 'x'], 404),
        ]);
    }

    public function test_navegador_aprovado_e_conta_vinculada_abrem_o_cadastro_sem_senha(): void
    {
        $this->vincular();
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);

        $this->peloPortal('A')->assertRedirect(url('/asap'));
        $this->abrir('A')->assertOk();

        // O servidor do ASAP se identifica e prova que iniciou o pedido.
        Http::assertSent(function (PedidoHttp $r) {
            return $r->url() === 'https://portal.test/api/sso/asap/trocar'
                && $r->hasHeader('Authorization', 'Bearer '.str_repeat('s', 40))
                && rtrim(strtr(base64_encode(hash('sha256', $r['verificador'], true)), '+/', '-_'), '=') === $this->desafio;
        });

        // Permissões de corretor: só os próprios rascunhos e nada de administração.
        $outro = ImovelStaging::create(['corretor_id' => $this->admin->id, 'tipo_imovel' => 'casa', 'status_propagacao' => 'rascunho']);
        $this->assertContains($this->req('A', self::IP, 'GETJSON', '/api/imoveis-staging/'.$outro->id)->status(), [403, 404, 405]);
        $this->req('A', self::IP, 'GET', route('admin.usuarios.index'))->assertForbidden();
    }

    public function test_primeiro_navegador_e_liberado_pelo_cadastro_uma_unica_vez(): void
    {
        $this->vincular();

        $r = $this->peloPortal('A')->assertRedirect(url('/asap'));
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === config('acesso.cookie_navegador'));
        $this->assertTrue($cookie->isHttpOnly());
        $this->abrir('A')->assertOk();
        $this->assertSame('ativo', DispositivoCorretor::sole()->status);
        $this->assertNull(VinculoPortal::sole()->primeiro_navegador_ate);
        $this->assertSame(1, AuditoriaAcesso::where('tipo', 'primeiro_navegador')->count());

        // Segundo navegador: pedido sem senha do ASAP, mas só com aprovação do administrador.
        $this->peloPortal('B')->assertRedirect(route('login.navegador'));
        $this->abrir('B')->assertRedirect(route('login'));
        $this->req('B', self::IP, 'POST', route('login.navegador.solicitar'), ['nome' => 'B'])->assertRedirect(route('acesso.pendente'));
        $this->peloPortal('B')->assertRedirect(route('acesso.pendente'));
        $this->abrir('B')->assertRedirect(route('login'));
        $this->abrir('A')->assertOk();

        $ativo = DispositivoCorretor::where('status', 'ativo')->sole();
        app(DispositivoCorretorService::class)->aprovar(DispositivoCorretor::where('status', 'pendente')->sole(), $this->admin, $ativo->id, null);
        $this->peloPortal('B')->assertRedirect(url('/asap'));
        $this->abrir('B')->assertOk();
        $this->abrir('A')->assertRedirect(route('login'));

        // Refazer o vínculo não devolve a liberação automática.
        app(DispositivoCorretorService::class)->revogar(DispositivoCorretor::sole(), $this->admin, null);
        app(PortalSsoService::class)->desvincular($this->corretor, $this->admin, null);
        $this->vincular();
        $this->peloPortal('A')->assertRedirect(route('login.navegador'));

        $this->req('ADM', self::IP, 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => 'senha-admin']);
        $this->req('ADM', self::IP, 'GET', route('admin.acessos.index'))->assertOk()
            ->assertSee('Primeiro navegador liberado pelo cadastro')->assertSee('Vínculo com o Portal removido');
    }

    public function test_liberacao_do_primeiro_navegador_vence(): void
    {
        $this->vincular();
        $this->travel(31)->days();

        $this->peloPortal('A')->assertRedirect(route('login.navegador'));
        $this->abrir('A')->assertRedirect(route('login'));
    }

    public function test_navegador_recusado_nao_e_liberado_pelo_cadastro(): void
    {
        $this->solicitarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A');
        app(DispositivoCorretorService::class)->recusar(DispositivoCorretor::sole(), $this->admin);
        $this->vincular();

        $this->peloPortal('A')->assertRedirect(route('login.navegador'));
        $this->abrir('A')->assertRedirect(route('login'));
    }

    public function test_conta_sem_vinculo_nao_entra(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);

        $this->peloPortal('A')->assertForbidden()->assertSee('ainda não está vinculado');
        $this->abrir('A')->assertRedirect(route('login'));
    }

    public function test_sessao_do_portal_expirada_ou_revogada_nao_entra(): void
    {
        $this->vincular();
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);

        foreach ([400 => 'não foi confirmada a tempo', 401 => 'não confirmou o acesso', 500 => 'não confirmou o acesso'] as $status => $texto) {
            $this->statusPortal = $status;
            $this->peloPortal('A')->assertStatus(503)->assertSee($texto);
            $this->abrir('A')->assertRedirect(route('login'));
        }
    }

    public function test_state_errado_reutilizado_ou_vencido_e_recusado_sem_consultar_o_portal(): void
    {
        $this->vincular();
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);

        $retorno = fn (string $state) => $this->req('A', self::IP, 'GET', route('portal.sso.retorno', ['codigo' => 'c', 'state' => $state]));

        $retorno('qualquer')->assertForbidden();
        $this->iniciar('A');
        $retorno('outro')->assertForbidden();
        // O pedido é de uso único, mesmo depois de um state errado.
        $retorno($this->state)->assertForbidden();
        $this->iniciar('A');
        $this->travel(6)->minutes();
        $retorno($this->state)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_revogar_navegador_desativar_conta_ou_remover_vinculo_corta_a_sessao_aberta(): void
    {
        // Navegador revogado.
        $this->vincular();
        $navegador = $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->peloPortal('A');
        $this->abrir('A')->assertOk();
        app(DispositivoCorretorService::class)->revogar($navegador, $this->admin, null);
        $this->abrir('A')->assertRedirect(route('login'));
        $this->peloPortal('A')->assertRedirect(route('login.navegador'));

        // Vínculo removido: cai a sessão do Portal; a senha continua valendo no navegador aprovado.
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->peloPortal('A');
        $this->abrir('A')->assertOk();
        app(PortalSsoService::class)->desvincular($this->corretor, $this->admin, null);
        $this->abrir('A')->assertRedirect(route('login'));
        $this->peloPortal('A')->assertForbidden();
        $this->entrarDe('A', $this->corretor, 'senha-corretor');
        $this->abrir('A')->assertOk();

        // Conta desativada.
        $this->vincular();
        $this->peloPortal('A')->assertRedirect(url('/asap'));
        $this->corretor->update(['ativo' => false]);
        $this->abrir('A')->assertRedirect(route('login'));
        $this->peloPortal('A')->assertForbidden();
    }

    public function test_administrador_nao_entra_pelo_portal_e_senha_dele_funciona_depois_de_sessao_do_portal(): void
    {
        $this->vincular();
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->peloPortal('A')->assertRedirect(url('/asap'));

        $this->senhaDe('A', self::IP, $this->admin, 'senha-admin');
        $this->req('A', self::IP, 'GET', route('admin.usuarios.index'))->assertOk();

        // Corretor promovido depois do vínculo não ganha entrada de administrador sem senha.
        $this->corretor->update(['perfil' => User::PERFIL_ADMINISTRADOR]);
        $this->peloPortal('B')->assertForbidden();
        $this->abrir('B')->assertRedirect(route('login'));
    }

    public function test_senha_temporaria_so_e_cobrada_de_quem_entra_com_senha(): void
    {
        $this->vincular();
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->corretor->forceFill(['senha_temporaria' => true])->save();

        $this->peloPortal('A')->assertRedirect(url('/asap'));
        $this->abrir('A')->assertOk();

        $this->senhaDe('A', self::IP, $this->corretor, 'senha-corretor')->assertRedirect(route('minha-conta.senha.edit'));
        $this->abrir('A')->assertRedirect(route('minha-conta.senha.edit'));
    }

    public function test_sem_segredo_o_login_unico_fica_desligado(): void
    {
        config(['portal.segredo' => '']);

        $this->req('A', self::IP, 'GET', route('portal.sso.iniciar'))->assertRedirect('/asap');
        Http::assertNothingSent();
    }

    public function test_administrador_vincula_com_conferencia_e_desvincula(): void
    {
        $this->senhaDe('ADM', self::IP, $this->admin, 'senha-admin');
        $rota = route('admin.usuarios.portal.edit', $this->corretor);

        $this->req('ADM', self::IP, 'GET', $rota.'?usuario_portal=ninguem')->assertOk()->assertSee('Usuário não encontrado no Portal.');
        $this->req('ADM', self::IP, 'GET', $rota.'?usuario_portal=corretor_portal')->assertOk()->assertSee('Corretor do Portal')->assertSee('Confirmar vínculo');

        // Id diferente do conferido na tela: nada é gravado.
        $this->req('ADM', self::IP, 'POST', $rota, ['usuario_portal' => 'corretor_portal', 'portal_user_id' => 78])->assertRedirect($rota);
        $this->assertSame(0, VinculoPortal::count());

        $this->req('ADM', self::IP, 'POST', $rota, ['usuario_portal' => 'corretor_portal', 'portal_user_id' => 77])->assertRedirect(route('admin.usuarios.index'));
        $this->assertSame([$this->corretor->id, 77], [VinculoPortal::sole()->user_id, VinculoPortal::sole()->portal_user_id]);
        $this->req('ADM', self::IP, 'GET', route('admin.usuarios.index'))->assertOk()->assertSee('corretor_portal');

        // O mesmo usuário do Portal não serve para duas contas.
        $outro = User::factory()->create();
        $this->req('ADM', self::IP, 'POST', route('admin.usuarios.portal.store', $outro), ['usuario_portal' => 'corretor_portal', 'portal_user_id' => 77])
            ->assertRedirect(route('admin.usuarios.portal.edit', $outro));
        $this->assertSame(1, VinculoPortal::count());

        $this->req('ADM', self::IP, 'GET', route('admin.usuarios.portal.edit', $this->admin))->assertNotFound();

        $this->req('ADM', self::IP, 'DELETEJSON', route('admin.usuarios.portal.destroy', $this->corretor));
        $this->assertSame(0, VinculoPortal::count());
        $this->assertSame(['portal_vinculado', 'portal_desvinculado'], AuditoriaAcesso::where('tipo', 'like', 'portal_%')->orderBy('id')->pluck('tipo')->all());
    }

    public function test_corretor_nao_gerencia_vinculos(): void
    {
        $this->autorizarNavegadorDe('A', $this->corretor, 'senha-corretor', 'Chrome A', $this->admin);
        $this->entrarDe('A', $this->corretor, 'senha-corretor');

        $this->req('A', self::IP, 'GET', route('admin.usuarios.portal.edit', $this->corretor))->assertForbidden();
        $this->req('A', self::IP, 'POST', route('admin.usuarios.portal.store', $this->corretor), ['usuario_portal' => 'corretor_portal', 'portal_user_id' => 77])->assertForbidden();
        $this->assertSame(0, VinculoPortal::count());
    }

    // ------------------------------------------------------------------

    private string $state = '';

    private string $desafio = '';

    private function vincular(): void
    {
        app(PortalSsoService::class)->vincular($this->corretor, $this->pessoa, $this->admin, null);
    }

    private function iniciar(string $nav): void
    {
        $r = $this->req($nav, self::IP, 'GET', route('portal.sso.iniciar'));
        $destino = $r->headers->get('Location');
        $this->assertStringStartsWith('https://portal.test/sso/asap/autorizar?', $destino);
        parse_str(parse_url($destino, PHP_URL_QUERY), $q);
        [$this->state, $this->desafio] = [$q['state'], $q['desafio']];
    }

    private function peloPortal(string $nav): TestResponse
    {
        $this->iniciar($nav);

        return $this->req($nav, self::IP, 'GET', route('portal.sso.retorno', ['codigo' => 'codigo-de-teste', 'state' => $this->state]));
    }

    private function abrir(string $nav): TestResponse
    {
        return $this->req($nav, self::IP, 'GET', url('/asap'));
    }
}
