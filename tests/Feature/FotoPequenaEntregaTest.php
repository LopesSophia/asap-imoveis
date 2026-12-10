<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Models\User;
use App\Services\EntregaFotoService;
use App\Services\PacoteProntosService;
use App\Support\ImagemLocal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\CriaFotosDeEntrega;
use Tests\TestCase;

/**
 * Fotos menores que 800 × 600 px: o sistema entrega, sem IA, uma cópia de
 * exatamente 800 × 600 px (foto inteira ampliada, borda neutra quando a
 * proporção é outra), a partir da versão ATIVA, preservando o original.
 */
class FotoPequenaEntregaTest extends TestCase
{
    use CriaFotosDeEntrega;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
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

    private function enviar(ImovelStaging $staging, string $nome, string $bytes): ImovelStagingFoto
    {
        $id = $this->postJson("/api/imoveis-staging/{$staging->id}/fotos", [
            'fotos' => [UploadedFile::fake()->createWithContent($nome, $bytes)],
        ])->assertCreated()->json('fotos.0.id') ?? $staging->fotos()->orderByDesc('id')->value('id');

        return ImovelStagingFoto::findOrFail($id);
    }

    /** Imagem de uma cor só (para saber de que versão veio cada pixel). */
    private function bytesSolido(int $largura, int $altura, array $rgb, string $formato = 'jpg'): string
    {
        $imagem = imagecreatetruecolor($largura, $altura);
        imagefill($imagem, 0, 0, imagecolorallocate($imagem, ...$rgb));
        ob_start();
        $formato === 'png' ? imagepng($imagem) : imagejpeg($imagem, null, 95);

        return (string) ob_get_clean();
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function pixel(string $bytes, int $x, int $y): array
    {
        $cor = imagecolorat(imagecreatefromstring($bytes), $x, $y);

        return [($cor >> 16) & 0xFF, ($cor >> 8) & 0xFF, $cor & 0xFF];
    }

    private function assertCorProxima(array $esperado, array $obtido, int $tolerancia = 12): void
    {
        foreach ($esperado as $i => $valor) {
            $this->assertEqualsWithDelta($valor, $obtido[$i], $tolerancia, 'Cor '.json_encode($obtido).' ≠ '.json_encode($esperado));
        }
    }

    private function baixar(ImovelStaging $staging, ImovelStagingFoto $foto): string
    {
        $resposta = $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}/download")->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $resposta->baseResponse);

        return file_get_contents($resposta->baseResponse->getFile()->getPathname());
    }

    /** @return array<string, string> destino => bytes, direto do ZIP real (ou da lista, sem a extensão zip). */
    private function arquivosDoPacote(ImovelStaging $staging): array
    {
        if (class_exists(\ZipArchive::class)) {
            $resposta = $this->get("/api/imoveis-staging/{$staging->id}/pacote-prontos.zip")->assertOk();
            $zip = new \ZipArchive;
            $zip->open($resposta->baseResponse->getFile()->getPathname());
            $arquivos = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nome = $zip->getNameIndex($i);
                $arquivos[$nome] = (string) $zip->getFromIndex($i);
            }
            $zip->close();

            return $arquivos;
        }

