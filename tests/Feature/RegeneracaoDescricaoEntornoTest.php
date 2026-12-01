<?php

namespace Tests\Feature;

use App\Jobs\GerarDescricaoImovelJob;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\User;
use App\Services\BuscaAnoConstrucaoService;
use App\Services\GeracaoTituloDescricaoService;
use App\Support\ChaveGoogleMaps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\Concerns\CriaFotosDeEntrega;
use Tests\TestCase;

/**
 * Pesquisa de entorno → resultados na tela → "Gerar descrição novamente".
 *
 * A regeneração usa o fluxo REAL (mesmo endpoint, job, consolidação,
 * geração + revisão e validador) com ?regenerar=1: a descrição atual fica
 * salva até a nova ser concluída e só é trocada no sucesso. Nenhuma chamada
 * real: Google e Anthropic são sempre fakes.
 */
class RegeneracaoDescricaoEntornoTest extends TestCase
{
    use CriaFotosDeEntrega;

    use RefreshDatabase, IsolaFaixaDeTamanho;

    private const CHAVE_GOOGLE = 'AIzaChaveSecretaDeTeste_123456789';

    private const TITULO_ANTIGO = 'Título antigo escrito antes da pesquisa';

    private const DESCRICAO_ANTIGA = "Descrição anterior, gerada antes da pesquisa de entorno.\n\nO IMÓVEL\nTexto anterior.";

    private const ABERTURA = 'Apartamento com um dormitório em suíte, para locação no Tatuapé, com cozinha americana integrada à sala e sacada com vista urbana. '
        .'A unidade conta com armários planejados e fechadura eletrônica. O condomínio oferece piscina, academia e churrasqueira, reunindo lazer e praticidade em um mesmo endereço do bairro.';

    protected function setUp(): void
    {
        parent::setUp();

        // Assunto destes testes não é o tamanho (ver FaixaTamanhoDescricaoTest).
        $this->isolarFaixaDeTamanho();

        config(['services.google_maps.key' => self::CHAVE_GOOGLE, 'services.anthropic.key' => 'chave-anthropic-de-teste']);

        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
        // Ano de construção nunca é buscado nestes testes (seria outra chamada).
        $this->mock(BuscaAnoConstrucaoService::class)->shouldReceive('buscar')->andReturnNull();
    }

