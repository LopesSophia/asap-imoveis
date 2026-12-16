<?php

namespace Tests\Feature;

use App\Models\AuditoriaAcesso;
use App\Models\User;
use App\Models\VinculoPortal;
use App\Services\ProvisionamentoPortalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Contas de corretor criadas ou vinculadas a partir do cadastro do Portal. */
class ProvisionamentoPortalTest extends TestCase
{
    use RefreshDatabase;

    protected bool $exigirAcessoAutorizado = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['portal.segredo' => str_repeat('s', 40)]);
    }

    public function test_exige_o_segredo_do_portal(): void
    {
        $this->postJson('/api/portal/acessos/previa', ['pessoas' => []])->assertUnauthorized();
        $this->withToken('errado')->postJson('/api/portal/acessos/liberar', [])->assertUnauthorized();
        config(['portal.segredo' => '']);
        $this->withToken('')->postJson('/api/portal/acessos/previa', ['pessoas' => []])->assertNotFound();
    }

    public function test_cria_conta_de_corretor_e_repetir_nao_duplica(): void
    {
        $this->previa($this->pessoa())->assertJsonPath('resultados.0.acao', 'criar');
        $this->assertSame(0, User::count(), 'a prévia não grava');

        $this->liberar($this->pessoa())->assertOk()->assertJsonPath('acao', 'vinculado')->assertJsonPath('navegador', 'primeiro_liberado');
        $conta = User::sole();
        $this->assertSame(['ana@lopes.test', 'corretor', true, false], [$conta->email, $conta->perfil, $conta->ativo, $conta->senha_temporaria]);

        $this->liberar($this->pessoa())->assertJsonPath('acao', 'vinculado');
        $this->assertSame([1, 1], [User::count(), VinculoPortal::count()]);
        $this->assertSame(['portal_user_id' => 7, 'portal_usuario' => 'ana', 'autorizado_por' => 'admin_portal', 'conta_criada' => true], AuditoriaAcesso::sole()->dados);
    }

    public function test_vincula_a_conta_existente_pelo_email_sem_altera_la(): void
    {
        $conta = User::factory()->create(['name' => 'Ana Souza', 'email' => 'Ana@Lopes.test', 'password' => 'senha-antiga-1']);
        $antes = $conta->fresh()->getAttributes();

        $this->previa($this->pessoa())->assertJsonPath('resultados.0.acao', 'vincular')->assertJsonPath('resultados.0.conta.id', $conta->id);
        $this->liberar($this->pessoa())->assertJsonPath('acao', 'vinculado');

        $this->assertSame($antes, $conta->fresh()->getAttributes());
        $this->assertSame(1, User::count());
    }

    public function test_situacoes_ambiguas_ficam_pendentes_e_nada_e_gravado(): void
    {
        $casos = [
            'conta_administrador' => fn () => User::factory()->administrador()->create(['name' => 'Ana Souza', 'email' => 'ana@lopes.test']),
            'conta_inativa' => fn () => User::factory()->inativo()->create(['name' => 'Ana Souza', 'email' => 'ana@lopes.test']),
            'nome_diferente' => fn () => User::factory()->create(['name' => 'Bruno Lima', 'email' => 'ana@lopes.test']),
            'conta_parecida' => fn () => User::factory()->create(['name' => 'ANA SOUZA', 'email' => 'ana.pessoal@exemplo.test']),
            'conta_de_outro_usuario' => function () {
                $u = User::factory()->create(['name' => 'Ana Souza', 'email' => 'ana@lopes.test']);
                VinculoPortal::create(['user_id' => $u->id, 'portal_user_id' => 99, 'portal_usuario' => 'outra', 'portal_nome' => 'Outra Ana']);
            },
        ];

        foreach ($casos as $motivo => $preparar) {
            VinculoPortal::query()->delete();
            User::query()->delete();
            $preparar();
            $antes = [User::count(), VinculoPortal::count()];

            $this->liberar($this->pessoa())->assertOk()->assertJsonPath('acao', 'pendente')->assertJsonPath('motivo', $motivo);
            $this->assertSame($antes, [User::count(), VinculoPortal::count()], $motivo);
        }

        VinculoPortal::query()->delete();
        User::query()->delete();
        $this->liberar([...$this->pessoa(), 'email' => null])->assertJsonPath('motivo', 'sem_email');
        $this->assertSame(0, User::count());
    }

    public function test_so_executa_o_que_foi_conferido_na_previa(): void
    {
        // Prévia dizia "criar"; nesse meio-tempo a conta passou a existir.
        $conta = User::factory()->create(['name' => 'Ana Souza', 'email' => 'ana@lopes.test']);
        $this->liberar($this->pessoa(), ['acao' => 'criar', 'conta_id' => null])->assertJsonPath('motivo', 'previa_desatualizada');
        $this->liberar($this->pessoa(), ['acao' => 'vincular', 'conta_id' => $conta->id + 1])->assertJsonPath('motivo', 'previa_desatualizada');
        $this->assertSame(0, VinculoPortal::count());

        $this->liberar($this->pessoa(), ['acao' => 'vincular', 'conta_id' => $conta->id])->assertJsonPath('acao', 'vinculado');
    }

    public function test_conta_vinculada_que_foi_desativada_aparece_como_pendente(): void
    {
        $this->liberar($this->pessoa());
        User::sole()->update(['ativo' => false]);

        $this->liberar($this->pessoa())->assertJsonPath('acao', 'pendente')->assertJsonPath('motivo', 'conta_indisponivel');
        $this->assertFalse(User::sole()->ativo);
    }

    #[DataProvider('nomes')]
    public function test_nomes_compativeis(string $a, string $b, bool $esperado): void
    {
        $this->assertSame($esperado, ProvisionamentoPortalService::nomesCompativeis($a, $b));
        $this->assertSame($esperado, ProvisionamentoPortalService::nomesCompativeis($b, $a));
    }

    public static function nomes(): array
    {
        return [
            ['Ana Souza', 'ana de SOUZA', true],
            ['José Conceição Alves', 'Jose Alves', true],
            ['Ana Souza', 'Ana Lima', false],
            ['Ana Souza', 'Mariana Souza', false],
            ['Ana', '---', false],
        ];
    }

    // ------------------------------------------------------------------

    private function pessoa(): array
    {
        return ['id' => 7, 'usuario' => 'ana', 'nome' => 'Ana de Souza', 'email' => 'ana@lopes.test'];
    }

    private function previa(array ...$pessoas): TestResponse
    {
        return $this->withToken(str_repeat('s', 40))->postJson('/api/portal/acessos/previa', ['pessoas' => $pessoas]);
    }

    private function liberar(array $pessoa, ?array $esperado = null): TestResponse
    {
        return $this->withToken(str_repeat('s', 40))->postJson('/api/portal/acessos/liberar', ['pessoa' => $pessoa, 'esperado' => $esperado, 'autorizado_por' => 'admin_portal']);
    }
}
