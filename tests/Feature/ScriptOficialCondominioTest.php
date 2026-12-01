<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\RelevanciaCondominio\ConsultaCondominio;
use App\Services\RelevanciaCondominio\RelevanciaCondominioService;
use App\Services\RelevanciaCondominio\ResultadoProvedor;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\TestCase;

/**
 * Unificação editorial: o SCRIPT OFICIAL é a única fonte editorial (enviado
 * integralmente à IA, verificado por hash), separado da segurança factual.
 * Campo Edifício/Condomínio (nome_edificio) com análise INTERNA de
 * relevância: o anúncio só ganha o nome na abertura quando a relevância
 * está comprovada — nunca métricas, fontes ou superlativos.
 */
class ScriptOficialCondominioTest extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    private const NOME = 'Residencial Jardim Aurora';

    private const ABERTURA = 'Apartamento de 82 m² para locação no Tatuapé, semimobiliado, com 1 vaga e 2 dormitórios, sendo 1 suíte. O condomínio tem piscina e churrasqueira.';

    private const ABERTURA_COM_NOME = 'Apartamento de 82 m² para locação no Residencial Jardim Aurora, no Tatuapé, semimobiliado, com 1 vaga e 2 dormitórios, sendo 1 suíte. O condomínio tem piscina e churrasqueira.';

    protected function setUp(): void
    {
        parent::setUp();

        // Assunto destes testes não é o tamanho (ver FaixaTamanhoDescricaoTest).
        $this->isolarFaixaDeTamanho();

        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    private function imovel(array $sobrescrever = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'logradouro' => 'Rua Itapura',
            'numero' => '1000',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'metragem' => 82,
            'quartos' => 2,
            'suites' => 1,
            'vagas' => 1,
            'em_condominio' => true,
            'condicao_mobilia' => 'semimobiliado',
            'nome_edificio' => self::NOME,
            'observacoes_corretor' => 'Semimobiliado. Piscina e churrasqueira no condomínio.',
        ], $sobrescrever));
    }

    private function descricao(string $abertura = self::ABERTURA, array $trocas = []): string
    {
        return strtr($abertura."\n\nO IMÓVEL\nO apartamento é semimobiliado, com 2 dormitórios, sendo 1 suíte, sala e cozinha. Dispõe de 1 vaga.\n\n"
            ."CONDOMÍNIO\nPiscina e churrasqueira.\n\nACEITA PET\nMediante consulta ao proprietário.\n\nAgende uma visita e conheça o imóvel.", $trocas);
    }

    private function marcarRelevancia(ImovelStaging $imovel, string $status): ImovelStaging
    {
        $imovel->forceFill([
            'condominio_relevancia_status' => $status,
            'condominio_relevancia_chave' => $imovel->chaveRelevanciaCondominio(),
            'condominio_relevancia_justificativa' => 'Identidade confirmada; 2 fontes independentes; 180 avaliações públicas.',
            'condominio_relevancia_metricas' => ['avaliacoes' => 180, 'nota_media' => 4.7],
            'condominio_relevancia_fontes' => [['url' => 'https://maps.google.com/?cid=1', 'dominio' => 'maps.google.com']],
            'condominio_relevancia_verificado_em' => now(),
        ])->save();

        return $imovel->fresh();
    }

    /** @return string[] */
    private function codigos(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao), 'codigo');
    }

    /** @return string[] */
    private function bloqueantes(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao)), 'codigo');
    }

    private function respostaDescricao(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'name' => 'gerar_descricao_imovel', 'input' => ['descricao' => $descricao]]], 'stop_reason' => 'tool_use'];
    }

    private function ehBuscaWeb(Request $request): bool
    {
        return str_contains($request->url(), 'anthropic') && str_contains(json_encode($request->data()['tools'] ?? []), 'web_search');
    }

    private function respostaPlaces(array $lugares): array
    {
        return ['places' => $lugares];
    }

    private function lugar(string $nome, string $endereco, ?int $avaliacoes = 180, ?float $nota = 4.7): array
    {
        return array_filter([
            'displayName' => ['text' => $nome],
            'formattedAddress' => $endereco,
            'userRatingCount' => $avaliacoes,
            'rating' => $nota,
            'googleMapsUri' => 'https://maps.google.com/?cid='.crc32($nome.$endereco),
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidencias
     * @param  string[]  $urlsDaBusca
     */
    private function respostaBuscaWeb(array $evidencias, array $urlsDaBusca): array
    {
        return [
            'stop_reason' => 'tool_use',
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['query' => self::NOME]],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => array_map(
                    fn (string $url) => ['type' => 'web_search_result', 'url' => $url, 'title' => 'Página'],
                    $urlsDaBusca
                )],
                ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'registrar_evidencias', 'input' => [
                    'identidade_confirmada' => true,
                    'evidencias' => $evidencias,
                ]],
            ],
        ];
    }

    private function ligarProvedores(): void
    {
        config([
            'services.google_maps.key' => 'chave-teste',
            'services.anthropic.key' => 'chave-teste',
            'condominio_relevancia.provedores.google_places.habilitado' => true,
            'condominio_relevancia.provedores.anthropic_web_search.habilitado' => true,
        ]);
    }

    // ==================================================================
    // 1. Script oficial: uso integral e hash
    // ==================================================================

    /**
     * Hash fixado do script oficial. Muda SOMENTE com alteração deliberada
     * aprovada (última: §5 estrutura flexível e §9 faixa de 1.800 a 2.500
     * caracteres, alvo ~2.100, recomendada 1.950–2.300, bloqueios enxutos).
     */
    private const SHA256_SCRIPT_OFICIAL = 'f9919a701d2b65a0b7d43210407ec9db2607a4b306e5aec9c929bd4b959c58a2';

    public function test_script_oficial_so_muda_por_alteracao_deliberada(): void
    {
        $script = resource_path('prompts/script_oficial_descricao.md');

        $this->assertSame(self::SHA256_SCRIPT_OFICIAL, hash_file('sha256', $script));
        $this->assertStringContainsString(
            'A descrição final deve ter obrigatoriamente entre 1.800 e 2.500 caracteres, contando espaços e títulos das seções.',
            file_get_contents($script)
        );
        $this->assertStringNotContainsString('Não estabelecer quantidade mínima arbitrária de caracteres', file_get_contents($script));
    }

    public function test_texto_enviado_a_ia_contem_o_script_oficial_integral_igual_por_hash(): void
    {
        $imovel = $this->imovel();
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDescricao($this->descricao()), 200)]);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $canonico = resource_path('prompts/script_oficial_descricao.md');
        $this->assertFileExists($canonico);
        Http::assertSent(function (Request $request) use ($canonico) {
            $system = $request->data()['system'] ?? null;

            return is_array($system)
                && hash('sha256', $system[0]['text']) === hash_file('sha256', $canonico)
                && $system[0]['text'] === file_get_contents($canonico)
                && str_starts_with($system[0]['text'], 'SCRIPT OFICIAL — DESCRIÇÃO DE IMÓVEIS')
                && str_contains($system[0]['text'], '13. Regras finais de publicação')
                && str_contains($system[1]['text'], 'ADAPTADOR TÉCNICO DO ASAP');
        });
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
    }

    public function test_parametros_compartilhados_sao_os_do_script_e_alimentam_o_validador(): void
    {
        $parametros = ConsolidacaoFatosImovelService::parametrosScript();
        $script = file_get_contents(resource_path('prompts/script_oficial_descricao.md'));

        foreach ($parametros['rotulos_em_ordem'] as $rotulo) {
            $this->assertStringContainsString($rotulo, $script);
        }
        $this->assertStringContainsString('“'.$parametros['texto_aceita_pet'].'”', $script);
        $this->assertStringContainsString('área inferior a '.$parametros['area_minima_metragem_na_descricao_m2'].' m²', $script);
        $this->assertSame($parametros['rotulos_em_ordem'], ValidadorDescricaoService::rotulosEmOrdem());
        $this->assertSame($parametros['texto_aceita_pet'], ValidadorDescricaoService::textoAceitaPet());

        // Faixa de tamanho: script §9 = parâmetros = validador.
        $faixa = $parametros['descricao_caracteres'];
        $milhar = fn (int $n) => number_format($n, 0, ',', '.');
        $this->assertStringContainsString('entre '.$milhar($faixa['minimo']).' e '.$milhar($faixa['maximo']).' caracteres', $script);
        $this->assertStringContainsString('cerca de '.$milhar($faixa['alvo']).' caracteres', $script);
        $this->assertStringContainsString($milhar($faixa['recomendado_minimo']).' a '.$milhar($faixa['recomendado_maximo']), $script);
        $this->assertSame([
            'minimo' => $faixa['minimo'], 'maximo' => $faixa['maximo'], 'alvo' => $faixa['alvo'],
            'recomendado_minimo' => $faixa['recomendado_minimo'], 'recomendado_maximo' => $faixa['recomendado_maximo'],
        ], ValidadorDescricaoService::faixaTamanho());
    }

    // ==================================================================
    // 2. Campo Edifício/Condomínio
    // ==================================================================

    public function test_campo_edificio_condominio_e_salvo_devolvido_e_reaberto(): void
    {
        $imovel = $this->imovel(['nome_edificio' => null]);

        $this->putJson("/api/imoveis-staging/{$imovel->id}", [
            'corretor_id' => $imovel->corretor_id,
            'tipo_imovel' => 'apartamento',
            'nome_edificio' => '  Residencial   Jardim Aurora ',
            'condominio' => 850,
        ])->assertOk()->assertJsonPath('nome_edificio', self::NOME);

        $reaberto = $this->getJson("/api/imoveis-staging/{$imovel->id}")->assertOk()->json();
        $this->assertSame(self::NOME, $reaberto['nome_edificio']);
        // Separado do valor da taxa de condomínio.
        $this->assertEquals(850, $reaberto['condominio']);
        $this->assertSame(ImovelStaging::RELEVANCIA_PENDENTE, $reaberto['condominio_relevancia_status']);

        $html = $this->get('/asap')->assertOk()->getContent();
        $this->assertStringContainsString('<label for="nome_edificio">Edifício/Condomínio</label>', $html);
        $this->assertStringContainsString('maxlength="120"', $html);
        $this->assertMatchesRegularExpression('/nome_edificio:\s*valorTexto\(\'nome_edificio\'\)/', $html);
        $this->assertMatchesRegularExpression("/definirValor\('nome_edificio', dados\.nome_edificio\)/", $html);
    }

    public static function nomesInvalidos(): array
    {
        return [
            'curto demais' => ['A'],
            'longo demais' => [str_repeat('Residencial ', 12)],
            'valor da taxa' => ['850,00'],
            'valor em reais' => ['R$ 850'],
            'link' => ['https://exemplo.com'],
            'e-mail' => ['contato@exemplo.com'],
        ];
    }

    #[DataProvider('nomesInvalidos')]
    public function test_campo_edificio_condominio_valida_tamanho_e_conteudo(string $nome): void
    {
        $imovel = $this->imovel(['nome_edificio' => null]);

        $this->putJson("/api/imoveis-staging/{$imovel->id}", [
            'corretor_id' => $imovel->corretor_id,
            'tipo_imovel' => 'apartamento',
            'nome_edificio' => $nome,
        ])->assertStatus(422)->assertJsonValidationErrors('nome_edificio');

        $this->assertNull($imovel->fresh()->nome_edificio);
    }

    public function test_registros_antigos_continuam_sem_nome_presumido(): void
    {
        $antigo = $this->imovel(['nome_edificio' => null, 'observacoes_corretor' => 'Condomínio Solar das Flores, piscina e churrasqueira.']);

        $this->assertTrue(Schema::hasColumns('imovel_stagings', ['condominio_relevancia_status', 'condominio_relevancia_fontes', 'condominio_relevancia_verificado_em']));
        $this->assertNull($antigo->fresh()->nome_edificio);
        $this->assertNull($antigo->fresh()->condominio_relevancia_status);
        $this->assertNull($antigo->statusRelevanciaCondominio());

        // A geração não deduz nome a partir do texto nem das fotos.
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDescricao($this->descricao()), 200)]);
        $this->postJson("/api/imoveis-staging/{$antigo->id}/gerar-titulo-descricao")->assertOk();
        $this->assertNull($antigo->fresh()->nome_edificio);
        $this->assertNull($antigo->fresh()->condominio_relevancia_status);
        Http::assertSent(fn (Request $r) => json_decode($r->data()['messages'][0]['content'], true)['condominio'] === ['nome' => null, 'nome_na_abertura' => false]);
    }

    public function test_campo_e_preservado_em_regeneracoes_e_enviado_a_geracao(): void
    {
        // Com relevância confirmada o nome vai à geração (sem ela, é omitido).
        $imovel = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);
        $contextos = [];
        Http::fake(function (Request $request) use (&$contextos) {
            $contextos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaDescricao($this->descricao(self::ABERTURA_COM_NOME)), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $imovel->fresh()->update(['descricao_gerada' => null, 'descricao_geracao_status' => null]);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Duas gerações; texto válido não precisa de revisão.
        $this->assertCount(2, $contextos);
        foreach ($contextos as $contexto) {
            $this->assertSame(self::NOME, $contexto['condominio']['nome']);
        }
        $this->assertSame(self::NOME, $imovel->fresh()->nome_edificio);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
    }

    public function test_nome_do_condominio_nunca_entra_no_titulo(): void
    {
        $servico = app(GeracaoTituloDescricaoService::class);
        $relevante = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);

        $titulo = $servico->gerarTitulo($relevante);
        $this->assertSame('Apartamento 82 m², 2 quartos, 1 vaga, locação no Tatuapé', $titulo);
        $this->assertStringNotContainsString('Aurora', $titulo);
    }

    public static function preposicoes(): array
    {
        return [
            ['Tatuapé', 'no'], ['Vila Mariana', 'na'], ['Mooca', 'na'], ['Jardim Anália Franco', 'no'],
            ['Moema', 'em'], ['Pinheiros', 'em'], ['Jardins', 'nos'], ['Centro', 'no'],
        ];
    }

    #[DataProvider('preposicoes')]
    public function test_titulo_usa_a_preposicao_correta_antes_do_bairro(string $bairro, string $preposicao): void
    {
        $this->assertSame($preposicao, GeracaoTituloDescricaoService::preposicaoBairro($bairro));
    }

    public function test_titulo_sem_vagas_nao_cita_vaga(): void
    {
        $titulo = app(GeracaoTituloDescricaoService::class)->gerarTitulo($this->imovel(['vagas' => 0]));
        $this->assertSame('Apartamento 82 m², 2 quartos, locação no Tatuapé', $titulo);
    }

    // ==================================================================
    // 3. Análise de relevância (interna)
    // ==================================================================

    public function test_sem_provedor_disponivel_fica_nao_verificado_e_nunca_nao_relevante(): void
    {
        config(['services.google_maps.key' => null, 'services.anthropic.key' => 'chave-teste']);
        $imovel = $this->imovel();
        Http::fake();

        $status = app(RelevanciaCondominioService::class)->verificar($imovel);

        $this->assertSame(ImovelStaging::RELEVANCIA_NAO_VERIFICADO, $status);
        $this->assertNotSame(ImovelStaging::RELEVANCIA_NAO_RELEVANTE, $status);
        $this->assertStringContainsString('nenhum provedor', $imovel->fresh()->condominio_relevancia_justificativa);
        $this->assertNotNull($imovel->fresh()->condominio_relevancia_verificado_em);
        Http::assertNothingSent();
    }

    public function test_falha_da_pesquisa_fica_nao_verificado(): void
    {
        $this->ligarProvedores();
        Http::fake(['*' => Http::response(['error' => ['message' => 'falha']], 500)]);

        $this->assertSame(ImovelStaging::RELEVANCIA_NAO_VERIFICADO, app(RelevanciaCondominioService::class)->verificar($this->imovel()));
    }

    public function test_desambiguacao_pelo_endereco(): void
    {
        $consulta = ConsultaCondominio::doImovel($this->imovel());

        $this->assertSame('Residencial Jardim Aurora, Rua Itapura, 1000 - Tatuapé - São Paulo - SP', $consulta->textoDeBusca());
        $this->assertTrue($consulta->enderecoConfere('R. Itapura, 1000 - Tatuapé, São Paulo - SP, 03310-000, Brasil'));
        $this->assertFalse($consulta->enderecoConfere('R. Itapura, 250 - Tatuapé, São Paulo - SP'), 'outro número');
        $this->assertFalse($consulta->enderecoConfere('Av. Paulista, 1000 - Bela Vista, São Paulo - SP'), 'outra rua');
        $this->assertFalse($consulta->enderecoConfere(null));

        // Homônimo em outro endereço: nunca vira evidência.
        $this->ligarProvedores();
        config(['condominio_relevancia.provedores.anthropic_web_search.habilitado' => false]);
        Http::fake(['places.googleapis.com/*' => Http::response($this->respostaPlaces([
            $this->lugar(self::NOME, 'Rua das Flores, 50 - Moema, São Paulo - SP', 2000, 4.9),
        ]), 200)]);

        $imovel = $this->imovel();
        $this->assertSame(ImovelStaging::RELEVANCIA_NAO_VERIFICADO, app(RelevanciaCondominioService::class)->verificar($imovel));
        $this->assertStringContainsString('Identidade não confirmada', $imovel->fresh()->condominio_relevancia_justificativa);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'places.googleapis.com')
            && str_contains($r->data()['textQuery'], 'Rua Itapura, 1000')
            && str_contains($r->data()['textQuery'], 'Tatuapé')
            && str_contains($r->data()['textQuery'], 'São Paulo'));
    }

    public function test_relevante_com_identidade_duas_fontes_independentes_e_sinal_significativo(): void
    {
        $this->ligarProvedores();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'places.googleapis.com')) {
                return Http::response($this->respostaPlaces([
                    $this->lugar(self::NOME, 'R. Itapura, 1000 - Tatuapé, São Paulo - SP, 03310-000, Brasil', 180, 4.7),
                ]), 200);
            }

            return Http::response($this->respostaBuscaWeb([
                ['url' => 'https://www.guiatatuape.com.br/residencial-jardim-aurora', 'tipo' => 'guia_ou_diretorio', 'descricao' => 'Ficha do edifício', 'endereco_confere' => true],
                ['url' => 'https://www.zapimoveis.com.br/imovel/123', 'tipo' => 'portal_imobiliario', 'descricao' => 'Anúncio', 'endereco_confere' => true],
                ['url' => 'https://inventada.com.br/nao-veio-da-busca', 'tipo' => 'noticia', 'descricao' => 'Inventada', 'endereco_confere' => true],
            ], ['https://www.guiatatuape.com.br/residencial-jardim-aurora', 'https://www.zapimoveis.com.br/imovel/123']), 200);
        });

        $imovel = $this->imovel();
        $status = app(RelevanciaCondominioService::class)->verificar($imovel);
        $imovel->refresh();

        $this->assertSame(ImovelStaging::RELEVANCIA_RELEVANTE, $status);
        $this->assertSame(2, $imovel->condominio_relevancia_metricas['fontes_independentes']);
        $this->assertSame(180, $imovel->condominio_relevancia_metricas['avaliacoes']);
        $this->assertSame(4.7, $imovel->condominio_relevancia_metricas['nota_media']);
        $this->assertSame(1, $imovel->condominio_relevancia_metricas['portais_ignorados']);
        $this->assertSame(1, $imovel->condominio_relevancia_metricas['evidencias_descartadas'], 'URL que não veio da busca é descartada');
        $this->assertNull($imovel->condominio_relevancia_metricas['volume_buscas']);
        $this->assertNotEmpty($imovel->condominio_relevancia_justificativa);
        $this->assertNotNull($imovel->condominio_relevancia_verificado_em);
        $this->assertContains('maps.google.com', array_column($imovel->condominio_relevancia_fontes, 'dominio'));
        $this->assertNotContains('inventada.com.br', array_column($imovel->condominio_relevancia_fontes, 'dominio'));
    }

    public function test_anuncios_em_portais_nao_bastam_para_relevancia(): void
    {
        $decisao = app(RelevanciaCondominioService::class)->decidir([
            new ResultadoProvedor('teste', true, [
                $this->evidencia('https://www.zapimoveis.com.br/a', 'portal_imobiliario'),
                $this->evidencia('https://www.vivareal.com.br/b', 'outro'),
                $this->evidencia('https://www.imovelweb.com.br/c', 'outro'),
                $this->evidencia('https://quintoandar.com.br/d', 'outro'),
                $this->evidencia('https://www.guiatatuape.com.br/e', 'guia_ou_diretorio'),
            ]),
        ]);

        $this->assertSame(ImovelStaging::RELEVANCIA_NAO_RELEVANTE, $decisao['status']);
        $this->assertSame(1, $decisao['metricas']['fontes_independentes']);
        $this->assertSame(4, $decisao['metricas']['portais_ignorados']);
    }

    public function test_duas_fontes_sem_sinal_significativo_nao_e_relevante_e_criterios_sao_configuraveis(): void
    {
        $evidencias = [
            new ResultadoProvedor('teste', true, [
                $this->evidencia('https://maps.google.com/?cid=1', 'avaliacoes', 12, 4.0),
                $this->evidencia('https://www.guiatatuape.com.br/e', 'guia_ou_diretorio'),
            ]),
        ];

        $this->assertSame(ImovelStaging::RELEVANCIA_NAO_RELEVANTE, app(RelevanciaCondominioService::class)->decidir($evidencias)['status']);

        config(['condominio_relevancia.min_avaliacoes' => 10]);
        $this->assertSame(ImovelStaging::RELEVANCIA_RELEVANTE, app(RelevanciaCondominioService::class)->decidir($evidencias)['status']);
    }

    public function test_resultado_definitivo_e_reaproveitado_e_mudanca_de_nome_ou_endereco_volta_a_pendente(): void
    {
        $imovel = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);
        $this->ligarProvedores();
        Http::fake();

        $this->assertSame(ImovelStaging::RELEVANCIA_RELEVANTE, app(RelevanciaCondominioService::class)->atualizarSeNecessario($imovel));
        Http::assertNothingSent();

        $imovel->update(['numero' => '1200']);
        $this->assertSame(ImovelStaging::RELEVANCIA_PENDENTE, $imovel->fresh()->condominio_relevancia_status);
        $this->assertNull($imovel->fresh()->condominio_relevancia_metricas);
    }

    public function test_pesquisa_de_relevancia_nao_acrescenta_caracteristicas_ao_imovel(): void
    {
        $imovel = $this->imovel();
        $antes = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        $this->ligarProvedores();
        config(['condominio_relevancia.provedores.google_places.habilitado' => false]);
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaBuscaWeb([
            ['url' => 'https://www.guiatatuape.com.br/x', 'tipo' => 'guia_ou_diretorio', 'descricao' => 'Condomínio com academia, quadra de tênis, sauna e piscina aquecida', 'endereco_confere' => true],
        ], ['https://www.guiatatuape.com.br/x']), 200)]);
        app(RelevanciaCondominioService::class)->verificar($imovel);

        $depois = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());
        foreach (['diferenciais', 'diferenciais_outros', 'lazer_condominio', 'permissoes', 'observacoes_corretor', 'observacoes_fotograficas_auxiliares'] as $chave) {
            $this->assertSame($antes[$chave], $depois[$chave], $chave);
        }
        $this->assertDoesNotMatchRegularExpression('/sauna|t[eê]nis|aquecida/iu', json_encode($depois, JSON_UNESCAPED_UNICODE));
    }

    // ==================================================================
    // 4. Uso do nome na descrição
    // ==================================================================

    public function test_condominio_relevante_aparece_naturalmente_na_abertura(): void
    {
        $imovel = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);

        $this->assertSame([], $this->codigos($imovel, $this->descricao(self::ABERTURA_COM_NOME)));
        // Sem o nome na abertura: só aviso.
        $this->assertContains('abertura_sem_condominio', $this->codigos($imovel, $this->descricao()));
        $this->assertSame([], $this->bloqueantes($imovel, $this->descricao()));

        $contextos = [];
        Http::fake(function (Request $request) use (&$contextos) {
            $contextos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaDescricao($this->descricao(self::ABERTURA_COM_NOME)), 200);
        });
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame(['nome' => self::NOME, 'nome_na_abertura' => true], $contextos[0]['condominio']);
        $salva = (string) $imovel->fresh()->descricao_gerada;
        $this->assertStringContainsString(self::NOME, app(ValidadorDescricaoService::class)->estruturar($salva)['abertura']);
        // Nada da análise interna chega ao anúncio nem à IA.
        $this->assertDoesNotMatchRegularExpression('/avalia|nota|fonte|pesquisa|busca|180/iu', $salva);
        $this->assertStringNotContainsString('180 avaliações', json_encode($contextos, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('maps.google.com', json_encode($contextos, JSON_UNESCAPED_UNICODE));
    }

    public function test_condominio_nao_relevante_ou_nao_verificado_citado_gera_so_aviso(): void
    {
        foreach ([ImovelStaging::RELEVANCIA_NAO_RELEVANTE, ImovelStaging::RELEVANCIA_NAO_VERIFICADO] as $status) {
            $imovel = $this->marcarRelevancia($this->imovel(), $status);

            // O nome existe no cadastro: citá-lo não é inventar, é aviso.
            $naSecao = $this->descricao(self::ABERTURA, ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nO Residencial Jardim Aurora tem piscina e churrasqueira."]);
            foreach ([$this->descricao(self::ABERTURA_COM_NOME), $naSecao] as $texto) {
                $this->assertContains('condominio_sem_relevancia', $this->codigos($imovel, $texto), $status);
                $this->assertSame([], $this->bloqueantes($imovel, $texto), $status);
            }
            $this->assertSame([], $this->codigos($imovel, $this->descricao()), $status);
        }
    }

    public function test_nome_de_condominio_inexistente_no_cadastro_bloqueia(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nO Condomínio Solar das Flores tem piscina e churrasqueira."]);

        $this->assertContains('condominio_inexistente', $this->bloqueantes($imovel, $texto));
    }

    public static function textosComAnaliseOuSuperlativo(): array
    {
        return [
            'avaliações' => ['O condomínio tem piscina e churrasqueira.', 'O condomínio, com 180 avaliações, tem piscina e churrasqueira.', 'pesquisa_no_texto'],
            'nota' => ['O condomínio tem piscina e churrasqueira.', 'O condomínio tem nota 4,7, piscina e churrasqueira.', 'pesquisa_no_texto'],
            'segundo pesquisas' => ['O condomínio tem piscina e churrasqueira.', 'Segundo pesquisas, o condomínio tem piscina e churrasqueira.', 'pesquisa_no_texto'],
            'renomado' => ['O condomínio tem piscina e churrasqueira.', 'O renomado condomínio tem piscina e churrasqueira.', 'superioridade'],
            'icônico' => ['O condomínio tem piscina e churrasqueira.', 'O condomínio icônico tem piscina e churrasqueira.', 'superioridade'],
            'prestigiado' => ['O condomínio tem piscina e churrasqueira.', 'O prestigiado condomínio tem piscina e churrasqueira.', 'superioridade'],
            'exclusivo' => ['O condomínio tem piscina e churrasqueira.', 'O condomínio exclusivo tem piscina e churrasqueira.', 'superioridade'],
            'mais procurados' => ['O condomínio tem piscina e churrasqueira.', 'Um dos mais procurados do bairro, o condomínio tem piscina e churrasqueira.', 'superioridade'],
        ];
    }

    #[DataProvider('textosComAnaliseOuSuperlativo')]
    public function test_analise_de_relevancia_e_superlativos_geram_so_aviso(string $de, string $para, string $codigo): void
    {
        $imovel = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);
        $texto = $this->descricao(self::ABERTURA_COM_NOME, [$de => $para]);

        $this->assertNotSame($this->descricao(self::ABERTURA_COM_NOME), $texto);
        $this->assertContains($codigo, $this->codigos($imovel, $texto));
        $this->assertSame([], $this->bloqueantes($imovel, $texto));
    }

    // ==================================================================
    // 5. Segurança factual e restrições editoriais do ASAP
    // ==================================================================

    /** Linguagem comercial ("amplo", "luxo", "alto padrão") nunca bloqueia. */
    public function test_linguagem_comercial_nao_bloqueia(): void
    {
        $imovel = $this->imovel();
        foreach (['amplo' => 'Apartamento amplo de 82 m²', 'luxo' => 'Apartamento de luxo de 82 m²', 'alto padrão' => 'Apartamento de alto padrão de 82 m²'] as $termo => $troca) {
            $this->assertSame([], $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, ['Apartamento de 82 m²' => $troca])), $termo);
        }
    }

    public function test_piso_sem_nenhuma_fonte_bloqueia_e_esquadria_ou_porta_nao(): void
    {
        $imovel = $this->imovel();
        // Material do piso que nenhuma fonte informa: estrutura inventada.
        $this->assertContains('comodidade_sem_fonte', $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, ['sala e cozinha' => 'sala e cozinha com piso laminado'])));
        foreach (['sala com esquadrias de alumínio e cozinha', 'sala com porta de vidro e cozinha'] as $troca) {
            $this->assertSame([], $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, ['sala e cozinha' => $troca])), $troca);
        }

        $comCorretor = $this->imovel(['observacoes_corretor' => 'Semimobiliado. Piscina e churrasqueira no condomínio. Piso laminado novo em todo o apartamento.']);
        $this->assertSame([], $this->bloqueantes($comCorretor, $this->descricao(self::ABERTURA, ['sala e cozinha' => 'sala e cozinha com piso laminado novo'])));
    }

    public function test_semimobiliado_continua_preservado(): void
    {
        $imovel = $this->imovel();
        $this->assertSame([], $this->codigos($imovel, $this->descricao()));
        $this->assertContains('contradicao_mobiliado', $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, ['O apartamento é semimobiliado' => 'O apartamento é mobiliado'])));
    }

    public function test_lazer_completo_exige_os_tres_itens_do_condominio(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, ['O condomínio tem piscina e churrasqueira.' => 'O condomínio oferece lazer completo.']);
        $this->assertContains('lazer_completo_sem_base', $this->bloqueantes($imovel, $texto));

        $completo = $this->imovel(['observacoes_corretor' => 'Semimobiliado. Piscina, academia e churrasqueira no condomínio.']);
        $this->assertNotContains('lazer_completo_sem_base', $this->codigos($completo, $texto));
    }

    // ==================================================================
    // 5b. Regressão da geração real do staging 21 (13/11/2026)
    // ==================================================================

    /** Dados reais do 21 que levaram à "churrasqueira privativa na varanda". */
    private function imovelComChurrasqueiraSoNasFotos(array $sobrescrever = []): ImovelStaging
    {
        return $this->imovel(array_merge([
            'observacoes_corretor' => 'Semi mobiliado (armários planejados e guarda-roupas). Área de serviço. Piscina adulto e piscina infantil. Salão de festas. Portaria 24hs.',
            'diferenciais_outros_fotos' => ['churrasqueira na varanda', 'sacada/varanda com vista para prédios da cidade'],
            'observacoes_visuais' => [
                'churrasqueira embutida com coifa preta na varanda',
                'apresenta superexposição em parte da parede direita, dificultando a visualização',
                'parede do banheiro com textura cimento queimado aparente',
                'Parede em cimento queimado na divisória entre cozinha e corredor',
            ],
        ], $sobrescrever));
    }

    public function test_churrasqueira_vista_so_nas_fotos_nunca_vira_item_da_unidade(): void
    {
        $imovel = $this->imovelComChurrasqueiraSoNasFotos();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        $this->assertContains('churrasqueira', $fatos['lazer_condominio']['privativos']);
        $this->assertSame([], $fatos['lazer_condominio']['privativos_corretor']);
        $this->assertDoesNotMatchRegularExpression('/churrasqueira/iu', json_encode($fatos['diferenciais_outros'], JSON_UNESCAPED_UNICODE));
        $this->assertTrue(collect($fatos['omitir'])->contains(fn ($o) => str_starts_with($o, 'churrasqueira da unidade')));

        // Texto REAL gerado: bloqueado (crítico).
        $real = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga.', "\n\nACEITA PET" => "\n\nDIFERENCIAIS\nO apartamento se destaca pela churrasqueira privativa na varanda — um diferencial relevante para quem valoriza lazer no próprio espaço.\n\nACEITA PET"]);
        $violacoes = app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $real);
        $this->assertContains('lazer_da_unidade_sem_fonte', array_column(array_filter($violacoes, fn ($v) => $v['critica']), 'codigo'));

        // À IA não chega a churrasqueira como item da unidade.
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDescricao($this->descricao(self::ABERTURA, ['O condomínio tem piscina e churrasqueira.' => 'O condomínio tem piscina.', "CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina."])), 200)]);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        Http::assertSent(function (Request $request) {
            $contexto = json_decode($request->data()['messages'][0]['content'], true);

            return $contexto['lazer_condominio']['privativos'] === []
                && ! collect($contexto['fatos_autorizados'])->contains(fn (array $f) => $f['escopo'] === 'imovel' && str_contains($f['fato'], 'churrasqueira'));
        });
    }

    public function test_churrasqueira_da_unidade_informada_pelo_corretor_pode_ser_citada(): void
    {
        $imovel = $this->imovelComChurrasqueiraSoNasFotos([
            'observacoes_corretor' => 'Semimobiliado. Piscina no condomínio. Varanda com churrasqueira privativa.',
        ]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());
        $this->assertContains('churrasqueira', $fatos['lazer_condominio']['privativos_corretor']);

        $texto = $this->descricao(self::ABERTURA, [
            'O condomínio tem piscina e churrasqueira.' => 'A varanda tem churrasqueira privativa e o condomínio tem piscina.',
            "CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina.",
        ]);
        $this->assertNotContains('lazer_da_unidade_sem_fonte', $this->codigos($imovel, $texto));
    }

    public function test_churrasqueira_do_condominio_confirmada_continua_permitida_na_abertura(): void
    {
        $imovel = $this->imovel();
        $this->assertNotContains('lazer_da_unidade_sem_fonte', $this->codigos($imovel, $this->descricao(self::ABERTURA, ['O condomínio tem piscina e churrasqueira.' => 'Há piscina e churrasqueira para os moradores.'])));
        $this->assertContains('lazer_da_unidade_sem_fonte', $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, ['O condomínio tem piscina e churrasqueira.' => 'A varanda tem churrasqueira.'])));
    }

    public function test_metragem_repetida_e_aviso_e_generalizacao_sem_fonte_e_bloqueada(): void
    {
        $imovel = $this->imovel();

        $repetida = $this->descricao(self::ABERTURA, ['O apartamento é semimobiliado, com' => 'Com 82 m², o apartamento é semimobiliado, com']);
        $this->assertContains('metragem_repetida', $this->codigos($imovel, $repetida));
        $this->assertNotContains('metragem_repetida', $this->bloqueantes($imovel, $repetida));

        // Benefício derivado de fato verdadeiro: nunca bloqueia.
        foreach (['ambientes bem distribuídos' => 'bem distribuídos', 'ótima localização' => 'ótima localização', 'região privilegiada' => 'privilegiada', 'é bem localizado' => 'bem localizado'] as $frase => $rotulo) {
            $texto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => "Dispõe de 1 vaga e {$frase}."]);
            $this->assertSame([], $this->bloqueantes($imovel, $texto), $rotulo);
        }
    }

    public function test_ruido_tecnico_das_fotos_nao_chega_a_ia(): void
    {
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($this->imovelComChurrasqueiraSoNasFotos()->fresh());
        $auxiliares = json_encode($fatos['observacoes_fotograficas_auxiliares'], JSON_UNESCAPED_UNICODE);

        $this->assertDoesNotMatchRegularExpression('/superexposi|dificultando|cimento queimado|textura|parede/iu', $auxiliares);
    }

    public function test_churrasqueira_so_das_fotos_nao_conta_para_lazer_completo(): void
    {
        $imovel = $this->imovelComChurrasqueiraSoNasFotos(['observacoes_corretor' => 'Semimobiliado. Piscina e academia no condomínio.']);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        $this->assertArrayNotHasKey('churrasqueira', $fatos['lazer_condominio']['confirmados']);
        $this->assertFalse($fatos['permissoes']['mencionar_lazer_completo']);
        $texto = $this->descricao(self::ABERTURA, ['O condomínio tem piscina e churrasqueira.' => 'O condomínio oferece lazer completo.', "CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina e academia."]);
        $this->assertContains('lazer_completo_sem_base', $this->bloqueantes($imovel, $texto));
    }

    // ==================================================================
    // 5c. Instrução corretiva cumulativa e mensagem de repetição
    // ==================================================================

    public function test_erro_objetivo_e_salvo_em_uma_unica_chamada_e_vai_para_a_revisao_do_corretor(): void
    {
        $imovel = $this->imovel();
        $comErro = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 2 vagas.']);
        $chamadas = 0;
        Http::fake(function () use (&$chamadas, $comErro) {
            $chamadas++;

            return Http::response($this->respostaDescricao($comErro), 200);
        });
        Log::spy();

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame(1, $chamadas);
        $this->assertSame($comErro, $imovel->fresh()->descricao_gerada);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        // Registro interno dos pontos, sem descartar nada.
        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $contexto = []) => in_array('A quantidade de vagas está diferente do cadastro.', $contexto['pontos'] ?? [], true) || in_array('quantidade de vagas no texto (2) diverge do cadastro (1)', $contexto['pontos'] ?? [], true));
    }

    public function test_repeticao_excessiva_gera_so_aviso_com_o_conceito(): void
    {
        $imovel = $this->imovel(['diferenciais' => ['armario_embutido']]);
        // Moderada (mesma seção, 3 frases): nada.
        $moderada = $this->descricao(self::ABERTURA, ['sala e cozinha. Dispõe de 1 vaga.' => 'sala e cozinha. A cozinha tem armários. Os dormitórios têm armários. A sala tem armários. Dispõe de 1 vaga.']);
        $this->assertNotContains('redundancia', $this->codigos($imovel, $moderada));
        $this->assertSame([], $this->bloqueantes($imovel, $moderada));

        // Excessiva (quatro partes do texto): aviso com o conceito.
        $excessiva = $this->descricao(self::ABERTURA.' Os armários embutidos ajudam na organização.', [
            'sala e cozinha. Dispõe de 1 vaga.' => 'sala, cozinha e armários embutidos. Dispõe de 1 vaga.',
            "CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina e churrasqueira, com armários no vestiário.\n\nDIFERENCIAIS\nArmários embutidos em todos os dormitórios.",
            'Agende uma visita e conheça o imóvel.' => 'Agende uma visita e conheça os armários embutidos.',
        ]);
        $violacao = collect(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $excessiva))->firstWhere('codigo', 'redundancia');
        $this->assertNotNull($violacao);
        $this->assertFalse($violacao['bloqueante']);
        $this->assertStringContainsString('"armários"', $violacao['mensagem']);
        $this->assertSame([], $this->bloqueantes($imovel, $excessiva));
    }

    // ==================================================================
    // 5d. Metragem única, vaga sem número e detalhes pouco comerciais
    // ==================================================================

    public function test_adaptador_diz_que_a_area_aparece_uma_unica_vez(): void
    {
        $adaptador = (string) preg_replace('/\s+/u', ' ', file_get_contents(resource_path('prompts/geracao_titulo_descricao.md')));
        $this->assertStringContainsString('a área pode aparecer uma vez no texto', $adaptador);

        // A repetição continua apontada (como aviso editorial).
        $repetida = $this->descricao(self::ABERTURA, ['O apartamento é semimobiliado, com' => 'Com 82 m², o apartamento é semimobiliado, com']);
        $this->assertContains('metragem_repetida', $this->codigos($this->imovel(), $repetida));
    }

    public function test_uma_vaga_sem_numero_na_abertura_e_aceita(): void
    {
        $imovel = $this->imovel();
        foreach (['com vaga coberta', 'e vaga de garagem', 'com uma vaga'] as $forma) {
            $texto = $this->descricao(strtr(self::ABERTURA, ['com 1 vaga e 2 dormitórios' => "com 2 dormitórios, sendo 1 suíte, {$forma}", ', sendo 1 suíte. O' => '. O']));
            $this->assertNotContains('abertura_incompleta', $this->codigos($imovel, $texto), $forma);
        }
    }

    public function test_vagas_sem_numero_com_duas_vagas_bloqueia_e_sem_vaga_contradiz_o_cadastro(): void
    {
        // Com 2 vagas, a abertura sem o número é só aviso.
        $imovel = $this->imovel(['vagas' => 2]);
        $semNumero = $this->descricao(strtr(self::ABERTURA, ['com 1 vaga e 2 dormitórios' => 'com vaga coberta e 2 dormitórios']), ['Dispõe de 1 vaga.' => 'Dispõe de 2 vagas.']);
        $this->assertContains('abertura_incompleta', $this->codigos($imovel, $semNumero));
        $this->assertSame([], $this->bloqueantes($imovel, $semNumero));

        // "sem vaga" com 1 vaga cadastrada: contradição com o cadastro (bloqueia).
        $semVaga = $this->descricao(strtr(self::ABERTURA, ['com 1 vaga e 2 dormitórios' => 'sem vaga e 2 dormitórios']), ['Dispõe de 1 vaga.' => 'Boa iluminação.']);
        $this->assertContains('contradicao_vaga', $this->bloqueantes($this->imovel(), $semVaga));
    }

    public function test_detalhe_pouco_comercial_das_fotos_nao_chega_a_ia_mas_o_comercial_sim(): void
    {
        $imovel = $this->imovelComChurrasqueiraSoNasFotos([
            'observacoes_visuais' => [
                'área de serviço com tanque, armário aéreo e ponto de gás, bem iluminada',
                'quarto com persiana de rolo e múltiplas tomadas',
                'boa iluminação natural no quarto com janela voltada para a cidade',
            ],
            'diferenciais_outros_fotos' => ['tanque de lavar roupa', 'sacada/varanda com vista para prédios da cidade'],
        ]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());
        $enviado = json_encode([$fatos['observacoes_fotograficas_auxiliares'], $fatos['diferenciais_outros']], JSON_UNESCAPED_UNICODE);

        $this->assertDoesNotMatchRegularExpression('/tanque|ponto de g[aá]s|tomadas|persiana/iu', $enviado);
        $this->assertMatchesRegularExpression('/vista/iu', $enviado, 'característica comercial visível continua disponível');
    }

    public function test_detalhe_pouco_comercial_no_texto_nao_bloqueia(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'A cozinha tem tanque e ponto de gás. Dispõe de 1 vaga.']);

        $this->assertSame([], $this->bloqueantes($imovel, $texto));
    }

    // ==================================================================
    // 5e. Academia sem fonte, ACEITA PET, pronto para morar, nome
    // ==================================================================

    /** Staging 21 real: academia só na nota interna "ATENÇÃO" do corretor. */
    private const NOTA_INTERNA_ACADEMIA = "Semimobiliado. Piscina e churrasqueira no condomínio. ATENÇÃO: 'academia', 'piscina infantil' e 'brinquedoteca' não mapeados na lista fechada de diferenciais do Prontos — verificar dropdown 'Outros' antes de publicar.";

    public function test_academia_so_em_nota_interna_nao_e_fonte_e_bloqueia(): void
    {
        $imovel = $this->imovel(['observacoes_corretor' => self::NOTA_INTERNA_ACADEMIA]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        $this->assertNotContains('academia', $fatos['lazer_condominio']['com_fonte']);
        $this->assertContains('academia no condomínio: não confirmada — não mencione', $fatos['omitir']);

        // Texto real da tentativa 2 da 5ª regeneração.
        $texto = $this->descricao(self::ABERTURA, ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nO condomínio oferece portaria 24 horas, piscina adulto e infantil, academia, brinquedoteca, salão de festas e espaço gourmet."]);
        $criticas = array_column(array_filter(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto), fn ($v) => $v['critica']), 'codigo');
        $this->assertContains('lazer_condominio_sem_confirmacao', $criticas);

        // Academia inventada (sem nenhuma menção) também é bloqueada.
        $this->assertContains('lazer_condominio_sem_confirmacao', $this->bloqueantes($this->imovel(), $texto));
    }

    public function test_academia_vista_nas_fotos_ou_informada_continua_permitida(): void
    {
        $texto = $this->descricao(self::ABERTURA, ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina, churrasqueira e academia."]);

        $informada = $this->imovel(['observacoes_corretor' => 'Semimobiliado. Piscina, churrasqueira e academia no condomínio.']);
        $this->assertNotContains('lazer_condominio_sem_confirmacao', $this->codigos($informada, $texto));

        $nasFotos = $this->imovel(['diferenciais_fotos' => ['academia']]);
        $this->assertNotContains('lazer_condominio_sem_confirmacao', $this->codigos($nasFotos, $texto));
    }

    public function test_aceita_pet_e_obrigatoria_em_locacao_residencial(): void
    {
        $adaptador = (string) preg_replace('/\s+/u', ' ', file_get_contents(resource_path('prompts/geracao_titulo_descricao.md')));
        $this->assertStringContainsString('ACEITA PET (locação residencial, com o texto "Mediante consulta ao proprietário.")', $adaptador);

        // Seção recomendada: a ausência é aviso, nunca bloqueio.
        $semPet = $this->descricao(self::ABERTURA, ["\n\nACEITA PET\nMediante consulta ao proprietário." => '']);
        $this->assertContains('secao_ausente', $this->codigos($this->imovel(), $semPet));
        $this->assertSame([], $this->bloqueantes($this->imovel(), $semPet));
        $this->assertNotContains('secao_ausente', $this->codigos($this->imovel(), $this->descricao()));
    }

    public function test_nome_relevante_na_abertura_e_opcional_nas_secoes(): void
    {
        $imovel = $this->marcarRelevancia($this->imovel(), ImovelStaging::RELEVANCIA_RELEVANTE);

        // Na abertura: recomendado (ausência é aviso).
        $this->assertSame([], $this->codigos($imovel, $this->descricao(self::ABERTURA_COM_NOME)));
        $this->assertContains('abertura_sem_condominio', $this->codigos($imovel, $this->descricao()));
        $this->assertSame([], $this->bloqueantes($imovel, $this->descricao()));
        // Nas seções: permitido, nunca exigido.
        $tambemNaSecao = $this->descricao(self::ABERTURA_COM_NOME, ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nO Residencial Jardim Aurora tem piscina e churrasqueira."]);
        $this->assertSame([], $this->bloqueantes($imovel, $tambemNaSecao));
        $this->assertSame([], $this->bloqueantes($imovel, $this->descricao(self::ABERTURA_COM_NOME)));
    }

    public function test_nome_nao_relevante_ou_nao_verificado_nao_chega_a_ia_e_e_omitido(): void
    {
        foreach ([ImovelStaging::RELEVANCIA_NAO_RELEVANTE, ImovelStaging::RELEVANCIA_NAO_VERIFICADO] as $status) {
            $imovel = $this->marcarRelevancia($this->imovel(), $status);
            $contextos = [];
            Http::fake(function (Request $request) use (&$contextos) {
                $contextos[] = json_decode($request->data()['messages'][0]['content'], true);

                return Http::response($this->respostaDescricao($this->descricao()), 200);
            });
            $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

            $this->assertSame(['nome' => null, 'nome_na_abertura' => false], $contextos[0]['condominio'], $status);
            $this->assertStringNotContainsString(self::NOME, json_encode($contextos[0], JSON_UNESCAPED_UNICODE), $status);
            $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status, $status);
        }
    }

    // ==================================================================
    // 5f. Banheiro além da suíte só com confirmação
    // ==================================================================

    public function test_banheiro_adicional_ou_social_sem_confirmacao_e_bloqueado(): void
    {
        $adaptador = (string) preg_replace('/\s+/u', ' ', file_get_contents(resource_path('prompts/geracao_titulo_descricao.md')));
        $this->assertStringContainsString('não acrescente "banheiro social" ou equivalente', $adaptador);

        // Cadastro do staging 21: 1 banheiro e 1 suíte.
        $imovel = $this->imovel(['banheiros' => 1, 'suites' => 1]);
        // Frase real da descrição aprovada na 7ª regeneração.
        $real = $this->descricao(self::ABERTURA, ['O apartamento é semimobiliado, com 2 dormitórios, sendo 1 suíte, sala' => 'O apartamento é semimobiliado, com 2 dormitórios, sendo 1 suíte, e banheiro adicional, sala']);
        foreach ([$real,
            $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga e banheiro social.']),
            $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga e de um segundo banheiro.']),
            $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga e 2 banheiros.']),
        ] as $texto) {
            $critica = collect(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto))->firstWhere('codigo', 'banheiro_sem_confirmacao');
            $this->assertNotNull($critica, $texto);
            $this->assertTrue($critica['bloqueante'] && $critica['critica']);
        }

        // Sem presumir banheiro: aceito.
        $this->assertNotContains('banheiro_sem_confirmacao', $this->codigos($imovel, $this->descricao()));
    }

    public function test_banheiro_social_confirmado_pelo_cadastro_ou_pelo_corretor_e_permitido(): void
    {
        $texto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga e banheiro social.']);

        $this->assertNotContains('banheiro_sem_confirmacao', $this->codigos($this->imovel(['banheiros' => 2, 'suites' => 1]), $texto));
        $doCorretor = $this->imovel(['banheiros' => null, 'observacoes_corretor' => 'Semimobiliado. Piscina e churrasqueira no condomínio. Banheiro social reformado.']);
        $this->assertNotContains('banheiro_sem_confirmacao', $this->codigos($doCorretor, $texto));
    }

    public function test_boa_distribuicao_de_ambientes_nao_gera_aviso_nem_bloqueio(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga e oferece boa distribuição de ambientes.']);

        $this->assertSame($this->codigos($imovel, $this->descricao()), $this->codigos($imovel, $texto));
    }

    // ==================================================================
    // 6. Qualidade estrutural do script oficial
    // ==================================================================

    public static function secoesAusentes(): array
    {
        return [
            'sem ACEITA PET em locação' => ["\n\nACEITA PET\nMediante consulta ao proprietário.", '', 'secao_ausente'],
            'sem chamada final' => ["\n\nAgende uma visita e conheça o imóvel.", '', 'cta_ausente'],
            'sem O IMÓVEL' => ["O IMÓVEL\n", '', 'secao_ausente'],
            'sem CONDOMÍNIO em condomínio' => ["\n\nCONDOMÍNIO\nPiscina e churrasqueira.", '', 'secao_ausente'],
        ];
    }

    /** Seção opcional ou recomendada ausente: aviso, nunca bloqueio. */
    #[DataProvider('secoesAusentes')]
    public function test_secao_ausente_gera_so_aviso(string $de, string $para, string $codigo): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, [$de => $para]);

        $this->assertNotSame($this->descricao(), $texto);
        $this->assertContains($codigo, $this->codigos($imovel, $texto));
        $this->assertSame([], $this->bloqueantes($imovel, $texto));
    }

    /** Estilo e formato: só aviso editorial, nunca bloqueio. */
    public static function avisosEditoriais(): array
    {
        return [
            'ano de construção no texto' => ['Dispõe de 1 vaga.', 'Dispõe de 1 vaga. Prédio construído em 1998.', 'ano_construcao_no_texto'],
            'quartos no corpo' => ['com 2 dormitórios, sendo 1 suíte, sala', 'com 2 quartos, sendo 1 suíte, sala', 'quarto'],
            'seção fora de ordem' => ["ACEITA PET\nMediante consulta ao proprietário.", "ACEITA PET\nMediante consulta ao proprietário.\n\nDIFERENCIAIS\nFechadura eletrônica.", 'ordem_rotulos'],
            'indisponibilidade' => ['Dispõe de 1 vaga.', 'Dispõe de 1 vaga. Informações de entorno indisponíveis.', 'indisponibilidade'],
        ];
    }

    #[DataProvider('avisosEditoriais')]
    public function test_estilo_e_formato_geram_so_aviso(string $de, string $para, string $codigo): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(self::ABERTURA, [$de => $para]);

        $this->assertNotSame($this->descricao(), $texto);
        $this->assertContains($codigo, $this->codigos($imovel, $texto));
        $this->assertNotContains($codigo, $this->bloqueantes($imovel, $texto));
    }

    public function test_quarto_no_corpo_e_aviso_e_adaptador_orienta_dormitorio(): void
    {
        $adaptador = file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'));
        $this->assertStringContainsString('prefira "dormitório" a "quarto"', $adaptador);

        // Textos reais rejeitados na 6ª regeneração ("instalado no quarto",
        // "Um dos quartos dispõe de ar-condicionado").
        $imovel = $this->imovel();
        foreach (['O ar-condicionado já está instalado no quarto.', 'Um dos quartos dispõe de ar-condicionado.'] as $frase) {
            $texto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => "Dispõe de 1 vaga. {$frase}"]);
            $aviso = collect(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto))->firstWhere('codigo', 'quarto');
            $this->assertNotNull($aviso, $frase);
            $this->assertFalse($aviso['bloqueante'], $frase);
            $this->assertSame('editorial', $aviso['camada'], $frase);
        }

        // Publicado mesmo com o aviso, sem segunda chamada.
        $chamadas = 0;
        $comQuarto = $this->descricao(self::ABERTURA, ['Dispõe de 1 vaga.' => 'Dispõe de 1 vaga. Um dos quartos é a suíte.']);
        Http::fake(function () use (&$chamadas, $comQuarto) {
            $chamadas++;

            return Http::response($this->respostaDescricao($comQuarto), 200);
        });
        $this->assertSame([], $this->bloqueantes($imovel, $comQuarto));
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertSame(1, $chamadas);
        $this->assertSame($comQuarto, $imovel->fresh()->descricao_gerada);
    }

    public function test_abertura_sem_todos_os_atributos_nao_bloqueia(): void
    {
        $imovel = $this->imovel(['diferenciais_outros' => ['sacada com vista para a cidade']]);
        foreach ([
            'Apartamento semimobiliado de 82 m² para locação no Tatuapé, com 2 dormitórios, sendo 1 suíte, e 1 vaga. Conta com sacada com vista para a cidade.',
            'Apartamento semi-mobiliado de 82 m² para locação no Tatuapé, com 2 dormitórios, sendo 1 suíte, e 1 vaga, com sacada com vista para a cidade.',
            'Apartamento de 82 m² para locação no Tatuapé, com 2 dormitórios, sendo 1 suíte, e 1 vaga. Conta com sacada com vista para a cidade.',
        ] as $abertura) {
            $this->assertSame([], $this->bloqueantes($imovel, $this->descricao($abertura)), $abertura);
        }
    }

    /** Só bloqueios objetivos: contradição, comodidade, localização. */
    public function test_bloqueios_restantes_sao_factuais(): void
    {
        $imovel = $this->imovel();
        $casos = [
            'contradicao_vaga' => ['Dispõe de 1 vaga.' => 'Não possui vaga.'],
            'lazer_condominio_sem_confirmacao' => ["CONDOMÍNIO\nPiscina e churrasqueira." => "CONDOMÍNIO\nPiscina, churrasqueira e academia."],
            'garantia_pet' => ['Mediante consulta ao proprietário.' => 'O imóvel aceita pets.'],
        ];
        foreach ($casos as $codigo => $trocas) {
            $this->assertContains($codigo, $this->bloqueantes($imovel, $this->descricao(self::ABERTURA, $trocas)), $codigo);
        }
    }

    private function evidencia(string $url, string $tipo, ?int $avaliacoes = null, ?float $nota = null): array
    {
        return [
            'url' => $url, 'dominio' => ResultadoProvedor::dominioDe($url), 'tipo' => $tipo, 'descricao' => '',
            'endereco_confere' => true, 'avaliacoes' => $avaliacoes, 'nota' => $nota, 'volume_buscas' => null,
        ];
    }
}
