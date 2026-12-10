<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * Vídeos e tour virtual: só o administrador cadastra, seleciona e ordena
 * (também no servidor); o relatório lista só os selecionados, na seção do
 * destino, com "Copiar link".
 */
class VideosImovelTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private User $admin;

    private User $captador;

    private ImovelStaging $imovel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@asap.test', 'password' => 'senha-admin']);
        $this->req('adm', '192.0.2.1', 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => 'senha-admin'])
            ->assertRedirect(route('admin.acessos.index'));

        $this->captador = User::factory()->create(['email' => 'cap@asap.test', 'password' => 'senha-cap']);
        $this->autorizarNavegadorDe('cap', $this->captador, 'senha-cap', 'Chrome cap', $this->admin);
        $this->entrarDe('cap', $this->captador, 'senha-cap');

        $this->imovel = ImovelStaging::create([
            'corretor_id' => $this->captador->id,
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'venda',
            'status_propagacao' => 'rascunho',
        ]);
    }

    private function adm(string $metodo, string $url, array $dados = [])
    {
        return $this->req('adm', '192.0.2.1', $metodo, $url, $dados);
    }

    private function cap(string $metodo, string $url, array $dados = [])
    {
        return $this->req('cap', '203.0.113.10', $metodo, $url, $dados);
    }

    private function cadastrar(string $titulo, string $url, string $destino, bool $incluir = true): ImovelStagingLink
    {
        $this->adm('POST', route('admin.imoveis.links.store', $this->imovel), [
            'titulo' => $titulo, 'url' => $url, 'destino' => $destino, 'incluir_no_relatorio' => $incluir ? '1' : '0',
        ])->assertRedirect(route('admin.imoveis.links.index', $this->imovel));

        return ImovelStagingLink::where('titulo', $titulo)->sole();
    }

    /** @return array<string, array<int, array<string, mixed>>> bloco => campos */
    private function blocosDeLinks(string $quem): array
    {
        $dados = ($quem === 'adm' ? $this->adm('GETJSON', "/api/imoveis-staging/{$this->imovel->id}/pacote-prontos") : $this->cap('GETJSON', "/api/imoveis-staging/{$this->imovel->id}/pacote-prontos"))
            ->assertOk()->json();
        $sites = collect($dados['relatorio']['etapas'])->firstWhere('titulo', 'Sites');

        return collect($sites['blocos'])->whereIn('titulo', ['Vídeos', 'Tour Virtual'])
            ->mapWithKeys(fn ($b) => [$b['titulo'] => collect($b['linhas'])->flatten(1)->all()])->all();
    }

    public function test_admin_cadastra_seleciona_ordena_e_o_relatorio_lista_so_os_selecionados(): void
    {
        $this->adm('GET', route('admin.imoveis.index'))->assertOk()->assertSee('Vídeos e tour');
        $this->adm('GET', route('admin.imoveis.links.index', $this->imovel))->assertOk()->assertSee('Cadastrar link');

        $v1 = $this->cadastrar('Vídeo da fachada', 'https://youtu.be/fachada', 'videos');
        $v2 = $this->cadastrar('Vídeo da sala', 'https://youtu.be/sala', 'videos');
        $fora = $this->cadastrar('Vídeo antigo', 'https://youtu.be/antigo', 'videos', false);
        $tour = $this->cadastrar('Tour 360', 'https://tour.exemplo.com/360', 'tour_virtual');
        $this->assertFalse($fora->incluir_no_relatorio);

        $blocos = $this->blocosDeLinks('cap');
        $this->assertSame(['Vídeo da fachada', 'Vídeo da sala'], array_column($blocos['Vídeos'], 'rotulo'));
        $this->assertSame(['https://youtu.be/fachada', 'https://youtu.be/sala'], array_column($blocos['Vídeos'], 'copiar'));
        $this->assertSame(['link', 'link'], array_column($blocos['Vídeos'], 'tipo'));
        $this->assertSame(['Tour 360'], array_column($blocos['Tour Virtual'], 'rotulo'));

        // Ordem: sobe o segundo vídeo; selecionar o antigo; tirar a sala.
        $this->adm('POST', route('admin.imoveis.links.mover', [$this->imovel, $v2]), ['direcao' => 'cima'])->assertRedirect();
        $this->adm('POST', route('admin.imoveis.links.selecao', [$this->imovel, $fora]), ['incluir_no_relatorio' => '1'])->assertRedirect();
        $this->adm('POST', route('admin.imoveis.links.selecao', [$this->imovel, $v1]), ['incluir_no_relatorio' => '0'])->assertRedirect();
        $this->assertSame(['Vídeo da sala', 'Vídeo antigo'], array_column($this->blocosDeLinks('cap')['Vídeos'], 'rotulo'));

        // Trocar o destino: o vídeo antigo vira tour (fim da lista do tour).
        $this->adm('POST', route('admin.imoveis.links.update', [$this->imovel, $fora]), [
            '_method' => 'PUT', 'titulo' => 'Tour do prédio', 'url' => 'https://tour.exemplo.com/predio', 'destino' => 'tour_virtual', 'incluir_no_relatorio' => '1',
        ])->assertRedirect();
        $blocos = $this->blocosDeLinks('adm');
        $this->assertSame(['Vídeo da sala'], array_column($blocos['Vídeos'], 'rotulo'));
        $this->assertSame(['Tour 360', 'Tour do prédio'], array_column($blocos['Tour Virtual'], 'rotulo'));

        // TXT do ZIP: mesma lista.
        $texto = $this->adm('GETJSON', "/api/imoveis-staging/{$this->imovel->id}/pacote-prontos")->json('texto_completo');
        $this->assertStringContainsString("[Vídeos]\nVídeo da sala: https://youtu.be/sala\n", $texto);
        $this->assertStringContainsString("[Tour Virtual]\nTour 360: https://tour.exemplo.com/360\nTour do prédio: https://tour.exemplo.com/predio\n", $texto);
        $this->assertStringNotContainsString('fachada', $texto);

        $this->adm('POST', route('admin.imoveis.links.destroy', [$this->imovel, $tour]), ['_method' => 'DELETE'])->assertRedirect();
        $this->assertSame(['Tour do prédio'], array_column($this->blocosDeLinks('adm')['Tour Virtual'], 'rotulo'));

        // Só o administrador recebe o atalho para gerenciar.
        $this->assertNotNull($this->adm('GETJSON', "/api/imoveis-staging/{$this->imovel->id}/pacote-prontos")->json('url_gerenciar_links'));
        $this->assertNull($this->cap('GETJSON', "/api/imoveis-staging/{$this->imovel->id}/pacote-prontos")->json('url_gerenciar_links'));
    }

    public function test_sem_link_selecionado_a_secao_diz_o_que_fazer_sem_copiar(): void
    {
        $this->cadastrar('Rascunho', 'https://youtu.be/x', 'videos', false);
        $blocos = $this->blocosDeLinks('cap');
        $this->assertNull($blocos['Vídeos'][0]['copiar']);
        $this->assertStringContainsString('Nenhum vídeo selecionado', $blocos['Vídeos'][0]['acao']);
        $this->assertStringContainsString('Nenhum tour virtual selecionado', $blocos['Tour Virtual'][0]['acao']);
    }

    public function test_link_invalido_e_destino_invalido_sao_recusados(): void
    {
        $this->adm('POST', route('admin.imoveis.links.store', $this->imovel), ['titulo' => 'X', 'url' => 'javascript:alert(1)', 'destino' => 'videos'])
            ->assertSessionHasErrors('url');
        $this->adm('POST', route('admin.imoveis.links.store', $this->imovel), ['titulo' => 'X', 'url' => 'https://ok.com', 'destino' => 'anexos'])
            ->assertSessionHasErrors('destino');
        $this->assertSame(0, ImovelStagingLink::count());
    }

    public function test_captador_nao_altera_selecao_nem_links_mesmo_chamando_o_servidor(): void
    {
        $link = $this->cadastrar('Vídeo', 'https://youtu.be/v', 'videos');
        $antes = $link->fresh()->toArray();

        $this->cap('GET', route('admin.imoveis.index'))->assertForbidden();
        $this->cap('GET', route('admin.imoveis.links.index', $this->imovel))->assertForbidden();
        $this->cap('POST', route('admin.imoveis.links.store', $this->imovel), ['titulo' => 'Invasor', 'url' => 'https://mal.com', 'destino' => 'videos'])->assertForbidden();
        $this->cap('POSTJSON', route('admin.imoveis.links.store', $this->imovel), ['titulo' => 'Invasor', 'url' => 'https://mal.com', 'destino' => 'videos'])->assertForbidden();
        $this->cap('POST', route('admin.imoveis.links.selecao', [$this->imovel, $link]), ['incluir_no_relatorio' => '0'])->assertForbidden();
        $this->cap('POST', route('admin.imoveis.links.mover', [$this->imovel, $link]), ['direcao' => 'baixo'])->assertForbidden();
        $this->cap('POST', route('admin.imoveis.links.update', [$this->imovel, $link]), ['_method' => 'PUT', 'titulo' => 'X', 'url' => 'https://mal.com', 'destino' => 'videos'])->assertForbidden();
        $this->cap('POST', route('admin.imoveis.links.destroy', [$this->imovel, $link]), ['_method' => 'DELETE'])->assertForbidden();

        $this->assertSame(1, ImovelStagingLink::count());
        $this->assertSame($antes, $link->fresh()->toArray());

        // Mas o dono do imóvel vê os links selecionados no relatório.
        $this->assertSame(['Vídeo'], array_column($this->blocosDeLinks('cap')['Vídeos'], 'rotulo'));

        // Sem login: nada.
        $this->req('anon', '198.51.100.1', 'POST', route('admin.imoveis.links.store', $this->imovel), ['titulo' => 'X', 'url' => 'https://x.com', 'destino' => 'videos'])
            ->assertRedirect(route('login'));
    }

    public function test_link_de_outro_imovel_nao_pode_ser_alterado_pela_rota_deste(): void
    {
        $outro = ImovelStaging::create(['corretor_id' => $this->captador->id, 'tipo_imovel' => 'casa', 'status_propagacao' => 'rascunho']);
        $link = $this->cadastrar('Vídeo', 'https://youtu.be/v', 'videos');

        $this->adm('POST', route('admin.imoveis.links.selecao', [$outro, $link]), ['incluir_no_relatorio' => '0'])->assertNotFound();
        $this->assertTrue($link->fresh()->incluir_no_relatorio);
    }
}
