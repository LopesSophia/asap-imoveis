<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RotaLaravel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SimulaNavegadores;
use Tests\TestCase;

/**
 * Vínculo rascunho ↔ corretor e permissões das fotos, com duas contas reais
 * (cada uma com seu navegador autorizado) e um administrador.
 */
class AcessoRascunhoTest extends TestCase
{
    use RefreshDatabase;
    use SimulaNavegadores;

    protected bool $exigirAcessoAutorizado = true;

    private User $ana;

    private User $bruno;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararNavegadores();
        Storage::fake('public');

        $this->ana = User::factory()->create(['email' => 'ana@asap.test', 'password' => 'senha-ana']);
        $this->bruno = User::factory()->create(['email' => 'bruno@asap.test', 'password' => 'senha-bruno']);
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@asap.test', 'password' => 'senha-admin']);

        $this->autorizarNavegadorDe('ana', $this->ana, 'senha-ana', 'Chrome Ana', $this->admin);
        $this->autorizarNavegadorDe('bruno', $this->bruno, 'senha-bruno', 'Chrome Bruno', $this->admin);
        $this->entrarDe('ana', $this->ana, 'senha-ana');
        $this->entrarDe('bruno', $this->bruno, 'senha-bruno', '198.51.100.20');
        $this->req('adm', '192.0.2.1', 'POST', route('login.store'), ['email' => 'admin@asap.test', 'password' => 'senha-admin'])->assertRedirect();
    }

    // ------------------------------------------------------------------
    // 1. Vínculo com o corretor
    // ------------------------------------------------------------------

    public function test_novo_rascunho_pertence_ao_corretor_da_sessao_mesmo_com_corretor_id_forjado(): void
    {
        $id = $this->req('ana', '203.0.113.10', 'POSTJSON', '/api/imoveis-staging', [
            'corretor_id' => $this->bruno->id, // página antiga/forjada: ignorado
            'tipo_imovel' => 'apartamento',
        ])->assertCreated()->json('id');

        $this->assertSame($this->ana->id, ImovelStaging::find($id)->corretor_id);

        // Editar também não troca o dono.
        $this->req('ana', '203.0.113.10', 'PUTJSON', "/api/imoveis-staging/{$id}", [
            'corretor_id' => $this->bruno->id, 'tipo_imovel' => 'casa',
        ])->assertOk();
        $this->assertSame($this->ana->id, ImovelStaging::find($id)->corretor_id);
        $this->assertSame('casa', ImovelStaging::find($id)->tipo_imovel);
    }

    public function test_corretor_nao_abre_nem_edita_rascunho_do_outro_em_nenhuma_rota(): void
    {
        [$rascunho, $foto, $edicao] = $this->rascunhoDaAnaComFotoEEdicao();
        $antes = $rascunho->fresh()->getAttributes();

        $rotas = $this->rotasDeRascunho();
        $this->assertGreaterThanOrEqual(20, count($rotas));

        foreach ($rotas as [$metodo, $uri]) {
            $url = '/'.strtr($uri, ['{imovelStaging}' => $rascunho->id, '{foto}' => $foto->id, '{edicao}' => $edicao->id]);
            $verbo = ['GET' => 'GETJSON', 'POST' => 'POSTJSON', 'PUT' => 'PUTJSON', 'DELETE' => 'DELETEJSON'][$metodo];

            $this->req('bruno', '198.51.100.20', $verbo, $url, ['tipo_imovel' => 'casa', 'fotos' => [UploadedFile::fake()->image('x.jpg')]])
                ->assertNotFound();
        }

        // Nada mudou no rascunho da Ana.
        $this->assertEquals($antes, $rascunho->fresh()->getAttributes());
        $this->assertSame(1, $rascunho->fotos()->count());
        $this->assertSame(1, ImovelStagingFotoEdicao::count());

        // A dona e o administrador continuam com acesso.
        $this->req('ana', '203.0.113.10', 'GETJSON', "/api/imoveis-staging/{$rascunho->id}")->assertOk();
        $this->req('adm', '192.0.2.1', 'GETJSON', "/api/imoveis-staging/{$rascunho->id}")->assertOk();
        $this->req('ana', '203.0.113.10', 'PUTJSON', "/api/imoveis-staging/{$rascunho->id}", ['tipo_imovel' => 'casa'])->assertOk();
    }

    public function test_vinculos_existentes_sao_preservados(): void
    {
        $legado = ImovelStaging::create(['corretor_id' => $this->bruno->id, 'tipo_imovel' => 'apartamento', 'status_propagacao' => 'rascunho']);

        $this->req('bruno', '198.51.100.20', 'GETJSON', "/api/imoveis-staging/{$legado->id}")->assertOk();
        $this->req('ana', '203.0.113.10', 'GETJSON', "/api/imoveis-staging/{$legado->id}")->assertNotFound();
        $this->assertSame($this->bruno->id, $legado->fresh()->corretor_id);
    }

    public function test_toda_rota_de_rascunho_tem_checagem_de_dono(): void
    {
        $sem = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RotaLaravel $r) => str_contains($r->uri(), '{imovelStaging}'))
            ->reject(fn (RotaLaravel $r) => in_array('dono.rascunho', $r->gatherMiddleware(), true))
            ->map(fn (RotaLaravel $r) => $r->uri())
            ->all();

        $this->assertSame([], $sem);
    }

    // ------------------------------------------------------------------
    // 2. Fotos com as permissões do rascunho
    // ------------------------------------------------------------------

    public function test_fotos_novas_ficam_no_disco_privado_e_seguem_as_permissoes_do_rascunho(): void
    {
        $rascunho = $this->rascunhoDe($this->ana);
        $foto = $this->req('ana', '203.0.113.10', 'POSTJSON', "/api/imoveis-staging/{$rascunho->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('sala.jpg', 40, 30)],
        ])->assertCreated()->json('fotos.0');

        Storage::disk('local')->assertExists($foto['caminho']);
        Storage::disk('public')->assertMissing($foto['caminho']);
        $this->assertStringNotContainsString('/storage/', $foto['url']);

        $caminhoUrl = parse_url($foto['url'], PHP_URL_PATH).'?'.parse_url($foto['url'], PHP_URL_QUERY);

        $resposta = $this->req('ana', '203.0.113.10', 'GET', $caminhoUrl)->assertOk();
        $this->assertSame('image/jpeg', $resposta->headers->get('Content-Type'));
        $this->assertStringContainsString('private', $resposta->headers->get('Cache-Control'));
        $this->req('adm', '192.0.2.1', 'GET', $caminhoUrl)->assertOk();

        $this->req('bruno', '198.51.100.20', 'GET', $caminhoUrl)->assertNotFound();
        $this->req('anonimo', '203.0.113.99', 'GET', $caminhoUrl)->assertUnauthorized();
        $this->req('anonimo', '203.0.113.99', 'GET', route('anuncios.foto', $foto['id']))->assertNotFound();

        // Link /storage não entrega o arquivo privado.
        $this->assertNotSame(200, $this->req('bruno', '198.51.100.20', 'GET', '/storage/'.$foto['caminho'])->status());
    }

    public function test_comando_bloqueia_links_antigos_de_rascunho_e_preserva_fotos_de_anuncio_publicado(): void
    {
        $rascunho = $this->rascunhoDe($this->ana);
        $publicado = $this->rascunhoDe($this->ana, 'propagado');

        // Arquivos legados no disco público (como estão hoje no servidor).
        $fotoRascunho = $this->fotoLegada($rascunho, 'imoveis/'.$rascunho->id.'/antiga.jpg');
        Storage::disk('public')->put("imoveis/{$rascunho->id}/edicoes/{$fotoRascunho->id}/9.jpg", 'editada');
        $fotoPublicada = $this->fotoLegada($publicado, 'imoveis/'.$publicado->id.'/capa.jpg');
        Storage::disk('public')->put('imoveis/999/orfa.jpg', 'sem-rascunho');

        $this->assertStringContainsString('/storage/', $fotoPublicada->url);

        // Simulação não move nada.
        $this->artisan('asap:fotos:proteger-rascunhos', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists($fotoRascunho->caminho);

        $this->artisan('asap:fotos:proteger-rascunhos')
            ->expectsOutputToContain('movidos para o disco privado: 3')
            ->expectsOutputToContain('mantidos públicos: 1')
            ->assertSuccessful();

        // Rascunho: arquivos saíram do público (link /storage antigo morre) e
        // continuam acessíveis só pela rota autenticada.
        Storage::disk('public')->assertMissing($fotoRascunho->caminho);
        Storage::disk('public')->assertMissing("imoveis/{$rascunho->id}/edicoes/{$fotoRascunho->id}/9.jpg");
        Storage::disk('public')->assertMissing('imoveis/999/orfa.jpg');
        Storage::disk('local')->assertExists($fotoRascunho->caminho);
        $this->assertSame('jpeg-legado', Storage::disk('local')->get($fotoRascunho->caminho));
        $this->assertNotSame(200, $this->req('anonimo', '203.0.113.99', 'GET', '/storage/'.$fotoRascunho->caminho)->status());
        $this->req('ana', '203.0.113.10', 'GET', parse_url($fotoRascunho->fresh()->url, PHP_URL_PATH))->assertOk();

        // Anúncio publicado: mesmo arquivo, mesmo link /storage, rota pública sem login.
        Storage::disk('public')->assertExists($fotoPublicada->caminho);
        $this->assertSame(url('/storage/'.$fotoPublicada->caminho), $fotoPublicada->fresh()->url);
        $this->req('anonimo', '203.0.113.99', 'GET', route('anuncios.foto', $fotoPublicada->id))->assertOk();

        // Idempotente.
        $this->artisan('asap:fotos:proteger-rascunhos')->expectsOutputToContain('movidos para o disco privado: 0')->assertSuccessful();
    }

    public function test_foto_de_anuncio_publicado_com_arquivo_privado_sai_pela_rota_publica(): void
    {
        $publicado = $this->rascunhoDe($this->ana, 'propagado');
        Storage::disk('local')->put("imoveis/{$publicado->id}/nova.jpg", 'jpeg');
        $foto = ImovelStagingFoto::create(['imovel_staging_id' => $publicado->id, 'caminho' => "imoveis/{$publicado->id}/nova.jpg", 'ordem' => 1]);

        $this->assertStringContainsString('/anuncios/fotos/', $foto->url);
        $this->req('anonimo', '203.0.113.99', 'GET', parse_url($foto->url, PHP_URL_PATH))->assertOk();
    }

    // ------------------------------------------------------------------

    private function rascunhoDe(User $user, string $status = 'rascunho'): ImovelStaging
    {
        return ImovelStaging::create(['corretor_id' => $user->id, 'tipo_imovel' => 'apartamento', 'status_propagacao' => $status]);
    }

    private function fotoLegada(ImovelStaging $staging, string $caminho): ImovelStagingFoto
    {
        Storage::disk('public')->put($caminho, 'jpeg-legado');

        return ImovelStagingFoto::create(['imovel_staging_id' => $staging->id, 'caminho' => $caminho, 'ordem' => 1]);
    }

    /** @return array{0: ImovelStaging, 1: ImovelStagingFoto, 2: ImovelStagingFotoEdicao} */
    private function rascunhoDaAnaComFotoEEdicao(): array
    {
        $rascunho = $this->rascunhoDe($this->ana);
        Storage::disk('local')->put("imoveis/{$rascunho->id}/f.jpg", 'jpeg');
        $foto = ImovelStagingFoto::create(['imovel_staging_id' => $rascunho->id, 'caminho' => "imoveis/{$rascunho->id}/f.jpg", 'ordem' => 1]);
        Storage::disk('local')->put("imoveis/{$rascunho->id}/edicoes/{$foto->id}/1.jpg", 'jpeg');
        $edicao = ImovelStagingFotoEdicao::create([
            'imovel_staging_foto_id' => $foto->id,
            'status' => ImovelStagingFotoEdicao::PENDENTE,
            'itens_solicitados' => [['categoria' => 'pessoa', 'descricao' => 'x']],
            'prompt_enviado' => 'x',
            'provider' => 'gemini',
            'modelo' => 'teste',
            'caminho_arquivo_editado' => "imoveis/{$rascunho->id}/edicoes/{$foto->id}/1.jpg",
        ]);

        return [$rascunho, $foto, $edicao];
    }

    /** @return list<array{0: string, 1: string}> */
    private function rotasDeRascunho(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RotaLaravel $r) => str_contains($r->uri(), '{imovelStaging}'))
            ->map(fn (RotaLaravel $r) => [collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->first(), $r->uri()])
            ->values()
            ->all();
    }
}
