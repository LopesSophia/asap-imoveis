<?php

namespace Tests\Feature;

use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Services\DispositivoCorretorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * "Criar usuário" e indicador do "Liberar acesso" no painel do administrador.
 */
class AdminUsuariosTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@asap.test', 'password' => 'senha-admin']);
        $this->req('adm', '192.0.2.1', 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => 'senha-admin'])
            ->assertRedirect(route('admin.acessos.index'));
    }

    public function test_formulario_tem_nome_email_e_perfil_com_captador_marcado(): void
    {
        $html = $this->req('adm', '192.0.2.1', 'GET', route('admin.usuarios.create'))->assertOk()->getContent();

        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringContainsString('name="email"', $html);
        $this->assertMatchesRegularExpression('/value="corretor"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="administrador"\s+checked/', $html);
        $this->assertStringContainsString('Captador', $html);
        $this->assertStringContainsString('Administrador', $html);
    }

    public function test_cria_captador_mostra_credenciais_uma_vez_e_grava_so_o_hash(): void
    {
        $resposta = $this->req('adm', '192.0.2.1', 'POST', route('admin.usuarios.store'), [
            'name' => 'Carla Captadora', 'email' => ' Carla@Exemplo.com ', 'perfil' => 'corretor',
        ])->assertOk()->assertSee('Copiar credenciais')->assertSee('a senha não será exibida novamente', false);

        $this->assertStringContainsString('no-store', $resposta->headers->get('Cache-Control'));
        preg_match('/Senha: (\S+)/', $resposta->getContent(), $m);
        $senha = html_entity_decode($m[1] ?? '', ENT_QUOTES);
        $this->assertSame(14, strlen($senha));
        $resposta->assertSee('Login: carla@exemplo.com', false);

        $user = User::where('email', 'carla@exemplo.com')->sole();
        $this->assertSame('corretor', $user->perfil);
        $this->assertTrue($user->ativo);
        $this->assertNotSame($senha, $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check($senha, $user->password));

        // Texto puro em nenhuma tabela (inclusive sessões).
        foreach (['users', 'sessions'] as $tabela) {
            $this->assertStringNotContainsString($senha, json_encode(DB::table($tabela)->get()), $tabela);
        }

        // "Uma única vez": não há página para reabrir; a próxima tela não traz a senha.
        $this->req('adm', '192.0.2.1', 'GET', route('admin.acessos.index'))->assertDontSee($senha, false);
        $this->req('adm', '192.0.2.1', 'GET', route('admin.usuarios.create'))->assertDontSee($senha, false);

        // Captador = permissões de corretor: no primeiro acesso pede liberação do navegador.
        $this->req('carla', '203.0.113.5', 'POST', route('login.store'), ['email' => 'carla@exemplo.com', 'password' => $senha])
            ->assertRedirect(route('login.navegador'));
        $this->req('carla', '203.0.113.5', 'GET', '/asap')->assertRedirect(route('login'));
    }

    public function test_cria_administrador_que_escolhe_a_senha_pessoal_e_entra_no_painel(): void
    {
        $resposta = $this->req('adm', '192.0.2.1', 'POST', route('admin.usuarios.store'), [
            'name' => 'Ana Admin', 'email' => 'ana.admin@exemplo.com', 'perfil' => 'administrador',
        ])->assertOk()->assertSee('Administrador');
        preg_match('/Senha: (\S+)/', $resposta->getContent(), $m);
        $senha = html_entity_decode($m[1], ENT_QUOTES);

        $this->assertSame('administrador', User::where('email', 'ana.admin@exemplo.com')->sole()->perfil);
        // Senha inicial: primeiro a senha pessoal, depois o painel.
        $this->req('ana', '203.0.113.6', 'POST', route('login.store'), ['email' => 'ana.admin@exemplo.com', 'password' => $senha])
            ->assertRedirect(route('minha-conta.senha.edit'));
        $this->req('ana', '203.0.113.6', 'GET', route('admin.usuarios.create'))->assertRedirect(route('minha-conta.senha.edit'));
        $this->req('ana', '203.0.113.6', 'POST', route('minha-conta.senha.update'), [
            'senha_atual' => $senha, 'password' => 'Pessoal-Ana-2026', 'password_confirmation' => 'Pessoal-Ana-2026',
        ])->assertRedirect(route('admin.acessos.index'));
        $this->req('ana', '203.0.113.6', 'GET', route('admin.usuarios.create'))->assertOk();
    }

    public function test_email_ja_cadastrado_mostra_mensagem_clara_e_nao_cria(): void
    {
        User::factory()->create(['email' => 'existe@exemplo.com']);

        $this->req('adm', '192.0.2.1', 'POST', route('admin.usuarios.store'), ['name' => 'X', 'email' => 'EXISTE@exemplo.com', 'perfil' => 'corretor'])
            ->assertRedirect()
            ->assertSessionHasErrors(['email' => 'Já existe uma conta com o e-mail existe@exemplo.com. Use outro e-mail ou procure a conta existente.']);
        $this->req('adm', '192.0.2.1', 'GET', route('admin.usuarios.create'))->assertSee('Já existe uma conta com o e-mail existe@exemplo.com.');
        $this->assertSame(1, User::where('email', 'existe@exemplo.com')->count());
    }

    public function test_perfil_invalido_e_campos_obrigatorios(): void
    {
        $antes = User::count();
        $this->req('adm', '192.0.2.1', 'POST', route('admin.usuarios.store'), ['name' => 'X', 'email' => 'x@exemplo.com', 'perfil' => 'superusuario'])
            ->assertSessionHasErrors('perfil');
        $this->req('adm', '192.0.2.1', 'POST', route('admin.usuarios.store'), ['name' => '', 'email' => 'nao-e-email', 'perfil' => 'corretor'])
            ->assertSessionHasErrors(['name', 'email']);
        $this->assertSame($antes, User::count());
    }

    public function test_captador_nao_abre_nem_cria_contas_mesmo_por_requisicao_direta(): void
    {
        $captador = User::factory()->create(['email' => 'cap@asap.test', 'password' => 'senha-cap']);
        $this->autorizarNavegadorDe('cap', $captador, 'senha-cap', 'Chrome cap', $this->admin);
        $this->entrarDe('cap', $captador, 'senha-cap');
        $antes = User::count();

        $this->req('cap', '203.0.113.10', 'GET', route('admin.usuarios.create'))->assertForbidden();
        $this->req('cap', '203.0.113.10', 'POST', route('admin.usuarios.store'), ['name' => 'Invasor', 'email' => 'inv@x.com', 'perfil' => 'administrador'])->assertForbidden();
        $this->req('cap', '203.0.113.10', 'POSTJSON', route('admin.usuarios.store'), ['name' => 'Invasor', 'email' => 'inv@x.com', 'perfil' => 'administrador'])->assertForbidden();
        $this->req('cap', '203.0.113.10', 'GETJSON', route('admin.acessos.pendentes'))->assertForbidden();
        $this->assertSame($antes, User::count());

        // Sem login: nada também.
        $this->req('anon', '198.51.100.1', 'GET', route('admin.usuarios.create'))->assertRedirect(route('login'));
        $this->req('anon', '198.51.100.1', 'POST', route('admin.usuarios.store'), ['name' => 'X', 'email' => 'y@x.com', 'perfil' => 'corretor'])->assertRedirect(route('login'));
        $this->assertSame($antes, User::count());
    }

    public function test_botao_liberar_acesso_muda_com_a_fila(): void
    {
        $painel = fn () => $this->req('adm', '192.0.2.1', 'GET', route('admin.acessos.index'))->assertOk()->getContent();
        $contagem = fn () => $this->req('adm', '192.0.2.1', 'GETJSON', route('admin.acessos.pendentes'))->assertOk()->json('pendentes');

        $this->assertMatchesRegularExpression('/class="botao"\s+data-pendentes="0">Liberar acesso</', $painel());
        $this->assertSame(0, $contagem());

        $u1 = User::factory()->create(['email' => 'u1@asap.test', 'password' => 's1']);
        $u2 = User::factory()->create(['email' => 'u2@asap.test', 'password' => 's2']);
        $this->solicitarNavegadorDe('n1', $u1, 's1', 'N1');
        $this->assertSame(1, $contagem());
        $this->assertStringContainsString('class="botao laranja"', $painel());
        $this->assertStringContainsString('Liberar acesso · 1 pendente<', $painel());

        $this->solicitarNavegadorDe('n2', $u2, 's2', 'N2');
        $this->assertSame(2, $contagem());
        $this->assertStringContainsString('Liberar acesso · 2 pendentes<', $painel());

        [$p1, $p2] = DispositivoCorretor::orderBy('id')->get()->all();
        $this->req('adm', '192.0.2.1', 'POST', route('admin.dispositivos.aprovar', $p1))->assertRedirect();
        $this->assertSame(1, $contagem());
        $this->req('adm', '192.0.2.1', 'POST', route('admin.dispositivos.recusar', $p2))->assertRedirect();
        $this->assertSame(0, $contagem());
        $this->assertMatchesRegularExpression('/class="botao"\s+data-pendentes="0">Liberar acesso</', $painel());
    }

    public function test_cabecalho_do_asap_tem_criar_usuario_so_para_administrador(): void
    {
        $html = $this->req('adm', '192.0.2.1', 'GET', '/asap')->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-topo-criar-usuario"', $html);
        $this->assertStringContainsString('href="'.route('admin.usuarios.create').'"', $html);
        $this->assertStringContainsString('Liberações de acesso', $html);
        $this->assertStringContainsString('class="topo topo-admin"', $html);

        $captador = User::factory()->create(['email' => 'cap@asap.test', 'password' => 'senha-cap']);
        $this->autorizarNavegadorDe('cap', $captador, 'senha-cap', 'Chrome cap', $this->admin);
        $this->entrarDe('cap', $captador, 'senha-cap');
        $html = $this->req('cap', '203.0.113.10', 'GET', '/asap')->assertOk()->getContent();
        $this->assertStringNotContainsString('btn-topo-criar-usuario', $html);
        $this->assertStringNotContainsString('href="'.route('admin.usuarios.create').'"', $html);
        $this->assertStringNotContainsString('href="'.route('admin.acessos.index').'"', $html);
        $this->assertStringContainsString('<header class="topo">', $html);
        $this->req('cap', '203.0.113.10', 'GET', route('admin.usuarios.create'))->assertForbidden();
    }
}