        return collect(app(PacoteProntosService::class)->montarListaDeArquivos($staging->fresh()))
            ->mapWithKeys(fn ($a) => [$a['destino'] => Storage::disk('local')->get($a['origem'])])
            ->all();
    }

    public function test_foto_horizontal_pequena_sai_em_800x600_no_download_e_no_zip_e_original_preservado(): void
    {
        $staging = $this->staging();
        $original = $this->bytesJpg(640, 480, 5);
        $foto = $this->enviar($staging, 'pequena.jpg', $original);

        $baixado = $this->baixar($staging, $foto);
        $this->assertSame(ImagemLocal::FORMATO_JPG, ImagemLocal::formatoReal($baixado));
        $this->assertSame(['largura' => 800, 'altura' => 600], ImagemLocal::dimensoes($baixado));

        // Mesma proporção (4:3): ampliada sem borda — o canto é da foto, não cinza.
        $this->assertNotEquals([240, 240, 240], $this->pixel($baixado, 1, 1));

        // ZIP: mesmo arquivo do download, na pasta de prontas, como capa.
        $zip = $this->arquivosDoPacote($staging);
        $this->assertSame($baixado, $zip['fotos-para-prontos/01-CAPA.jpg']);
        $this->assertArrayNotHasKey('AJUSTAR-ANTES-DE-ENVIAR.txt', $zip);
        $this->assertEmpty(array_filter(array_keys($zip), fn ($n) => str_starts_with($n, 'precisam-de-ajuste/')));

        // Original preservado (no disco e na pasta "originais").
        $this->assertSame($original, Storage::disk('local')->get($foto->caminho));
        $this->assertSame($original, $zip['originais/01-original.jpg']);
        $this->assertSame([640, 480], [$foto->fresh()->largura, $foto->fresh()->altura]);
    }

    public function test_foto_vertical_pequena_png_sai_em_600x800_com_borda_neutra_nas_laterais(): void
    {
        $staging = $this->staging();
        $foto = $this->enviar($staging, 'vertical.png', $this->bytesSolido(300, 500, [200, 30, 30], 'png'));

        $baixado = $this->baixar($staging, $foto);
        $this->assertSame(ImagemLocal::FORMATO_PNG, ImagemLocal::formatoReal($baixado));
        // Vertical: mínimo do Prontos na vertical (600 × 800), na mesma orientação.
        $this->assertSame(['largura' => 600, 'altura' => 800], ImagemLocal::dimensoes($baixado));

        // 300×500 → 480×800 centralizada: foto inteira no meio, cinza nas laterais.
        $this->assertCorProxima([200, 30, 30], $this->pixel($baixado, 300, 400));
        $this->assertCorProxima([200, 30, 30], $this->pixel($baixado, 300, 2));
        $this->assertCorProxima([200, 30, 30], $this->pixel($baixado, 300, 797));
        $this->assertCorProxima([240, 240, 240], $this->pixel($baixado, 20, 400), 0);
        $this->assertCorProxima([240, 240, 240], $this->pixel($baixado, 580, 400), 0);

        $zip = $this->arquivosDoPacote($staging);
        $this->assertSame($baixado, $zip['fotos-para-prontos/01-CAPA.png']);
    }

    public function test_foto_vertical_no_minimo_vertical_vai_como_esta(): void
    {
        $staging = $this->staging();
        $original = $this->bytesJpg(600, 800, 9);
        $foto = $this->enviar($staging, 'vertical.jpg', $original);

        $this->assertNull($foto->fresh()->problemaEntrega());
        $this->assertFalse($foto->fresh()->entrega()['ajustada']);
        $this->assertSame($original, $this->baixar($staging, $foto));

        // Vertical abaixo do mínimo vertical (590 × 800): ampliada para 600 × 800.
        $menor = $this->enviar($staging, 'vertical-menor.jpg', $this->bytesJpg(590, 800, 10));
        $this->assertTrue($menor->fresh()->entrega()['ajustada']);
        $this->assertSame(['largura' => 600, 'altura' => 800], ImagemLocal::dimensoes($this->baixar($staging, $menor)));
    }

    public function test_foto_larga_com_altura_abaixo_do_minimo_ganha_borda_em_cima_e_embaixo(): void
    {
        $staging = $this->staging();
        $foto = $this->enviar($staging, 'panoramica.jpg', $this->bytesSolido(1600, 500, [20, 120, 40]));

        $baixado = $this->baixar($staging, $foto);
        $this->assertSame(['largura' => 800, 'altura' => 600], ImagemLocal::dimensoes($baixado));
        $this->assertCorProxima([20, 120, 40], $this->pixel($baixado, 400, 300));
        $this->assertCorProxima([20, 120, 40], $this->pixel($baixado, 2, 300));
        $this->assertCorProxima([240, 240, 240], $this->pixel($baixado, 400, 20));
        $this->assertCorProxima([240, 240, 240], $this->pixel($baixado, 400, 580));
    }

    public function test_usa_a_edicao_aprovada_como_fonte_e_troca_a_copia_quando_a_versao_ativa_muda(): void
    {
        $staging = $this->staging();
        $foto = $this->enviar($staging, 'sala.jpg', $this->bytesSolido(640, 480, [30, 30, 200]));

        $antes = $this->baixar($staging, $foto);
        $this->assertCorProxima([30, 30, 200], $this->pixel($antes, 400, 300));
        $copiaAntiga = $foto->fresh()->entrega()['caminho'];
        Storage::disk('local')->assertExists($copiaAntiga);

        // Remoção aprovada (Gemini simulado) devolve uma versão pequena, em PNG.
        config(['services.gemini.key' => 'chave-de-teste']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['inlineData' => [
                'mimeType' => 'image/png', 'data' => base64_encode($this->bytesSolido(700, 500, [230, 200, 20], 'png')),
            ]]]]]],
        ])]);
        $foto->update(['itens_removiveis_sugeridos' => [['categoria' => 'pessoa', 'descricao' => 'pessoa', 'confianca' => 0.9]]]);
        $base = "/api/imoveis-staging/{$staging->id}/fotos/{$foto->id}";
        $edicao = $this->postJson("{$base}/edicoes", ['itens' => [['categoria' => 'pessoa', 'descricao' => 'pessoa']]])->assertStatus(202)->json('id');
        $this->postJson("{$base}/edicoes/{$edicao}/aprovar")->assertOk();
        $edicao = ImovelStagingFotoEdicao::find($edicao);
        $editada = Storage::disk('local')->get($edicao->caminho_arquivo_editado);

        $depois = $this->baixar($staging, $foto->fresh());
        $this->assertSame(ImagemLocal::FORMATO_PNG, ImagemLocal::formatoReal($depois));
        $this->assertSame(['largura' => 800, 'altura' => 600], ImagemLocal::dimensoes($depois));
        $this->assertCorProxima([230, 200, 20], $this->pixel($depois, 400, 300));
        // 700×500 → 800×571: borda fina em cima e embaixo.
        $this->assertCorProxima([240, 240, 240], $this->pixel($depois, 400, 3), 0);

        // Cópia anterior descartada; edição e original intactos.
        Storage::disk('local')->assertMissing($copiaAntiga);
        $this->assertSame($editada, Storage::disk('local')->get($edicao->caminho_arquivo_editado));
        $this->assertSame([700, 500], [$edicao->fresh()->largura, $edicao->fresh()->altura]);

        $zip = $this->arquivosDoPacote($staging);
        $this->assertSame($depois, $zip['fotos-para-prontos/01-CAPA.png']);
    }

    public function test_recorte_aprovado_e_preservado_na_copia_ajustada(): void
    {
        $staging = $this->staging();
        // Recorte já aprovado que hoje está abaixo do mínimo (ex.: feito antes da regra).
        $foto = $this->enviar($staging, 'grande.jpg', $this->bytesSolido(2000, 1500, [10, 10, 10]));
        $caminhoRecorte = "imoveis-staging/{$staging->id}/edicoes/recorte-antigo.jpg";
        Storage::disk('local')->put($caminhoRecorte, $this->bytesSolido(600, 450, [180, 60, 160]));
        $recorte = $foto->edicoes()->create([
            'tipo' => ImovelStagingFotoEdicao::TIPO_RECORTE, 'itens_solicitados' => [], 'prompt_enviado' => '',
            'provider' => 'local', 'modelo' => 'recorte', 'status' => ImovelStagingFotoEdicao::APROVADA,
            'caminho_arquivo_editado' => $caminhoRecorte,
        ]);
        $foto->update(['edicao_ativa_id' => $recorte->id]);

        $baixado = $this->baixar($staging, $foto->fresh());
        $this->assertSame(['largura' => 800, 'altura' => 600], ImagemLocal::dimensoes($baixado));
        $this->assertCorProxima([180, 60, 160], $this->pixel($baixado, 400, 300));
        $this->assertCorProxima([180, 60, 160], $this->pixel($baixado, 2, 2));
    }

    public function test_versao_ajustada_conta_para_o_minimo_e_para_a_conclusao(): void
    {
        $staging = $this->staging(['tipo_imovel' => 'comercial', 'subtipo_imovel' => 'sala_comercial']);
        foreach (range(1, 12) as $i) {
            $this->enviar($staging, "f{$i}.jpg", $this->bytesJpg(800, 600, $i));
        }
        $pequena = $this->enviar($staging, 'pequena.jpg', $this->bytesJpg(700, 500, 77));

        $revisao = $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")->assertOk()->json();
        $this->assertSame(['total' => 13, 'minimo' => 13, 'prontas' => 13, 'faltam' => 0], array_intersect_key($revisao, array_flip(['total', 'minimo', 'prontas', 'faltam'])));
        $this->assertSame([], $revisao['fora_do_padrao']);
        $this->assertSame($pequena->id, $revisao['ajustadas'][0]['foto_id']);
        $this->assertStringContainsString('Foto 13: 700 × 500 px', $revisao['ajustadas'][0]['mensagem']);

        $fotos = $this->getJson("/api/imoveis-staging/{$staging->id}/pacote-prontos")->assertOk()->json('fotos');
        $item = collect($fotos['itens'])->firstWhere('id', $pequena->id);
        $this->assertTrue($item['ajustada']);
        $this->assertSame([800, 600], [$item['largura'], $item['altura']]);
        $this->assertSame([], $fotos['pendentes']);

        $texto = app(PacoteProntosService::class)->montarTextoCompleto($staging->fresh());
        $this->assertStringContainsString('Fotos: 13 pronta(s) de 13 · mínimo 13', $texto);
        $this->assertStringContainsString('Foto 13: 13-foto.jpg · 800 × 600 px', $texto);

        // Conclusão: o mínimo não bloqueia mais (o próximo requisito é a análise das fotos).
        $this->postJson("/api/imoveis-staging/{$staging->id}/finalizar")
            ->assertJsonMissing(['fotos_prontas' => 12]);
        $this->assertStringNotContainsString('Faltam', (string) $this->postJson("/api/imoveis-staging/{$staging->id}/finalizar")->json('message'));
    }

    public function test_arquivo_que_o_sistema_nao_consegue_preparar_fica_em_precisam_de_ajuste_com_o_motivo(): void
    {
        $staging = $this->staging();
        $boa = $this->enviar($staging, 'boa.jpg', $this->bytesJpg(800, 600, 1));

        // PNG pequeno com cabeçalho válido (dimensões legíveis) e dados corrompidos.
        $ihdr = pack('N', 400).pack('N', 300)."\x08\x02\x00\x00\x00";
        $corrompido = "\x89PNG\r\n\x1A\n"
            .pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr))
            .pack('N', 8).'IDAT'.'lixolixo'.pack('N', 0)
            .pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $caminho = "imoveis-staging/{$staging->id}/corrompida.png";
        Storage::disk('local')->put($caminho, $corrompido);
        $ruim = $staging->fotos()->create(['caminho' => $caminho, 'ordem' => 2]);

        $problema = $ruim->fresh()->problemaEntrega();
        $this->assertStringContainsString('400 × 300 px', $problema);
        $this->assertStringContainsString('não conseguiu preparar a versão ajustada', $problema);

        $this->get("/api/imoveis-staging/{$staging->id}/fotos/{$ruim->id}/download")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => "Foto 2 precisa de ajuste: {$problema}"]);

        $revisao = $this->getJson("/api/imoveis-staging/{$staging->id}/fotos-revisao")->json();
        $this->assertSame(1, $revisao['prontas']);
        $this->assertStringContainsString('Foto 2:', $revisao['fora_do_padrao'][0]['mensagem']);

        $lista = collect(app(PacoteProntosService::class)->montarListaDeArquivos($staging->fresh()))->pluck('origem', 'destino');
        $this->assertSame($caminho, $lista['precisam-de-ajuste/foto-02.png']);
        $this->assertSame($boa->caminho, $lista['fotos-para-prontos/01-CAPA.jpg']);
        $this->assertCount(1, $lista->keys()->filter(fn ($d) => str_starts_with($d, 'fotos-para-prontos/')));
        $this->assertSame([], Storage::disk('local')->files(EntregaFotoService::DIRETORIO."/{$staging->id}"));

        if (class_exists(\ZipArchive::class)) {
            $zip = $this->arquivosDoPacote($staging);
            $this->assertStringContainsString("Foto 2: {$problema}", $zip['AJUSTAR-ANTES-DE-ENVIAR.txt']);
        }
    }

    public function test_foto_no_padrao_vai_como_esta_e_apagar_foto_remove_a_copia_ajustada(): void
    {
        $staging = $this->staging();
        $grande = $this->bytesJpg(1200, 900, 3);
        $foto = $this->enviar($staging, 'grande.jpg', $grande);
        $this->assertSame($grande, $this->baixar($staging, $foto));
        $this->assertFalse($foto->fresh()->entrega()['ajustada']);

        $pequena = $this->enviar($staging, 'pequena.jpg', $this->bytesJpg(500, 400, 4));
        $copia = $pequena->fresh()->entrega()['caminho'];
        Storage::disk('local')->assertExists($copia);

        $this->deleteJson("/api/imoveis-staging/{$staging->id}/fotos/{$pequena->id}")->assertOk();
        Storage::disk('local')->assertMissing($copia);
    }
}
