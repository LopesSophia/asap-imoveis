<?php

namespace Tests\Feature;

use App\Models\GeminiUsoMensal;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Models\User;
use App\Services\PacoteProntosService;
use App\Support\ImagemLocal;
use App\Support\RegraFotosImovel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CriaFotosDeEntrega;
use Tests\TestCase;

/**
 * Entrega de fotos: mínimo por tipo, sem máximo, duplicadas entre lotes
 * (sem IA), recorte automático ao clicar em "Cortar" (sem IA), remoção de
 * objeto pelo Gemini (simulado) e download/ZIP da versão ativa.
 */
class EntregaFotosTest extends TestCase
{
    use CriaFotosDeEntrega;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Nenhuma chamada externa: detecção e recorte são locais. Só os
        // testes de remoção registram a resposta simulada do Gemini.
        Http::preventStrayRequests();
        Http::fake([]);
    }

    private function staging(array $atributos = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'tipo_imovel' => 'apartamento',
            'status_propagacao' => 'rascunho',
        ], $atributos));
    }

    /** @param  array<int, UploadedFile>  $arquivos */
    private function enviar(ImovelStaging $staging, array $arquivos): array
    {
        return $this->postJson("/api/imoveis-staging/{$staging->id}/fotos", ['fotos' => $arquivos])
            ->assertCreated()
            ->json();
    }

    private function enviarDiferentes(ImovelStaging $staging, int $quantidade, string $prefixo = 'f'): void
    {
        foreach (array_chunk(range(1, $quantidade), 10) as $lote) {
            $this->enviar($staging, array_map(fn ($i) => $this->fotoDeEntrega("{$prefixo}{$i}.jpg"), $lote));
        }
    }

    // ------------------------------------------------------------------
    // 1. Quantidade de fotos
    // ------------------------------------------------------------------

    public function test_minimo_por_tipo_e_subtipo_confirmado_no_cadastro(): void
    {
        $this->assertSame(25, RegraFotosImovel::minimo('casa'));
        $this->assertSame(25, RegraFotosImovel::minimo('casa', 'sobrado'));
        $this->assertSame(25, RegraFotosImovel::minimo('apartamento'));
        $this->assertSame(25, RegraFotosImovel::minimo('cobertura'));
        $this->assertSame(13, RegraFotosImovel::minimo('comercial', 'sala_comercial'));
        $this->assertSame(13, RegraFotosImovel::minimo('comercial', 'salao_comercial'));
        $this->assertSame(13, RegraFotosImovel::minimo('comercial', 'galpao'));
        $this->assertSame(13, RegraFotosImovel::minimo('apartamento', 'studio'));
        $this->assertSame(13, RegraFotosImovel::minimo('apartamento', 'kitnet'));
    }

    public function test_subtipo_precisa_combinar_com_o_tipo(): void
    {
        $staging = $this->staging();

        $this->putJson("/api/imoveis-staging/{$staging->id}", ['tipo_imovel' => 'casa', 'subtipo_imovel' => 'studio'])
            ->assertStatus(422)->assertJsonValidationErrors('subtipo_imovel');

        $this->putJson("/api/imoveis-staging/{$staging->id}", ['tipo_imovel' => 'apartamento', 'subtipo_imovel' => 'kitnet'])
            ->assertOk();
        $this->assertSame(13, $this->getJson("/api/imoveis-staging/{$staging->id}")->json('minimo_fotos'));

        // Cliente antigo troca o tipo sem mandar subtipo: o subtipo incompatível sai.
        $this->putJson("/api/imoveis-staging/{$staging->id}", ['tipo_imovel' => 'casa'])->assertOk();
        $this->assertNull($staging->fresh()->subtipo_imovel);
    }

    public function test_sala_comercial_com_12_fotos_mostra_quantas_faltam_e_com_13_atinge_o_minimo(): void
    {
        $staging = $this->staging(['tipo_imovel' => 'comercial', 'subtipo_imovel' => 'sala_comercial']);
        $this->enviarDiferentes($staging, 12);

        $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")
            ->assertOk()
            ->assertJson(['total' => 12, 'minimo' => 13, 'prontas' => 12, 'faltam' => 1]);

        $this->postJson("/api/imoveis-staging/{$staging->id}/analisar-fotos")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Faltam 1 fotos para completar o mínimo de 13 (você tem 12).']);

        $this->enviar($staging, [$this->fotoDeEntrega('f13.jpg')]);

        $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")
            ->assertJson(['total' => 13, 'minimo' => 13, 'prontas' => 13, 'faltam' => 0]);
    }

    public function test_apartamento_exige_25_prontas_e_foto_pequena_conta_pela_versao_ampliada(): void
    {
        $staging = $this->staging();
        $this->enviarDiferentes($staging, 24);
        $this->enviar($staging, [$this->fotoDeEntrega('pequena.jpg', 640, 480)]);

        $revisao = $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")->json();

        $this->assertSame(25, $revisao['total']);
        $this->assertSame(25, $revisao['prontas']);
        $this->assertSame(0, $revisao['faltam']);
        $this->assertSame([], $revisao['fora_do_padrao']);
        $this->assertStringContainsString('Foto 25: 640 × 480 px', $revisao['ajustadas'][0]['mensagem']);
    }

    public function test_entrega_com_mais_de_25_fotos_sem_limite_maximo(): void
    {
        $staging = $this->staging();
        $this->enviarDiferentes($staging, 40);

        $revisao = $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")->json();
        $this->assertSame(40, $revisao['total']);
        $this->assertSame(40, $revisao['prontas']);
        $this->assertSame(0, $revisao['faltam']);

        $lista = app(PacoteProntosService::class)->montarListaDeArquivos($staging->fresh());
        $paraProntos = array_filter($lista, fn ($a) => str_starts_with($a['destino'], 'fotos-para-prontos/'));
        $this->assertCount(40, $paraProntos);
        $this->assertContains('fotos-para-prontos/40-foto.jpg', array_column($paraProntos, 'destino'));

        // E todas baixáveis individualmente.
        $ultima = $staging->fotos()->orderByDesc('ordem')->first();
        $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$ultima->id}/download")->assertOk();
    }

    // ------------------------------------------------------------------
    // 2. Duplicadas (sem IA)
    // ------------------------------------------------------------------

    public function test_detecta_copia_identica_e_copia_redimensionada_em_lotes_diferentes(): void
    {
        $staging = $this->staging();
        $original = $this->bytesJpg(1600, 1200, 42);

        // Lote 1: a foto e outras duas diferentes.
        $this->enviar($staging, [
            UploadedFile::fake()->createWithContent('sala.jpg', $original),
            $this->fotoDeEntrega('quarto.jpg'),
            $this->fotoDeEntrega('cozinha.jpg'),
        ]);
        // Lote 2: cópia idêntica (outro nome).
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('sala-copia.jpg', $original)]);
        // Lote 3: a mesma foto redimensionada e recomprimida.
        $imagem = imagecreatefromstring($original);
        $menor = imagescale($imagem, 1000, 750);
        ob_start();
        imagejpeg($menor, null, 55);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('sala-whatsapp.jpg', (string) ob_get_clean())]);

        $revisao = $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")->json();
        $pares = collect($revisao['duplicidades']);

        $numeros = fn (array $par) => collect($par['fotos'])->pluck('numero')->sort()->values()->all();

        $identica = $pares->firstWhere('tipo', 'identica');
        $this->assertNotNull($identica);
        $this->assertSame([1, 4], $numeros($identica));

        $semelhantes = $pares->where('tipo', 'semelhante')->map($numeros)->values()->all();
        $this->assertContains([1, 5], $semelhantes);
        $this->assertContains([4, 5], $semelhantes);

        // Fotos diferentes (2 e 3) nunca entram num par.
        foreach ($pares as $par) {
            $this->assertEmpty(array_intersect([2, 3], $numeros($par)));
        }

        // Miniaturas para comparar lado a lado + sugestão de substituição.
        $this->assertNotEmpty($identica['fotos'][0]['url']);
        $this->assertNotEmpty($identica['fotos'][1]['url']);
        $this->assertStringContainsString('fachada', $revisao['sugestao_substituicao']);
        $this->assertStringContainsString('áreas comuns', $revisao['sugestao_substituicao']);

        Http::assertNothingSent();
    }

    public function test_sugestao_de_substituicao_para_casa_e_fachada_e_area_externa(): void
    {
        $casa = $this->staging(['tipo_imovel' => 'casa', 'subtipo_imovel' => 'sobrado']);

        $sugestao = $this->getJson("/api/imoveis-staging/{$casa->id}/fotos-revisao")->json('sugestao_substituicao');

        $this->assertStringContainsString('fachada', $sugestao);
        $this->assertStringContainsString('área externa', $sugestao);
    }

    public function test_captador_pode_manter_as_duas_fotos_do_par(): void
    {
        $staging = $this->staging();
        $bytes = $this->bytesJpg(1200, 900, 7);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('a.jpg', $bytes)]);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('b.jpg', $bytes)]);
        $ids = $staging->fotos()->pluck('id')->all();

        $this->postJson("/api/imoveis-staging/{$staging->id}/fotos-revisao/ignorar-duplicidade", ['fotos' => $ids])
            ->assertOk()
            ->assertJsonPath('duplicidades', []);
    }

    // ------------------------------------------------------------------
    // 2b. Cortar: recorte automático ao clicar (sem IA)
    // ------------------------------------------------------------------

    public function test_cortar_aplica_recorte_sugerido_na_hora_e_resolve_a_duplicidade(): void
    {
        $staging = $this->staging();
        $bytes = $this->bytesJpg(2000, 1500, 99);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('a.jpg', $bytes)]);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('b.jpg', $bytes)]);
        [$a, $b] = $staging->fotos()->orderBy('ordem')->get()->all();

        $resposta = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$b->id}/recorte", ['par_foto_id' => $a->id])
            ->assertOk()
            ->json();

        $b->refresh();
        $edicao = $b->edicaoAtiva;
        $this->assertSame(ImovelStagingFotoEdicao::TIPO_RECORTE, $edicao->tipo);
        $this->assertSame(ImovelStagingFotoEdicao::APROVADA, $edicao->status);
        $this->assertTrue($resposta['recortada']);
        $this->assertGreaterThanOrEqual(800, $edicao->largura);
        $this->assertGreaterThanOrEqual(600, $edicao->altura);
        $this->assertLessThan(2000, $edicao->largura, 'O recorte precisa mudar o enquadramento.');

        // Destaca outra área: não fica centralizado.
        $r = $edicao->recorte;
        $centroX = ($r['x'] + $r['largura'] / 2) / 2000;
        $centroY = ($r['y'] + $r['altura'] / 2) / 1500;
        $this->assertGreaterThan(0.05, abs($centroX - 0.5) + abs($centroY - 0.5));

        // Original intacto; resultado já é a versão exibida.
        Storage::disk('local')->assertExists($b->caminho);
        $this->assertSame($bytes, Storage::disk('local')->get($b->caminho));
        $this->assertStringContainsString("v={$edicao->id}", $b->url);
        $this->assertSame([], $resposta['revisao']['duplicidades']);

        Http::assertNothingSent();
    }

    public function test_reajustar_outra_sugestao_e_desfazer_o_recorte(): void
    {
        $staging = $this->staging();
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('a.jpg', $this->bytesJpg(2400, 1800, 5))]);
        $foto = $staging->fotos()->first();
        $url = "/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}/recorte";

        $primeiro = $this->postJson($url)->assertOk()->json('recorte');
        $segundo = $this->postJson($url, ['sugestao' => 1])->assertOk()->json('recorte');
        $this->assertNotEquals([$primeiro['x'], $primeiro['y'], $primeiro['largura']], [$segundo['x'], $segundo['y'], $segundo['largura']]);

        // Reajuste manual: sempre em coordenadas da base (não recorta o recorte).
        $manual = $this->postJson($url, ['x' => 100, 'y' => 50, 'largura' => 1200, 'altura' => 900])->assertOk()->json();
        $this->assertSame(['x' => 100, 'y' => 50, 'largura' => 1200, 'altura' => 900], array_intersect_key($manual['recorte'], array_flip(['x', 'y', 'largura', 'altura'])));
        $this->assertSame(2400, $manual['base_largura']);

        $this->postJson($url, ['x' => 0, 'y' => 0, 'largura' => 700, 'altura' => 500])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'O recorte ficou com 700 × 500 px. Ele precisa ter pelo menos 800 × 600 px na horizontal ou 600 × 800 px na vertical.']);

        // Recorte vertical de uma foto horizontal: vale o mínimo vertical (600 × 800).
        $vertical = $this->postJson($url, ['x' => 300, 'y' => 0, 'largura' => 900, 'altura' => 1200])->assertOk()->json();
        $this->assertSame(['largura' => 900, 'altura' => 1200], array_intersect_key($vertical['recorte'], array_flip(['largura', 'altura'])));
        $this->postJson($url, ['x' => 0, 'y' => 0, 'largura' => 590, 'altura' => 900])->assertStatus(422);

        // Sem limite de recortes por foto ou imóvel.
        foreach (range(2, 7) as $n) {
            $this->postJson($url, ['sugestao' => $n])->assertOk();
        }

        $this->deleteJson($url)->assertOk();
        $this->assertNull($foto->fresh()->edicao_ativa_id);
        $this->deleteJson($url)->assertStatus(422);

        // Recortes não consomem a cota do Gemini.
        $this->assertSame(0, (int) GeminiUsoMensal::sum('quantidade'));
        Http::assertNothingSent();
    }

    public function test_foto_sem_recorte_adequado_e_mantida_e_sugere_substituir(): void
    {
        $staging = $this->staging(['tipo_imovel' => 'casa']);
        $this->enviar($staging, [$this->fotoDeEntrega('a.jpg', 850, 640)]);
        $foto = $staging->fotos()->first();

        $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}/recorte")
            ->assertStatus(422)
            ->assertJson(['sem_recorte_adequado' => true])
            ->assertJsonFragment(['sugestao_substituicao' => 'Substitua por uma foto da fachada ou da área externa.']);

        $this->assertNull($foto->fresh()->edicao_ativa_id);
    }

    public function test_recorte_respeita_a_orientacao_exif_da_foto_de_celular(): void
    {
        $staging = $this->staging();
        // 1600×1200 gravada "deitada" com EXIF Orientation=6: aparece 1200×1600.
        $bytes = $this->jpgComOrientacao($this->bytesJpg(1600, 1200, 3), 6);
        $this->enviar($staging, [UploadedFile::fake()->createWithContent('retrato.jpg', $bytes)]);
        $foto = $staging->fotos()->first();

        $this->assertSame([1200, 1600], [$foto->largura, $foto->altura]);

        $dados = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}/recorte")->assertOk()->json();
        $this->assertSame(1200, $dados['base_largura']);
        $this->assertSame(1600, $dados['base_altura']);
        $this->assertLessThanOrEqual(1200, $dados['recorte']['x'] + $dados['recorte']['largura']);
    }

    public function test_substituir_foto_mantem_posicao_e_capa(): void
    {
        $staging = $this->staging();
        $this->enviarDiferentes($staging, 3);
        $fotos = $staging->fotos()->orderBy('ordem')->get();
        $staging->update(['foto_capa_id' => $fotos[1]->id]);

        $nova = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$fotos[1]->id}/substituir", [
            'fotos' => [$this->fotoDeEntrega('fachada.jpg')],
        ])->assertCreated()->json('foto');

        $this->assertNull(ImovelStagingFoto::find($fotos[1]->id));
        $this->assertSame($fotos[1]->ordem, $nova['ordem']);
        $this->assertSame($nova['id'], $staging->fresh()->foto_capa_id);
        $this->assertSame(3, $staging->fotos()->count());
    }

    // ------------------------------------------------------------------
    // 3. Remoção de objeto (Gemini simulado)
    // ------------------------------------------------------------------

    private function simularGemini(string $bytesResultado): void
    {
        config(['services.gemini.key' => 'chave-de-teste']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($bytesResultado)]]]]]],
            ]),
        ]);
    }

    public function test_remover_logomarca_marcada_exige_foto_autorizada_e_so_ativa_apos_aprovacao(): void
    {
        $staging = $this->staging();
        $this->enviar($staging, [$this->fotoDeEntrega('a.jpg', 1200, 900)]);
        $foto = $staging->fotos()->first();
        $original = Storage::disk('local')->get($foto->caminho);
        $this->simularGemini($this->bytesJpg(1184, 888, 11, 'png'));
        $base = "/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}";

        // Custo e cota informados antes de gerar.
        $info = $this->getJson("{$base}/itens-removiveis")->assertOk()->json();
        $this->assertSame('cerca de US$ 0,04', $info['cota']['custo_estimado']);
        $this->assertArrayHasKey('logomarca', $info['categorias_manuais']);
        $restantesAntes = $info['cota']['restantes_mes'];

        $item = ['categoria' => 'logomarca', 'origem' => 'manual', 'descricao' => 'logo no canto', 'regiao' => ['x' => 0.7, 'y' => 0.8, 'largura' => 0.25, 'altura' => 0.15]];

        $this->postJson("{$base}/edicoes", ['itens' => [$item]])
            ->assertStatus(422)->assertJsonValidationErrors('foto_autorizada');

        // Defeito do imóvel não é categoria marcável.
        $this->postJson("{$base}/edicoes", ['itens' => [[...$item, 'categoria' => 'mancha']], 'foto_autorizada' => true])
            ->assertStatus(422);

        $edicao = $this->postJson("{$base}/edicoes", ['itens' => [$item], 'foto_autorizada' => true])
            ->assertStatus(202)->json();

        $edicao = ImovelStagingFotoEdicao::find($edicao['id']);
        $this->assertSame(ImovelStagingFotoEdicao::GERADA, $edicao->status);
        $this->assertStringContainsString('Logomarca: logo no canto (região marcada na foto: de 70% a 95% da largura', $edicao->prompt_enviado);
        $this->assertNull($foto->fresh()->edicao_ativa_id, 'Só ativa depois da aprovação.');

        // Clique repetido não gera outra cobrança enquanto há uma tentativa aguardando decisão.
        $this->assertSame($restantesAntes - 1, $this->getJson("{$base}/itens-removiveis")->json('cota.restantes_mes'));
        $this->assertSame($edicao->id, $this->getJson("{$base}/itens-removiveis")->json('edicao_pendente.id'));

        $this->postJson("{$base}/edicoes/{$edicao->id}/aprovar")->assertOk();
        $this->assertSame($edicao->id, $foto->fresh()->edicao_ativa_id);

        // Formato real do resultado (PNG) refletido no nome; original preservado.
        $this->assertStringEndsWith('.png', $edicao->fresh()->caminho_arquivo_editado);
        $this->assertSame($original, Storage::disk('local')->get($foto->caminho));
        Http::assertSentCount(1);
    }

    public function test_clique_repetido_enquanto_processa_nao_duplica_a_chamada(): void
    {
        $staging = $this->staging();
        $this->enviar($staging, [$this->fotoDeEntrega('a.jpg', 1200, 900)]);
        $foto = $staging->fotos()->first();
        $foto->update(['itens_removiveis_sugeridos' => [['categoria' => 'pessoa', 'descricao' => 'pessoa na porta', 'confianca' => 0.9]]]);

        $pendente = $foto->edicoes()->create([
            'tipo' => ImovelStagingFotoEdicao::TIPO_REMOCAO, 'itens_solicitados' => [], 'prompt_enviado' => 'x',
            'provider' => 'gemini', 'modelo' => 'm', 'status' => ImovelStagingFotoEdicao::PROCESSANDO,
        ]);

        $resposta = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}/edicoes", [
            'itens' => [['categoria' => 'pessoa', 'descricao' => 'pessoa na porta']],
        ])->assertOk();

        $this->assertSame($pendente->id, $resposta->json('id'));
        $this->assertSame(1, $foto->edicoes()->count());
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // 4. Entrega pronta para download
    // ------------------------------------------------------------------

    public function test_download_individual_e_zip_usam_a_versao_ativa_com_recorte_e_remocao(): void
    {
        $staging = $this->staging();
        $this->enviarDiferentes($staging, 3);
        $this->enviar($staging, [$this->fotoDeEntrega('pequena.jpg', 640, 480)]);
        [$f1, $f2, $f3, $pequena] = $staging->fotos()->orderBy('ordem')->get()->all();

        // f1: recorte (o envio padrão é 800×600; troca por uma foto maior para caber o recorte).
        $f1 = ImovelStagingFoto::find($this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$f1->id}/substituir", [
            'fotos' => [$this->fotoDeEntrega('grande.jpg', 2000, 1500)],
        ])->assertCreated()->json('foto.id'));
        $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$f1->id}/recorte")->assertOk();
        $recorte = $f1->fresh()->edicaoAtiva;

        // f2: remoção aprovada (PNG vindo do Gemini simulado).
        $f2->update(['itens_removiveis_sugeridos' => [['categoria' => 'pessoa', 'descricao' => 'pessoa', 'confianca' => 0.9]]]);
        $this->simularGemini($this->bytesJpg(1184, 888, 21, 'png'));
        $remocao = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$f2->id}/edicoes", [
            'itens' => [['categoria' => 'pessoa', 'descricao' => 'pessoa']],
        ])->assertStatus(202)->json('id');
        $this->postJson("/api/imoveis-staging/{$staging->id}/fotos/{$f2->id}/edicoes/{$remocao}/aprovar")->assertOk();
        $remocao = ImovelStagingFotoEdicao::find($remocao);

        // Download individual: versão ativa, nome com o formato real.
        $baixado = $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$f1->id}/download")->assertOk();
        $this->assertStringContainsString('attachment', $baixado->headers->get('Content-Disposition'));
        // Mesmo nome do arquivo no ZIP (fotos-para-prontos/01-CAPA.jpg).
        $this->assertStringContainsString("imovel-{$staging->id}-01-CAPA.jpg", $baixado->headers->get('Content-Disposition'));
        $this->assertSame(Storage::disk('local')->get($recorte->caminho_arquivo_editado), file_get_contents($baixado->getFile()->getPathname()));

        $png = $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$f2->id}/download")->assertOk();
        $this->assertSame('image/png', $png->headers->get('Content-Type'));
        $this->assertStringContainsString("imovel-{$staging->id}-02-foto.png", $png->headers->get('Content-Disposition'));
        $this->assertSame(ImagemLocal::FORMATO_PNG, ImagemLocal::formatoReal(file_get_contents($png->getFile()->getPathname())));

        // Menor que 800 × 600: baixa a cópia 800 × 600 gerada pelo sistema.
        $ampliada = $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$pequena->id}/download")->assertOk();
        $bytesAmpliada = file_get_contents($ampliada->getFile()->getPathname());
        $this->assertSame(['largura' => 800, 'altura' => 600], ImagemLocal::dimensoes($bytesAmpliada));
        $this->assertStringContainsString("imovel-{$staging->id}-04-foto.jpg", $ampliada->headers->get('Content-Disposition'));

        // ZIP: mesmas versões ativas; a pequena entra pela cópia ampliada.
        $lista = collect(app(PacoteProntosService::class)->montarListaDeArquivos($staging->fresh()))->pluck('origem', 'destino');
        $this->assertSame($recorte->caminho_arquivo_editado, $lista['fotos-para-prontos/01-CAPA.jpg']);
        $this->assertSame($remocao->caminho_arquivo_editado, $lista['fotos-para-prontos/02-foto.png']);
        $this->assertSame($f3->caminho, $lista['fotos-para-prontos/03-foto.jpg']);
        $this->assertSame($bytesAmpliada, Storage::disk('local')->get($lista['fotos-para-prontos/04-foto.jpg']));
        $this->assertFalse($lista->has('precisam-de-ajuste/foto-04.jpg'));

        $texto = app(PacoteProntosService::class)->montarTextoCompleto($staging->fresh());
        $this->assertStringContainsString('Fotos: 4 pronta(s) de 4 · mínimo 25', $texto);
        $this->assertStringContainsString('Foto 01: 01-CAPA.jpg', $texto);
        $this->assertStringContainsString('Foto 04: 04-foto.jpg · 800 × 600 px', $texto);
        $this->assertStringNotContainsString('Precisa de ajuste', $texto);

        if (class_exists(\ZipArchive::class)) {
            $resposta = $this->get("/api/imoveis-staging/{$staging->id}/pacote-prontos.zip")->assertOk();
            $zip = new \ZipArchive;
            $zip->open($resposta->getFile()->getPathname());
            $this->assertSame(Storage::disk('local')->get($recorte->caminho_arquivo_editado), $zip->getFromName('fotos-para-prontos/01-CAPA.jpg'));
            $this->assertSame(Storage::disk('local')->get($remocao->caminho_arquivo_editado), $zip->getFromName('fotos-para-prontos/02-foto.png'));
            $this->assertSame($bytesAmpliada, $zip->getFromName('fotos-para-prontos/04-foto.jpg'));
            $this->assertFalse($zip->getFromName('AJUSTAR-ANTES-DE-ENVIAR.txt'));
            $zip->close();
        }
    }

    public function test_conclusao_conta_so_fotos_prontas(): void
    {
        $staging = $this->staging(['tipo_imovel' => 'comercial', 'fotos_analisadas_em' => now()]);
        $this->enviarDiferentes($staging, 12);
        // Arquivo que o sistema não consegue abrir nem ampliar.
        $staging->fotos()->create(['caminho' => 'imoveis-staging/quebrada.jpg', 'ordem' => 99]);
        $staging->update(['fotos_analisadas_em' => now()]);

        $this->postJson("/api/imoveis-staging/{$staging->id}/finalizar")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Faltam 1 fotos para completar o mínimo de 13 (você tem 12). 1 foto(s) precisam de ajuste.']);
    }

    /** Insere um segmento APP1/EXIF mínimo com a orientação pedida. */
    private function jpgComOrientacao(string $jpg, int $orientacao): string
    {
        $tiff = 'MM'.pack('n', 42).pack('N', 8)
            .pack('n', 1)
            .pack('n', 0x0112).pack('n', 3).pack('N', 1).pack('n', $orientacao).pack('n', 0)
            .pack('N', 0);
        $app1 = "Exif\0\0".$tiff;

        return substr($jpg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpg, 2);
    }
}