    private function staging(array $atributos = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'logradouro' => 'Rua Tuiuti',
            'numero' => '100',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'metragem' => 45,
            'quartos' => 1,
            'suites' => 1,
            'banheiros' => 1,
            'em_condominio' => true,
            'observacoes_corretor' => 'Piscina, academia e churrasqueira no condomínio. Proprietário só aceita fiador.',
            // Fonte dos itens citados no texto de referência (sacada, vista,
            // fechadura): comodidade sem fonte bloqueia a descrição.
            'diferenciais_outros' => ['sacada com vista urbana', 'fechadura eletrônica'],
            'titulo_site' => self::TITULO_ANTIGO,
            'descricao_gerada' => self::DESCRICAO_ANTIGA,
        ], $atributos));
    }

    private function descricaoNova(): string
    {
        return self::ABERTURA."\n\n"
            ."O IMÓVEL\nA planta reúne sala de estar e jantar, cozinha integrada e dormitório em suíte com armários planejados. "
            ."A sacada tem vista urbana e o acesso conta com fechadura eletrônica.\n\n"
            ."CONDOMÍNIO\nAs áreas comuns incluem piscina, academia e churrasqueira.\n\n"
            ."ACEITA PET\nMediante consulta ao proprietário.\n\n"
            .'Agende uma visita e conheça o imóvel.';
    }

    private function respostaIa(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]], 'stop_reason' => 'tool_use'];
    }

    /** Google fake: geocoding + uma resposta por categoria da Nearby Search. */
    private function fakeGoogle(): void
    {
        $lugar = fn (string $nome, float $lat, string $endereco) => [
            'displayName' => ['text' => $nome],
            'location' => ['latitude' => $lat, 'longitude' => -46.5750],
            'formattedAddress' => $endereco,
        ];
        $porTipo = [
            'shopping_mall' => [$lugar('Shopping Metrô Tatuapé', -23.5400, 'Rua Domingos Agostim, 91 - Tatuapé')],
            'bakery' => [$lugar('Padaria A', -23.5410, 'Rua Itapura, 10 - Tatuapé'), $lugar('Padaria B', -23.5420, 'Rua Itapura, 20 - Tatuapé')],
            'pharmacy' => [$lugar('Farmácia Central', -23.5410, 'Av. Celso Garcia, 4000 - Tatuapé')],
            'supermarket' => [],
            'gym' => [],
            'park' => [$lugar('Parque do Piqueri', -23.5300, 'Rua Tuiuti, 515 - Tatuapé')],
            'school' => [],
            'subway_station' => [$lugar('Tatuapé', -23.5405, 'Av. Radial Leste - Tatuapé')],
        ];

        Http::fake(function (Request $request) use ($porTipo) {
            if (str_contains($request->url(), 'geocode')) {
                return Http::response(['status' => 'OK', 'results' => [[
                    'geometry' => ['location' => ['lat' => -23.5420, 'lng' => -46.5750]],
                    'formatted_address' => 'Rua Tuiuti, 100 - Tatuapé, São Paulo - SP',
                ]]], 200);
            }
            if (str_contains($request->url(), 'places.googleapis.com')) {
                return Http::response(['places' => $porTipo[$request->data()['includedTypes'][0]] ?? []], 200);
            }

            return Http::response([], 404);
        });
    }

    /** @return array<string, string[]> rótulo → itens */
    private function itensPorCategoria(array $status): array
    {
        return collect($status['categorias'])->mapWithKeys(fn (array $c) => [$c['rotulo'] => $c['itens']])->all();
    }

    // ==================================================================
    // Resultados do entorno e botão
    // ==================================================================

    public function test_pesquisa_bem_sucedida_devolve_os_resultados_por_categoria(): void
    {
        $this->fakeGoogle();
        $imovel = $this->staging();

        $status = $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao?forcar=1")
            ->assertOk()
            ->json('entorno_status');

        $this->assertTrue($status['pesquisado']);
        $itens = $this->itensPorCategoria($status);

        $this->assertContains('Metrô: Tatuapé — 0,2 km', $itens['VIAS DE ACESSO']);
        $this->assertSame(['Shopping Metrô Tatuapé — 0,2 km'], $itens['SHOPPINGS PRÓXIMOS']);
        $this->assertSame(['2 padarias', '1 farmácia'], $itens['COMÉRCIOS PRÓXIMOS']);
        $this->assertSame(['Parque do Piqueri — 1,3 km'], $itens['OPÇÕES DE LAZER']);
        $this->assertSame([], $itens['COLÉGIOS E UNIVERSIDADES']);

        // A pesquisa não toca título nem descrição.
        $this->assertSame(self::DESCRICAO_ANTIGA, $imovel->fresh()->descricao_gerada);
        $this->assertSame(self::TITULO_ANTIGO, $imovel->fresh()->titulo_site);
    }

    public function test_tela_exibe_resultados_do_entorno_e_oferece_gerar_descricao_novamente(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        // Painel de resultados por categoria (texto via textContent).
        $this->assertStringContainsString('id="entorno-resultados"', $html);
        $this->assertStringContainsString('AsapEntorno.resultadosEntorno(entornoStatus)', $html);
        $this->assertStringContainsString('li.textContent = texto', $html);

        // Botão visível que usa o endpoint real de geração com regenerar=1.
        $this->assertMatchesRegularExpression('/<button[^>]+id="btn-gerar-descricao-novamente"[^>]*>Gerar descrição novamente<\/button>/u', $html);
        $this->assertStringNotContainsString('id="btn-gerar-descricao-novamente" hidden', $html);
        $this->assertStringContainsString('/gerar-titulo-descricao?regenerar=1', $html);
        $this->assertStringContainsString("'Gerando descrição...'", $html);
        $this->assertStringContainsString('AsapEntorno.aposPesquisaBemSucedida', $html);

        // O corretor não precisa mais apagar a descrição.
        $this->assertStringNotContainsString('limpe a descrição', $html);
    }

    // ==================================================================
    // Regeneração
    // ==================================================================

    public function test_regeneracao_mantem_a_descricao_atual_ate_a_nova_ficar_pronta(): void
    {
        Queue::fake();
        $imovel = $this->staging();

        $resposta = $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        // Enquanto a nova é gerada, a anterior continua salva e devolvida.
        $this->assertSame(ImovelStaging::DESCRICAO_PENDENTE, $resposta->json('descricao_geracao_status'));
        $this->assertSame(self::DESCRICAO_ANTIGA, $resposta->json('descricao_gerada'));
        $this->assertSame(self::TITULO_ANTIGO, $resposta->json('titulo_site'));

        Queue::assertPushed(GerarDescricaoImovelJob::class, fn ($job) => $job->imovelStagingId === $imovel->id
            && $job->regenerar
            && $job->hashDescricaoBase === GerarDescricaoImovelJob::hashDescricao(self::DESCRICAO_ANTIGA));

        // Clique duplo não despacha uma segunda geração.
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();
        Queue::assertPushed(GerarDescricaoImovelJob::class, 1);
    }

    public function test_regeneracao_atualiza_titulo_e_descricao_pelo_fluxo_real(): void
    {
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados) {
            $enviados[] = $request->data();

            return Http::response($this->respostaIa($this->descricaoNova()), 200);
        });
        $imovel = $this->staging();

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $status = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->assertOk()->json();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $status['descricao_geracao_status'], (string) $status['descricao_geracao_erro']);
        $this->assertSame($this->descricaoNova(), $status['descricao_gerada']);
        $this->assertSame(app(GeracaoTituloDescricaoService::class)->gerarTitulo($imovel->fresh()), $status['titulo_site']);
        $this->assertNotSame(self::TITULO_ANTIGO, $status['titulo_site']);

        // Mesmo fluxo da geração normal, com os fatos consolidados atuais.
        // Texto válido na 1ª chamada é salvo: nenhuma revisão é paga.
        $this->assertCount(1, $enviados);
        $this->assertSame('gerar_descricao_imovel', $enviados[0]['tools'][0]['name']);
        $this->assertStringContainsString('"abertura_obrigatoria"', $enviados[0]['messages'][0]['content']);
    }

    public function test_regeneracao_usa_os_dados_de_entorno_atualizados(): void
    {
        $this->fakeGoogle();
        $imovel = $this->staging();
        $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao?forcar=1")->assertOk();

        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados) {
            $enviados[] = $request->data();

            return Http::response($this->respostaIa($this->descricaoNova()), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $contexto = json_decode($enviados[0]['messages'][0]['content'], true);
        $this->assertSame('Shopping Metrô Tatuapé', $contexto['entorno']['shoppings'][0]['nome']);
        $this->assertContains('SHOPPINGS PRÓXIMOS', $contexto['secoes_entorno_permitidas']);
    }

    public static function falhas(): array
    {
        return [
            'IA sobrecarregada (529)' => [529, null],
            'IA indisponível (500)' => [500, null],
            'resposta sem descrição aproveitável' => [200, '   '],
        ];
    }

    #[DataProvider('falhas')]
    public function test_falha_na_regeneracao_preserva_o_texto_anterior_e_informa_o_motivo(int $status, ?string $texto): void
    {
        Http::fake(fn () => $status === 200
            ? Http::response($this->respostaIa($texto), 200)
            : Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], $status));
        $imovel = $this->staging();

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $resultado = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json();
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $resultado['descricao_geracao_status']);
        $this->assertNotEmpty($resultado['descricao_geracao_erro']);
        $this->assertSame(self::DESCRICAO_ANTIGA, $resultado['descricao_gerada']);
        $this->assertSame(self::TITULO_ANTIGO, $resultado['titulo_site']);

        // Nova tentativa disponível: o mesmo pedido despacha outra geração.
        Queue::fake();
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();
        Queue::assertPushed(GerarDescricaoImovelJob::class, 1);
    }

    public function test_edicao_salva_durante_a_regeneracao_prevalece(): void
    {
        $imovel = $this->staging();
        Http::fake(function () use ($imovel) {
            $imovel->fresh()->update(['descricao_gerada' => 'Texto editado pelo corretor durante a geração.']);

            return Http::response($this->respostaIa($this->descricaoNova()), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $fresh = $imovel->fresh();
        $this->assertSame('Texto editado pelo corretor durante a geração.', $fresh->descricao_gerada);
        $this->assertSame(self::TITULO_ANTIGO, $fresh->titulo_site);
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $fresh->descricao_geracao_status);
        $this->assertSame(GerarDescricaoImovelJob::ERRO_EDITADA_DURANTE_REGENERACAO, $fresh->descricao_geracao_erro);
    }

    public function test_regeneracao_nao_altera_demais_campos_fotos_e_capa(): void
    {
        Http::fake(fn () => Http::response($this->respostaIa($this->descricaoNova()), 200));
        $imovel = $this->staging([
            'diferenciais' => ['piscina', 'cozinha_americana'],
            'observacoes_visuais' => ['Sala com boa iluminação natural.'],
            'fotos_analisadas_em' => now()->subHour(),
        ]);
        $fotos = collect(range(1, 3))->map(fn (int $i) => ImovelStagingFoto::create([
            'imovel_staging_id' => $imovel->id,
            'caminho' => "imoveis/{$imovel->id}/foto{$i}.jpg",
            'ordem' => $i,
        ]));
        $imovel->update(['foto_capa_id' => $fotos[1]->id, 'foto_capa_sugerida_id' => $fotos[0]->id, 'foto_capa_motivo' => 'Sala ampla']);

        $ignorar = ['titulo_site', 'descricao_gerada', 'descricao_geracao_status', 'descricao_geracao_erro', 'descricao_geracao_iniciada_em', 'descricao_gerada_em', 'updated_at'];
        $antes = collect($imovel->fresh()->getAttributes())->except($ignorar)->all();
        $fotosAntes = ImovelStagingFoto::orderBy('id')->get()->map->getAttributes()->all();

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $depois = $imovel->fresh();
        $this->assertSame($this->descricaoNova(), $depois->descricao_gerada);
        $this->assertSame($antes, collect($depois->getAttributes())->except($ignorar)->all());
        $this->assertSame($fotosAntes, ImovelStagingFoto::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($fotos[1]->id, $depois->foto_capa_id);
        $this->assertSame('Piscina, academia e churrasqueira no condomínio. Proprietário só aceita fiador.', $depois->observacoes_corretor);
    }

    // ==================================================================
    // Concluir com descrição vazia
    // ==================================================================

    public function test_descricao_vazia_ou_em_branco_nao_pode_ser_concluida(): void
    {
        Http::fake();
        $imovel = $this->staging(['cep' => '03307-000', 'fotos_analisadas_em' => now()]);
        foreach (range(1, 25) as $i) {
            ImovelStagingFoto::create(['imovel_staging_id' => $imovel->id, 'caminho' => "imoveis/{$imovel->id}/f{$i}.jpg", 'ordem' => $i]);
            $this->gravarFotoDeEntrega("imoveis/{$imovel->id}/f{$i}.jpg");
        }

        foreach ([null, '', "   \n  "] as $vazia) {
            $imovel->forceFill(['descricao_gerada' => $vazia])->save();

            $this->postJson("/api/imoveis-staging/{$imovel->id}/finalizar")
                ->assertStatus(422)
                ->assertJsonFragment(['message' => 'Título e descrição do anúncio são obrigatórios para concluir o cadastro.']);
            $this->assertSame('rascunho', $imovel->fresh()->status_propagacao);
        }

        Http::assertNothingSent();

        // A tela também barra antes de chamar o backend.
        $html = $this->get('/asap')->assertOk()->getContent();
        $this->assertStringContainsString('AsapRascunho.podeConcluir(', $html);
    }

    // ==================================================================
    // GOOGLE_MAPS_API_KEY nunca em log nem em mensagem
    // ==================================================================

    public function test_chave_do_google_nunca_aparece_em_logs_nem_em_mensagens_de_erro(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
            $logs[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $chave = self::CHAVE_GOOGLE;
        $imovel = $this->staging();

        // Um único fake (Http::fake acumula callbacks): o cenário muda a
        // cada pedido de pesquisa.
        $cenario = 'conexao';
        Http::fake(function (Request $request) use ($chave, &$cenario) {
            $geocode = str_contains($request->url(), 'geocode');

            return match (true) {
                // 1) Falha de conexão na Geocoding: a URL (com ?key=) vai na mensagem.
                $cenario === 'conexao' => throw new ConnectionException("cURL error 28: Operation timed out for {$request->url()}"),
                // 2) Geocoding OK; cada categoria da Nearby Search falha com a chave ecoada.
                $cenario === 'nearby' && $geocode => Http::response(['status' => 'OK', 'results' => [['geometry' => ['location' => ['lat' => -23.54, 'lng' => -46.57]], 'formatted_address' => 'Rua Tuiuti, 100']]], 200),
                $cenario === 'nearby' => throw new ConnectionException("Falha para X-Goog-Api-Key: {$chave}"),
                // 3) Status inesperado da Geocoding com a chave no corpo.
                default => Http::response(['status' => 'REQUEST_DENIED', 'error_message' => "Chave {$chave} inválida"], 200),
            };
        });

        $r1 = $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao?forcar=1")->assertStatus(500);
        $cenario = 'nearby';
        $r2 = $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao?forcar=1")->assertOk();
        $cenario = 'negado';
        $r3 = $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao?forcar=1")->assertStatus(500);

        // Prova de que a chave estava mesmo nos textos de origem.
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'key='.$chave));

        $this->assertNotEmpty($logs);
        foreach ([...$logs, $r1->getContent(), $r2->getContent(), $r3->getContent()] as $texto) {
            $this->assertStringNotContainsString($chave, $texto);
            $this->assertStringNotContainsString(rawurlencode($chave), $texto);
        }
        $this->assertStringContainsString(ChaveGoogleMaps::MASCARA, implode("\n", $logs));
    }

    public function test_sanitizador_oculta_chave_configurada_e_qualquer_chave_em_url(): void
    {
        $this->assertSame('https://x/geocode/json?address=a&key='.ChaveGoogleMaps::MASCARA, ChaveGoogleMaps::ocultar('https://x/geocode/json?address=a&key='.self::CHAVE_GOOGLE));
        $this->assertSame('url?key='.ChaveGoogleMaps::MASCARA.' fim', ChaveGoogleMaps::ocultar('url?key=OutraChaveQualquer fim'));
        $this->assertStringNotContainsString(self::CHAVE_GOOGLE, ChaveGoogleMaps::ocultar(['body' => 'a '.self::CHAVE_GOOGLE]));
        $this->assertSame('Texto sem segredo.', ChaveGoogleMaps::ocultar('Texto sem segredo.'));
    }
}
