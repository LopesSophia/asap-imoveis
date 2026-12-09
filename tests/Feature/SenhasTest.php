<?php

namespace Tests\Feature;

use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\SenhaUsuarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * Senhas: mostrar/ocultar, troca da própria senha (Minha conta), senha
 * pessoal obrigatória após senha inicial/redefinida e redefinição pelo
 * administrador (automática ou manual), sempre sem mexer em perfil, conta
 * ativa ou navegador aprovado.
 */
class SenhasTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private const IP_ADMIN = '192.0.2.1';

    private const IP_CAPTADOR = '203.0.113.10';

    private User $admin;

    private User $captador;

    private User $outroCaptador;

    private ImovelStaging $rascunho;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();

        // Contas "existentes": criadas antes da mudança (sem senha temporária).
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin', 'email' => 'admin@asap.test', 'password' => 'senha-admin']);
        $this->captador = User::factory()->create(['name' => 'Carla', 'email' => 'carla@asap.test', 'password' => 'senha-carla-1']);
        $this->outroCaptador = User::factory()->create(['name' => 'Bruno', 'email' => 'bruno@asap.test', 'password' => 'senha-bruno-1']);
        $this->rascunho = ImovelStaging::create(['corretor_id' => $this->captador->id, 'tipo_imovel' => 'apartamento', 'status_propagacao' => 'rascunho']);

        $this->autorizarNavegadorDe('carla', $this->captador, 'senha-carla-1', 'Chrome da Carla', $this->admin);
        $this->autorizarNavegadorDe('bruno', $this->outroCaptador, 'senha-bruno-1', 'Chrome do Bruno', $this->admin);
    }

    private function entrarAdmin(string $nav = 'adm', string $senha = 'senha-admin'): void
    {
        $this->req($nav, self::IP_ADMIN, 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => $senha])
            ->assertRedirect(route('admin.acessos.index'));
    }

    private function navegadorAtivo(User $user): ?DispositivoCorretor
    {
        return DispositivoCorretor::where('user_id', $user->id)->where('status', DispositivoCorretor::STATUS_ATIVO)->first();
    }

    private function senhaDaTela(string $html): string
    {
        preg_match('/Senha temporária: (\S+)/', $html, $m);

        return html_entity_decode($m[1] ?? '', ENT_QUOTES);
    }

    // ------------------------------------------------------------------
    // 1. Mostrar / ocultar senha
    // ------------------------------------------------------------------

    public function test_login_tem_campo_oculto_com_botao_mostrar_senha(): void
    {
        $html = $this->req('novo', '198.51.100.1', 'GET', route('login'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input id="password" type="password" name="password"/', $html);
        $this->assertStringContainsString('class="alternar-senha" data-alvo="password" aria-controls="password" aria-pressed="false">Mostrar senha</button>', $html);
        // A troca só altera o type do campo (o valor digitado continua) e o rótulo.
        $this->assertStringContainsString("campo.type = mostrar ? 'text' : 'password'", $html);
        $this->assertStringContainsString("mostrar ? 'Ocultar senha' : 'Mostrar senha'", $html);
        $this->assertSame(1, substr_count($html, "document.addEventListener('click', function (evento)"), 'script incluído uma vez');
    }

    public function test_formularios_novos_de_senha_tem_o_botao_em_cada_campo(): void
    {
        $this->entrarDe('carla', $this->captador, 'senha-carla-1');
        $html = $this->req('carla', self::IP_CAPTADOR, 'GET', route('minha-conta.senha.edit'))->assertOk()->getContent();
        foreach (['senha_atual', 'password', 'password_confirmation'] as $campo) {
            $this->assertMatchesRegularExpression("/<input id=\"{$campo}\" type=\"password\"/", $html);
            $this->assertStringContainsString("data-alvo=\"{$campo}\" aria-controls=\"{$campo}\" aria-pressed=\"false\">Mostrar senha", $html);
        }

        $this->entrarAdmin();
        $html = $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.senha.edit', $this->captador))->assertOk()->getContent();
        foreach (['password', 'password_confirmation'] as $campo) {
            $this->assertStringContainsString("data-alvo=\"{$campo}\" aria-controls=\"{$campo}\" aria-pressed=\"false\">Mostrar senha", $html);
        }
    }

    // ------------------------------------------------------------------
    // 2. Contas existentes
    // ------------------------------------------------------------------

    public function test_contas_existentes_continuam_entrando_com_as_senhas_atuais_sem_troca_obrigatoria(): void
    {
        foreach ([$this->admin, $this->captador, $this->outroCaptador] as $conta) {
            $this->assertFalse($conta->fresh()->senha_temporaria);
            $this->assertSame(0, $conta->fresh()->senha_versao);
        }

        $this->entrarAdmin();
        $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.index'))->assertOk();

        $this->entrarDe('carla', $this->captador, 'senha-carla-1');
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertOk()->assertSee('Minha conta')->assertSee('Alterar senha');
        $this->req('carla', self::IP_CAPTADOR, 'GETJSON', "/api/imoveis-staging/{$this->rascunho->id}")->assertOk();
    }

    public function test_sessao_aberta_antes_da_mudanca_continua_valida(): void
    {
        // Sessão sem a marca de versão (aberta antes do deploy) + conta na versão 0.
        $request = Request::create('/asap');
        $request->setLaravelSession(app('session')->driver());
        $this->assertTrue(app(SenhaUsuarioService::class)->sessaoEmDia($request, $this->captador->fresh()));
    }

    // ------------------------------------------------------------------
    // 3. Captador troca a própria senha
    // ------------------------------------------------------------------

    public function test_captador_altera_a_propria_senha_pelo_menu_minha_conta(): void
    {
        $this->entrarDe('carla', $this->captador, 'senha-carla-1');
        // Segunda sessão da Carla no mesmo navegador aprovado (ex.: outra janela anônima não teria o cookie).
        $this->definirCookie('carla-2', config('acesso.cookie_navegador'), $this->cookieDe('carla', config('acesso.cookie_navegador')));
        $this->entrarDe('carla-2', $this->captador, 'senha-carla-1');
        $this->entrarDe('bruno', $this->outroCaptador, 'senha-bruno-1');

        $url = route('minha-conta.senha.update');

        $this->req('carla', self::IP_CAPTADOR, 'POST', $url, ['senha_atual' => 'errada', 'password' => 'NovaSenha2026', 'password_confirmation' => 'NovaSenha2026'])
            ->assertSessionHasErrors(['senha_atual' => 'A senha atual está incorreta.']);
        $this->req('carla', self::IP_CAPTADOR, 'POST', $url, ['senha_atual' => 'senha-carla-1', 'password' => 'NovaSenha2026', 'password_confirmation' => 'Outra2026'])
            ->assertSessionHasErrors(['password' => 'A confirmação não é igual à nova senha.']);
        $this->req('carla', self::IP_CAPTADOR, 'POST', $url, ['senha_atual' => 'senha-carla-1', 'password' => 'curta1', 'password_confirmation' => 'curta1'])
            ->assertSessionHasErrors('password');
        $this->req('carla', self::IP_CAPTADOR, 'POST', $url, ['senha_atual' => 'senha-carla-1', 'password' => 'senha-carla-1', 'password_confirmation' => 'senha-carla-1'])
            ->assertSessionHasErrors(['password' => 'A nova senha precisa ser diferente da atual.']);
        $this->assertTrue(Hash::check('senha-carla-1', $this->captador->fresh()->password));

        $navegadorAntes = $this->navegadorAtivo($this->captador);

        // Um id de outra conta no corpo é ignorado: a rota só conhece o usuário da sessão.
        $this->req('carla', self::IP_CAPTADOR, 'POST', $url, [
            'senha_atual' => 'senha-carla-1', 'password' => 'NovaSenha2026', 'password_confirmation' => 'NovaSenha2026',
            'user_id' => $this->outroCaptador->id, 'email' => 'bruno@asap.test',
        ])->assertRedirect(url('/asap'));

        $this->assertTrue(Hash::check('NovaSenha2026', $this->captador->fresh()->password));
        $this->assertTrue(Hash::check('senha-bruno-1', $this->outroCaptador->fresh()->password), 'a senha de outra conta não muda');

        // A sessão atual continua; a outra sessão da Carla é encerrada; a do Bruno não é afetada.
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertOk()->assertSee('Outras sessões abertas desta conta foram encerradas', false);
        $this->req('carla-2', self::IP_CAPTADOR, 'GETJSON', "/api/imoveis-staging/{$this->rascunho->id}")->assertStatus(401);
        $this->req('bruno', self::IP_CAPTADOR, 'GET', '/asap')->assertOk();

        // Navegador continua aprovado: a senha nova entra direto; a antiga não entra mais.
        $this->assertSame($navegadorAntes->id, $this->navegadorAtivo($this->captador)?->id);
        $this->fecharNavegador('carla');
        $this->senhaDe('carla', self::IP_CAPTADOR, $this->captador, 'senha-carla-1')->assertSessionHasErrors(['email' => 'Credenciais inválidas.']);
        $this->entrarDe('carla', $this->captador, 'NovaSenha2026');

        $this->assertSame(1, AuditoriaAcesso::where('tipo', AuditoriaAcesso::TIPO_SENHA_ALTERADA)->where('user_id', $this->captador->id)->count());
    }

    public function test_usuario_comum_nao_acessa_redefinicao_nem_lista_de_usuarios(): void
    {
        $this->entrarDe('carla', $this->captador, 'senha-carla-1');

        $this->req('carla', self::IP_CAPTADOR, 'GET', route('admin.usuarios.index'))->assertForbidden();
        $this->req('carla', self::IP_CAPTADOR, 'GET', route('admin.usuarios.senha.edit', $this->outroCaptador))->assertForbidden();
        $this->req('carla', self::IP_CAPTADOR, 'POST', route('admin.usuarios.senha.update', $this->outroCaptador), ['modo' => 'automatica'])->assertForbidden();
        $this->req('carla', self::IP_CAPTADOR, 'POST', route('admin.usuarios.senha.update', $this->admin), [
            'modo' => 'manual', 'password' => 'Invasao2026', 'password_confirmation' => 'Invasao2026',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('senha-bruno-1', $this->outroCaptador->fresh()->password));
        $this->assertTrue(Hash::check('senha-admin', $this->admin->fresh()->password));
        $this->assertFalse($this->outroCaptador->fresh()->senha_temporaria);
        $this->assertSame(0, AuditoriaAcesso::where('tipo', AuditoriaAcesso::TIPO_SENHA_REDEFINIDA)->count());

        // Sem login, nada disso responde.
        $this->req('anonimo', '198.51.100.9', 'POST', route('minha-conta.senha.update'), ['senha_atual' => 'x', 'password' => 'NovaSenha2026', 'password_confirmation' => 'NovaSenha2026'])
            ->assertRedirect(route('login'));
    }

    // ------------------------------------------------------------------
    // 4. Administrador redefine senhas
    // ------------------------------------------------------------------

    public function test_lista_de_usuarios_tem_redefinir_senha_para_as_outras_contas(): void
    {
        $this->entrarAdmin();
        $html = $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.index'))->assertOk()->getContent();

        $this->assertStringContainsString(route('admin.usuarios.senha.edit', $this->captador), $html);
        $this->assertStringContainsString(route('admin.usuarios.senha.edit', $this->outroCaptador), $html);
        $this->assertStringNotContainsString(route('admin.usuarios.senha.edit', $this->admin), $html);
        $this->assertStringContainsString('Alterar minha senha', $html);
        $this->assertSame(2, substr_count($html, 'data-acao="redefinir-senha"'));

        $form = $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.senha.edit', $this->captador))->assertOk();
        $form->assertSee('Gerar senha temporária automaticamente')->assertSee('Definir senha temporária manualmente');

        // A própria conta vai para Minha conta.
        $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.senha.edit', $this->admin))->assertRedirect(route('minha-conta.senha.edit'));
        $this->req('adm', self::IP_ADMIN, 'POST', route('admin.usuarios.senha.update', $this->admin), ['modo' => 'automatica'])->assertRedirect(route('minha-conta.senha.edit'));
        $this->assertTrue(Hash::check('senha-admin', $this->admin->fresh()->password));
    }

    public function test_redefinicao_automatica_mostra_uma_vez_encerra_sessoes_e_mantem_perfil_e_navegador(): void
    {
        $this->entrarDe('carla', $this->captador, 'senha-carla-1');
        $navegadorAntes = $this->navegadorAtivo($this->captador);
        $this->entrarAdmin();

        $resposta = $this->req('adm', self::IP_ADMIN, 'POST', route('admin.usuarios.senha.update', $this->captador), ['modo' => 'automatica'])
            ->assertOk()->assertSee('a senha não será exibida novamente', false);
        $this->assertStringContainsString('no-store', $resposta->headers->get('Cache-Control'));
        $senha = $this->senhaDaTela($resposta->getContent());
        $this->assertSame(14, strlen($senha));

        $carla = $this->captador->fresh();
        $this->assertTrue(Hash::check($senha, $carla->password));
        $this->assertTrue($carla->senha_temporaria);
        $this->assertSame(User::PERFIL_CORRETOR, $carla->perfil);
        $this->assertTrue($carla->ativo);
        $this->assertSame($navegadorAntes->id, $this->navegadorAtivo($this->captador)?->id, 'aprovação do navegador mantida');

        // Texto puro em nenhuma tabela; não reaparece em outra tela.
        foreach (['users', 'sessions', 'auditoria_acesso'] as $tabela) {
            $this->assertStringNotContainsString($senha, json_encode(DB::table($tabela)->get()), $tabela);
        }
        $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.index'))->assertDontSee($senha, false)->assertSee('Temporária');

        // Sessão aberta da Carla foi encerrada.
        $this->req('carla', self::IP_CAPTADOR, 'GETJSON', "/api/imoveis-staging/{$this->rascunho->id}")->assertStatus(401);
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertRedirect(route('login'));

        // Senha antiga não entra; a temporária entra (navegador aprovado) e leva à senha pessoal.
        $this->senhaDe('carla', self::IP_CAPTADOR, $this->captador, 'senha-carla-1')->assertSessionHasErrors('email');
        $this->senhaDe('carla', self::IP_CAPTADOR, $this->captador, $senha)->assertRedirect(route('minha-conta.senha.edit'));
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertRedirect(route('minha-conta.senha.edit'));
        $this->req('carla', self::IP_CAPTADOR, 'GETJSON', "/api/imoveis-staging/{$this->rascunho->id}")
            ->assertStatus(403)->assertJson(['codigo' => 'troca_de_senha_obrigatoria']);
        $this->req('carla', self::IP_CAPTADOR, 'GET', route('minha-conta.senha.edit'))
            ->assertOk()->assertSee('Escolha sua senha pessoal')->assertSee('Senha temporária (a que você usou para entrar)');

        $this->req('carla', self::IP_CAPTADOR, 'POST', route('minha-conta.senha.update'), [
            'senha_atual' => $senha, 'password' => 'Pessoal-Carla-9', 'password_confirmation' => 'Pessoal-Carla-9',
        ])->assertRedirect(url('/asap'));

        $this->assertFalse($this->captador->fresh()->senha_temporaria);
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertOk()->assertSee('Senha pessoal definida');
        $this->req('carla', self::IP_CAPTADOR, 'GETJSON', "/api/imoveis-staging/{$this->rascunho->id}")->assertOk();

        $auditoria = AuditoriaAcesso::where('tipo', AuditoriaAcesso::TIPO_SENHA_REDEFINIDA)->sole();
        $this->assertSame([$this->captador->id, $this->admin->id, 'automatica'], [$auditoria->user_id, $auditoria->admin_user_id, $auditoria->dados['modo']]);
    }

    public function test_redefinicao_manual_valida_e_usa_a_senha_digitada(): void
    {
        $this->entrarAdmin();
        $url = route('admin.usuarios.senha.update', $this->outroCaptador);

        $this->req('adm', self::IP_ADMIN, 'POST', $url, ['modo' => 'manual'])->assertSessionHasErrors(['password' => 'Digite a senha temporária.']);
        $this->req('adm', self::IP_ADMIN, 'POST', $url, ['modo' => 'manual', 'password' => 'Temp2026x', 'password_confirmation' => 'Temp2026y'])
            ->assertSessionHasErrors(['password' => 'A confirmação não é igual à senha digitada.']);
        $this->req('adm', self::IP_ADMIN, 'POST', $url, ['modo' => 'manual', 'password' => 'abc', 'password_confirmation' => 'abc'])->assertSessionHasErrors('password');
        $this->req('adm', self::IP_ADMIN, 'POST', $url, ['modo' => 'outro'])->assertSessionHasErrors('modo');
        $this->assertTrue(Hash::check('senha-bruno-1', $this->outroCaptador->fresh()->password));

        $resposta = $this->req('adm', self::IP_ADMIN, 'POST', $url, ['modo' => 'manual', 'password' => 'Temporaria-2026', 'password_confirmation' => 'Temporaria-2026'])->assertOk();
        $this->assertSame('Temporaria-2026', $this->senhaDaTela($resposta->getContent()));

        $bruno = $this->outroCaptador->fresh();
        $this->assertTrue(Hash::check('Temporaria-2026', $bruno->password));
        $this->assertTrue($bruno->senha_temporaria);
        $this->assertSame(User::PERFIL_CORRETOR, $bruno->perfil);
        $this->assertNotNull($this->navegadorAtivo($bruno));

        $this->senhaDe('bruno', self::IP_CAPTADOR, $bruno, 'Temporaria-2026')->assertRedirect(route('minha-conta.senha.edit'));
        $this->assertSame('manual', AuditoriaAcesso::where('tipo', AuditoriaAcesso::TIPO_SENHA_REDEFINIDA)->sole()->dados['modo']);
    }

    public function test_admin_redefine_senha_de_outro_admin_e_encerra_a_sessao_dele(): void
    {
        $outroAdmin = User::factory()->administrador()->create(['email' => 'outro.admin@asap.test', 'password' => 'senha-outro-admin']);
        $this->req('adm2', '192.0.2.2', 'POST', route('login.store'), ['email' => 'outro.admin@asap.test', 'password' => 'senha-outro-admin'])
            ->assertRedirect(route('admin.acessos.index'));
        $this->entrarAdmin();

        $senha = $this->senhaDaTela($this->req('adm', self::IP_ADMIN, 'POST', route('admin.usuarios.senha.update', $outroAdmin), ['modo' => 'automatica'])->assertOk()->getContent());

        $this->req('adm2', '192.0.2.2', 'GET', route('admin.acessos.index'))->assertRedirect(route('login'));
        $this->assertSame(User::PERFIL_ADMINISTRADOR, $outroAdmin->fresh()->perfil);
        $this->req('adm2', '192.0.2.2', 'POST', route('login.store'), ['email' => 'outro.admin@asap.test', 'password' => $senha])
            ->assertRedirect(route('minha-conta.senha.edit'));

        // Quem redefiniu continua conectado.
        $this->req('adm', self::IP_ADMIN, 'GET', route('admin.usuarios.index'))->assertOk();
    }

    public function test_sair_continua_disponivel_com_senha_temporaria(): void
    {
        app(SenhaUsuarioService::class)->redefinirTemporaria($this->captador, 'Temporaria-2026', $this->admin, null);
        $this->senhaDe('carla', self::IP_CAPTADOR, $this->captador, 'Temporaria-2026')->assertRedirect(route('minha-conta.senha.edit'));

        $this->req('carla', self::IP_CAPTADOR, 'POST', route('logout'))->assertRedirect(route('login'));
        $this->req('carla', self::IP_CAPTADOR, 'GET', route('minha-conta.senha.edit'))->assertRedirect(route('login'));
    }

    public function test_comando_redefinir_senha_segue_a_mesma_regra(): void
    {
        $this->entrarDe('carla', $this->captador, 'senha-carla-1');

        Artisan::call('asap:usuario', ['acao' => 'redefinir-senha', 'email' => 'carla@asap.test']);
        preg_match('/exibida só agora\): (\S+)/', Artisan::output(), $m);
        $senha = $m[1] ?? '';

        $carla = $this->captador->fresh();
        $this->assertTrue(Hash::check($senha, $carla->password));
        $this->assertTrue($carla->senha_temporaria);
        $this->assertSame(User::PERFIL_CORRETOR, $carla->perfil);
        $this->assertNotNull($this->navegadorAtivo($carla));
        $this->req('carla', self::IP_CAPTADOR, 'GET', '/asap')->assertRedirect(route('login'));
    }
}
