<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\TestCase;

/**
 * Regressões do contrato editorial da descrição (revisão pós-staging 18):
 * sem exigência de 3.000 caracteres, abertura de 220–400 (ideal 280–400) sem metragem
 * abaixo de 60 m², consolidação de fatos com controle de contradições,
 * redundância por conceito, entorno só com dado real e CTA curto.
 */
class ContratoEditorialDescricaoTest extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    private const ABERTURA_18 = 'Apartamento para locação no Tatuapé, com 1 dormitório em suíte, cozinha americana integrada à sala e sacada com vista urbana. '
        .'A unidade conta com armários planejados e boa iluminação natural. O condomínio oferece piscina no rooftop, academia e churrasqueira, '
        .'reunindo opções de lazer e praticidade em um mesmo endereço.';

    private const IMOVEL_18 = "O IMÓVEL\nA planta tem sala e cozinha americana no mesmo ambiente, dormitório em suíte com armários e sacada voltada para a cidade. "
        .'O imóvel não possui vaga de garagem.';

    private const CONDOMINIO_18 = "CONDOMÍNIO\nPiscina no rooftop, academia, churrasqueira e lavanderia estão entre as áreas comuns.";

    private const CTA = 'Agende uma visita e conheça o imóvel.';

    protected function setUp(): void
    {
        parent::setUp();

        // Assunto destes testes não é o tamanho (ver FaixaTamanhoDescricaoTest).
        $this->isolarFaixaDeTamanho();

        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    /**
     * Reprodução dos dados do staging 18: 36 m², 1 dormitório em suíte,
     * 1 banheiro, sem vaga, análise de fotos com lavabo, laminado E
     * vinílico, decoração e marca de aparelho, e as cinco categorias de
     * entorno sem nenhum dado.
     */
    private function staging18(array $sobrescrever = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'metragem' => 36,
            'quartos' => 1,
            'suites' => 1,
            'banheiros' => 1,
            'vagas' => 0,
            'em_condominio' => true,
            'estado_conservacao' => 'usado',
            'nome_edificio' => 'Residencial Jardim Aurora',
            'diferenciais' => ['cozinha_americana'],
            'diferenciais_fotos' => ['lavabo', 'piscina', 'churrasqueira', 'armario_embutido'],
            'diferenciais_outros_fotos' => ['sacada com vista urbana', 'fechadura eletrônica'],
            'observacoes_visuais' => [
                'piso laminado na sala',
                'piso vinílico no dormitório',
                'paredes em tom cinza claro',
                'academia com esteiras Technogym',
                'sala ampla e bem iluminada',
                'cozinha integrada à sala',
            ],
            'localizacao' => [
                'lat' => -23.54, 'lng' => -46.57,
                'shoppings' => [],
                'comercios' => ['padarias' => 0, 'farmacias' => 0, 'mercados' => 0, 'academias' => 0],
                'lazer' => [],
                'educacao' => [],
                'metro' => null,
                'vias_acesso' => [],
                'formatted_address' => 'Tatuapé, São Paulo',
            ],
        ], $sobrescrever));
    }

    private function descricao18(array $trocas = []): string
    {
        $texto = self::ABERTURA_18."\n\n".self::IMOVEL_18."\n\n".self::CONDOMINIO_18."\n\nACEITA PET\nMediante consulta ao proprietário.\n\n".self::CTA;

        return strtr($texto, $trocas);
    }

    /**
     * @return string[]
     */
    private function codigos(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao), 'codigo');
    }

    /** @return string[] */
    private function bloqueantes(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao)), 'codigo');
    }

    private function respostaIa(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]]];
    }

    // ------------------------------------------------------------------
    // Tamanho
    // ------------------------------------------------------------------

    public function test_descricao_curta_e_correta_do_staging_18_e_aprovada(): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao18();

        $this->assertLessThan(1000, mb_strlen($texto));
        $this->assertSame([], $this->codigos($imovel, $texto));
    }

    /**
     * Script oficial §4: abaixo de 60 m² a metragem aparece SOMENTE no
     * título — nem na abertura nem em O IMÓVEL.
     */
    public function test_staging_18_com_36_m2_nao_menciona_a_metragem_em_nenhuma_parte_da_descricao(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);
        $this->assertFalse($fatos['imovel']['metragem_na_descricao']);

        $naAbertura = $this->descricao18(['Apartamento para locação no Tatuapé, com' => 'Apartamento de 36 m² para locação no Tatuapé, com']);
        $this->assertContains('metragem_texto', $this->codigos($imovel, $naAbertura));

        $noImovel = $this->descricao18(['A planta tem sala' => 'São 36 m² de área útil, com sala']);
        $this->assertContains('metragem_texto', $this->codigos($imovel, $noImovel));
    }

    public function test_imovel_com_60_m2_ou_mais_pode_mencionar_a_metragem_na_introducao(): void
    {
        $imovel = $this->staging18(['metragem' => 60]);
        $texto = $this->descricao18([
            'Apartamento para locação no Tatuapé, com' => 'Apartamento de 60 m² para locação no Tatuapé, com',
            'reunindo opções de lazer e praticidade em um mesmo endereço.' => 'reunindo lazer e praticidade em um mesmo endereço.',
            'São 36 m² de área útil, com sala' => 'A planta tem sala',
        ]);

        $this->assertNotContains('metragem_texto', $this->codigos($imovel, $texto));
        $this->assertSame([], $this->codigos($imovel, $texto));
    }

    public function test_texto_com_entorno_confirmado_cumpre_o_roteiro(): void
    {
        $imovel = $this->staging18([
            'localizacao' => [
                'vias_acesso' => ['Avenida Salim Farah Maluf', 'Rua Tuiuti'],
                'metro' => ['nome' => 'Estação Tatuapé', 'distancia_km' => 0.8],
                'shoppings' => [['nome' => 'Shopping Metrô Tatuapé', 'distancia_km' => 0.9], ['nome' => 'Shopping Boulevard Tatuapé', 'distancia_km' => 1.1]],
                'comercios' => ['padarias' => 12, 'farmacias' => 9, 'mercados' => 6, 'academias' => 4],
                'lazer' => [['nome' => 'Parque Piqueri', 'distancia_km' => 1.4]],
                'educacao' => [['nome' => 'Colégio Agostiniano São José', 'distancia_km' => 0.7]],
            ],
        ]);

        $texto = self::ABERTURA_18."\n\n".self::IMOVEL_18."\n\n".self::CONDOMINIO_18
            ."\n\nACEITA PET\nMediante consulta ao proprietário."
            ."\n\nVIAS DE ACESSO\nA Avenida Salim Farah Maluf e a Rua Tuiuti ligam o endereço às principais regiões da zona leste. A Estação Tatuapé fica a cerca de 800 metros."
            ."\n\nSHOPPINGS PRÓXIMOS\nShopping Metrô Tatuapé, a 0,9 km, e Shopping Boulevard Tatuapé, a 1,1 km."
            ."\n\nCOMÉRCIOS PRÓXIMOS\nNum raio de 3 km há 12 padarias, 9 farmácias, 6 mercados e 4 academias."
            ."\n\nOPÇÕES DE LAZER\nO Parque Piqueri, a 1,4 km, oferece pista de caminhada e áreas verdes."
            ."\n\nCOLÉGIOS E UNIVERSIDADES\nO Colégio Agostiniano São José está a 0,7 km."
            ."\n\n".self::CTA;

        // Assunto: seções de entorno com dado confirmado (o tamanho é
        // coberto em FaixaTamanhoDescricaoTest).
        $this->assertSame([], $this->codigos($imovel, $texto));
    }

    /**
     * Script §9: texto válido, mas abaixo de 1.800 caracteres, é SALVO na
     * única chamada; o tamanho vira ponto de revisão que impede concluir.
     */
    public function test_texto_valido_mas_curto_e_salvo_e_o_tamanho_impede_concluir(): void
    {
        $this->usarFaixaDeTamanhoReal();
        $imovel = $this->staging18();
        $texto = $this->descricao18();
        $chamadas = 0;

        Http::fake(function () use (&$chamadas, $texto) {
            $chamadas++;

            return Http::response($this->respostaIa($texto), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $fresh = $imovel->fresh();
        $this->assertLessThan(1800, mb_strlen($texto));
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertSame($texto, $fresh->descricao_gerada);
        $this->assertSame(1, $chamadas, 'uma única chamada; nunca outra para "alongar"');
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('A descrição ficou abaixo de 1.800 caracteres.', $revisao['pontos']);
        $this->assertTrue($revisao['impede_concluir']);
    }

    public function test_nenhuma_exigencia_de_3000_caracteres_permanece(): void
    {
        $prompt = file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'));
        $this->assertDoesNotMatchRegularExpression('/3\.?000/', $prompt);

        foreach ([
            app_path('Services/GeracaoTituloDescricaoService.php'),
            app_path('Services/ValidadorDescricaoService.php'),
            app_path('Services/ValidadorQualidadeAnuncioService.php'),
        ] as $arquivo) {
            $this->assertDoesNotMatchRegularExpression('/(MINIMO|META)[A-Z_]*\s*=\s*3000/', file_get_contents($arquivo), $arquivo);
        }

        // Script oficial §9 (alteração deliberada): a única faixa é a da
        // descrição inteira, 1.800 a 2.500 (alvo ~2.100); a abertura não tem.
        $this->assertSame(['minimo' => 1800, 'maximo' => 2500, 'alvo' => 2100, 'recomendado_minimo' => 1950, 'recomendado_maximo' => 2300], ValidadorDescricaoService::faixaTamanho());
        $this->assertFalse(defined(ValidadorDescricaoService::class.'::TAMANHO_MINIMO_ABERTURA'));
    }

    public function test_descricao_curta_e_correta_e_rejeitada_somente_pela_faixa_de_tamanho(): void
    {
        $this->usarFaixaDeTamanhoReal();
        $imovel = $this->staging18();
        $curtaCompleta = $this->descricao18();
        $this->assertLessThan(800, mb_strlen($curtaCompleta));
        $this->assertSame([ValidadorDescricaoService::CODIGO_TAMANHO], $this->codigos($imovel, $curtaCompleta));

        // Sem abertura: estrutura é só aviso; quem bloqueia é o tamanho.
        $semAbertura = array_column(ValidadorDescricaoService::bloqueantes(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), "O IMÓVEL\nApartamento com sala e cozinha.\n\nAgende uma visita.")), 'codigo');
        $this->assertSame([ValidadorDescricaoService::CODIGO_TAMANHO], $semAbertura);
    }

    public function test_descricao_artificialmente_inflada_e_rejeitada(): void
    {
        $imovel = $this->staging18();
        $repetida = $this->descricao18([
            'O imóvel não possui vaga de garagem.' => 'O imóvel não possui vaga de garagem. A localização é ótima para o dia a dia. A localização é ótima para o dia a dia.',
        ]);
        // Frase repetida: aviso, nunca bloqueio.
        $this->assertContains('frase_repetida', $this->codigos($imovel, $repetida));
        $this->assertSame([], $this->bloqueantes($imovel, $repetida));

        // Frases todas diferentes, mas o texto passa do máximo da faixa.
        $this->usarFaixaDeTamanhoReal();
        $longa = str_replace(
            "CONDOMÍNIO\n",
            "CONDOMÍNIO\n".implode(' ', array_map(fn ($i) => "Frase distinta {$i} de enchimento sem conteúdo novo.", range(1, 60))).' ',
            $this->descricao18()
        );
        $this->assertGreaterThan(2500, mb_strlen($longa));
        $this->assertContains(ValidadorDescricaoService::CODIGO_TAMANHO, $this->codigos($imovel, $longa));
    }

    // ------------------------------------------------------------------
    // Contradições
    // ------------------------------------------------------------------

    public function test_laminado_mais_vinilico_gera_pendencia_e_nao_aparece_contraditoriamente(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);

        $this->assertContains('piso', array_column($fatos['contradicoes'], 'codigo'));
        $this->assertFalse($fatos['permissoes']['mencionar_material_piso']);
        foreach ($fatos['observacoes_fotograficas_auxiliares'] as $obs) {
            $this->assertDoesNotMatchRegularExpression('/laminad|vin[ií]lic/iu', $obs);
        }

        $ambos = $this->descricao18(['voltada para a cidade.' => 'voltada para a cidade. Os ambientes têm piso laminado na sala e vinílico no dormitório.']);
        $this->assertContains('contradicao_piso', $this->codigos($imovel, $ambos));

        $um = $this->descricao18(['voltada para a cidade.' => 'voltada para a cidade. Os ambientes têm piso laminado.']);
        $this->assertContains('contradicao_piso', $this->codigos($imovel, $um));

        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertTrue(collect($relatorio['alertas'])->contains(fn ($a) => str_contains($a['mensagem'], 'laminado e também como vinílico')));
    }

    public function test_suite_mais_lavabo_sem_banheiros_compativeis_nao_e_publicada(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_lavabo']);
        $this->assertNotContains('lavabo', array_column($fatos['diferenciais'], 'item'));
        $this->assertContains('lavabo', array_column($fatos['contradicoes'], 'codigo'));

        $comLavabo = $this->descricao18(['dormitório em suíte com armários' => 'dormitório em suíte com armários, lavabo']);
        $this->assertContains('contradicao_lavabo', $this->codigos($imovel, $comLavabo));

        // O contexto enviado à IA não oferece o lavabo como fato: só como
        // item a omitir, com a permissão desligada.
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaIa($this->descricao18()), 200)]);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        Http::assertSent(function ($request) {
            $contexto = json_decode($request->data()['messages'][0]['content'], true);

            return $contexto['permissoes']['mencionar_lavabo'] === false
                && ! str_contains(json_encode($contexto['fatos_autorizados'], JSON_UNESCAPED_UNICODE), 'lavabo')
                && ! array_key_exists('observacoes_fotograficas_auxiliares', $contexto);
        });
    }

    public function test_suite_mais_lavabo_com_banheiros_compativeis_pode_ser_publicada(): void
    {
        // Lavabo MARCADO nos diferenciais + banheiros compatíveis. (Antes
        // bastava a foto; agora a foto sozinha nunca confirma lavabo —
        // ver ConsolidacaoEditorialStaging18Test.)
        $imovel = $this->staging18(['banheiros' => 2, 'diferenciais' => ['cozinha_americana', 'lavabo']]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);
        $this->assertTrue($fatos['permissoes']['mencionar_lavabo']);

        $comLavabo = $this->descricao18(['dormitório em suíte com armários' => 'dormitório em suíte com armários, lavabo']);
        $this->assertNotContains('contradicao_lavabo', $this->codigos($imovel, $comLavabo));
    }

    public function test_vaga_zero_aparece_uma_unica_vez_fora_da_abertura(): void
    {
        $imovel = $this->staging18();

        $this->assertSame([], $this->codigos($imovel, $this->descricao18()));

        // Onde e quantas vezes a ausência de vaga aparece é estilo.
        foreach ([
            $this->descricao18(['e sacada com vista urbana.' => 'e sacada com vista urbana, sem vaga.']),
            $this->descricao18(['lavanderia estão entre as áreas comuns.' => 'lavanderia estão entre as áreas comuns. Não há vaga para o apartamento.']),
            $this->descricao18([' O imóvel não possui vaga de garagem.' => '']),
        ] as $variacao) {
            $this->assertSame([], $this->bloqueantes($imovel, $variacao));
        }

        $sugerida = $this->descricao18(['O imóvel não possui vaga de garagem.' => 'O imóvel conta com vaga de garagem.']);
        $this->assertContains('contradicao_vaga', $this->codigos($imovel, $sugerida));
    }

    public function test_quantidade_divergente_do_cadastro_e_rejeitada(): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao18(['com 1 dormitório em suíte' => 'com 2 dormitórios, sendo um em suíte']);
        $this->assertContains('contradicao_quantidade', $this->codigos($imovel, $texto));
    }

    public function test_contradicao_bloqueante_nos_dados_impede_finalizar(): void
    {
        $imovel = $this->staging18(['diferenciais' => ['cozinha_americana', 'garagem']]);

        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);
        $this->assertTrue(collect($fatos['contradicoes'])->contains(fn ($c) => $c['codigo'] === 'vagas' && $c['bloqueante']));

        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertTrue(collect($relatorio['bloqueios'])->contains('campo', 'vagas'));
    }

    // ------------------------------------------------------------------
    // Entorno
    // ------------------------------------------------------------------

    public function test_cinco_categorias_de_entorno_vazias_resultam_em_zero_secoes_publicas(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);

        $this->assertSame([], $fatos['secoes_entorno_permitidas']);
        $this->assertCount(5, $fatos['secoes_entorno_sem_dados']);

        foreach (ConsolidacaoFatosImovelService::SECOES_ENTORNO as $rotulo) {
            // Frase genérica sem nome nem distância não inventa fato.
            $comSecao = str_replace(self::CTA, "{$rotulo}\nRegião com ampla oferta de serviços.\n\n".self::CTA, $this->descricao18());
            $this->assertSame([], $this->bloqueantes($imovel, $comSecao), $rotulo);
            // Com nome de local que a pesquisa não retornou: aviso para o corretor.
            $comNome = str_replace(self::CTA, "{$rotulo}\nShopping Anália Franco a 2 km.\n\n".self::CTA, $this->descricao18());
            $this->assertContains('local_inexistente', $this->codigos($imovel, $comNome), $rotulo);
            $this->assertSame([], $this->bloqueantes($imovel, $comNome), $rotulo);
        }

        // Pendência interna (sugestão) por categoria — nunca texto público.
        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertCount(5, collect($relatorio['sugestoes'])->filter(fn ($s) => str_contains($s['mensagem'], 'Pesquisa de entorno sem resultados')));

        // A tela recebe o status para mostrar o aviso + "Pesquisar novamente".
        $status = $this->getJson("/api/imoveis-staging/{$imovel->id}")->json('entorno_status');
        $this->assertTrue($status['pesquisado']);
        $this->assertSame([false, false, false, false, false], array_column($status['categorias'], 'tem_dados'));
    }

    public static function frasesDeIndisponibilidade(): array
    {
        return [
            ['As informações não estão disponíveis no momento.'],
            ['Consulte nossos corretores para mais detalhes.'],
            ['Entre em contato para saber mais sobre a região.'],
            ['Dados de entorno indisponíveis.'],
            ['A pesquisa da região não retornou resultados.'],
        ];
    }

    #[DataProvider('frasesDeIndisponibilidade')]
    public function test_mensagens_de_indisponibilidade_geram_aviso(string $frase): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao18(['estão entre as áreas comuns.' => 'estão entre as áreas comuns. '.$frase]);

        $this->assertContains('indisponibilidade', $this->codigos($imovel, $texto));
        $this->assertSame([], $this->bloqueantes($imovel, $texto));
    }

    public function test_entorno_confirmado_gera_somente_as_secoes_correspondentes(): void
    {
        $imovel = $this->staging18([
            'localizacao' => [
                'shoppings' => [['nome' => 'Shopping Metrô Tatuapé', 'distancia_km' => 0.9], ['nome' => 'Sem nome', 'distancia_km' => 0.2]],
                'comercios' => ['padarias' => 0, 'farmacias' => 0, 'mercados' => 0, 'academias' => 0],
                'lazer' => [], 'educacao' => [], 'vias_acesso' => [], 'metro' => null,
            ],
        ]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);

        $this->assertSame(['SHOPPINGS PRÓXIMOS'], $fatos['secoes_entorno_permitidas']);
        $this->assertSame([['nome' => 'Shopping Metrô Tatuapé', 'distancia_km' => 0.9]], $fatos['entorno']['shoppings']);

        // Não é obrigatório criar seção para cada categoria do entorno.
        $this->assertSame([], $this->bloqueantes($imovel, $this->descricao18()));

        $correta = str_replace(self::CTA, "SHOPPINGS PRÓXIMOS\nShopping Metrô Tatuapé, a 0,9 km.\n\n".self::CTA, $this->descricao18());
        $this->assertSame([], $this->codigos($imovel, $correta));

        // Via que a pesquisa não retornou: local inexistente nos dados.
        $comExtra = str_replace(
            "SHOPPINGS PRÓXIMOS\n",
            "VIAS DE ACESSO\nAvenida Radial Leste.\n\nSHOPPINGS PRÓXIMOS\n",
            $correta
        );
        $this->assertContains('local_inexistente', $this->codigos($imovel, $comExtra));
    }

    /**
     * Contexto só com entorno confirmado e sem conteúdo bruto das fotos. O
     * nome do condomínio vai (decisão: pode estar em CONDOMÍNIO), sempre
     * marcado como não destacável na abertura sem relevância comprovada.
     */
    public function test_contexto_enviado_a_ia_so_tem_entorno_confirmado_e_nome_do_condominio_sem_destaque(): void
    {
        $imovel = $this->staging18();
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaIa($this->descricao18()), 200)]);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        Http::assertSent(function ($request) {
            $contexto = json_decode($request->data()['messages'][0]['content'], true);

            return $contexto['secoes_entorno_permitidas'] === []
                && $contexto['entorno'] === []
                && $contexto['condominio'] === ['nome' => null, 'nome_na_abertura' => false]
                && ! str_contains($request->data()['messages'][0]['content'], 'Technogym')
                && ! str_contains($request->data()['messages'][0]['content'], 'cinza');
        });
    }

    // ------------------------------------------------------------------
    // Decoração, redundância, inferência, CTA
    // ------------------------------------------------------------------

    public function test_detalhes_de_decoracao_e_marcas_de_equipamentos_nao_sao_publicados(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);
        $this->assertNotContains('paredes em tom cinza claro', $fatos['observacoes_fotograficas_auxiliares']);
        $this->assertNotContains('academia com esteiras Technogym', $fatos['observacoes_fotograficas_auxiliares']);

        // No texto, decoração e marca são estilo: nunca bloqueiam.
        foreach ([
            'academia, churrasqueira e lavanderia' => 'academia com esteiras Technogym, churrasqueira e lavanderia',
            'Piscina no rooftop,' => 'Piscina no rooftop com paredes em tom cinza,',
            'estão entre as áreas comuns.' => 'estão entre as áreas comuns, com mesas e cadeiras dispostas no salão.',
        ] as $de => $para) {
            $this->assertSame([], $this->bloqueantes($imovel, $this->descricao18([$de => $para])), $para);
        }
        $this->assertContains('marca', $this->codigos($imovel, $this->descricao18(['academia, churrasqueira e lavanderia' => 'academia com esteiras Technogym, churrasqueira e lavanderia'])));
    }

    public function test_repeticao_moderada_nao_bloqueia_e_excesso_gera_so_aviso(): void
    {
        $imovel = $this->staging18();

        // "sacada" na abertura e em O IMÓVEL, "varanda" em DIFERENCIAIS:
        // repetição moderada, nem aviso.
        $moderada = str_replace(
            "\n\nACEITA PET",
            "\n\nDIFERENCIAIS\nA varanda é um espaço agradável para o fim de tarde.\n\nACEITA PET",
            $this->descricao18()
        );
        $this->assertSame([], $this->bloqueantes($imovel, $moderada));
        $this->assertNotContains('redundancia', $this->codigos($imovel, $moderada));

        // Mesmo conceito em quatro partes do texto: no máximo aviso.
        $excesso = str_replace(
            ['estão entre as áreas comuns.', "\n\nACEITA PET"],
            ['estão entre as áreas comuns, perto da sacada do salão.', "\n\nDIFERENCIAIS\nA varanda é um espaço agradável para o fim de tarde.\n\nACEITA PET"],
            $this->descricao18()
        );
        $this->assertContains('redundancia', $this->codigos($imovel, $excesso));
        $this->assertSame([], $this->bloqueantes($imovel, $excesso));
    }

    public function test_estado_novo_so_aparece_quando_confirmado(): void
    {
        $texto = $this->descricao18(['A unidade conta com' => 'O apartamento novo conta com']);

        $usado = $this->staging18(['estado_conservacao' => 'usado']);
        $this->assertContains('estado_novo', $this->codigos($usado, $texto));

        $novo = $this->staging18(['estado_conservacao' => 'novo']);
        $this->assertNotContains('estado_novo', $this->codigos($novo, $texto));

        $reformado = $this->descricao18(['A unidade conta com' => 'A unidade reformada conta com']);
        $this->assertContains('estado_reformado', $this->codigos($usado, $reformado));
    }

    public static function termosSemEvidencia(): array
    {
        return [
            'alto padrão' => ['A unidade conta com', 'A unidade de alto padrão conta com'],
            'andar elevado' => ['A unidade conta com', 'Em andar elevado, a unidade conta com'],
            'vista privilegiada' => ['sacada com vista urbana', 'sacada com vista privilegiada'],
        ];
    }

    /** Linguagem comercial sobre fato verdadeiro: nunca bloqueia. */
    #[DataProvider('termosSemEvidencia')]
    public function test_termos_comerciais_nao_bloqueiam(string $de, string $para): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao18([$de => $para]);
        $this->assertSame([], $this->bloqueantes($imovel, $texto));
        if (str_contains($para, 'alto padrão')) {
            $this->assertContains('superioridade', $this->codigos($imovel, $texto));
        }
    }

    public function test_andar_elevado_e_permitido_quando_o_andar_confirmado_sustenta(): void
    {
        $imovel = $this->staging18(['andar' => 15]);
        $texto = $this->descricao18(['A unidade conta com' => 'Em andar elevado, a unidade conta com']);
        $this->assertNotContains('termo_inferido', $this->codigos($imovel, $texto));
    }

    public function test_vista_urbana_confirmada_pode_ser_usada(): void
    {
        $imovel = $this->staging18();
        $this->assertStringContainsString('vista urbana', $this->descricao18());
        $this->assertNotContains('termo_inferido', $this->codigos($imovel, $this->descricao18()));
    }

    public function test_cta_precisa_ser_curto_e_sem_promessa(): void
    {
        $imovel = $this->staging18();

        $longo = $this->descricao18([self::CTA => 'Não perca esta oportunidade única de morar em um dos endereços mais desejados da região. Nossa equipe está pronta para atender você. Agende já a sua visita e garanta a melhor condição.']);
        $codigos = $this->codigos($imovel, $longo);
        $this->assertContains('cta_longo', $codigos);
        $this->assertSame([], $this->bloqueantes($imovel, $longo));

        $semCta = $this->descricao18(["\n\n".self::CTA => '']);
        $this->assertContains('cta_ausente', $this->codigos($imovel, $semCta));
        $this->assertSame([], $this->bloqueantes($imovel, $semCta));
    }

    public function test_nome_do_condominio_apostrofo_e_quarto_sao_avisos_e_marcacao_interna_bloqueia(): void
    {
        $imovel = $this->staging18();

        // Nome cadastrado sem relevância confirmada: aviso, nunca bloqueio.
        foreach ([
            $this->descricao18(['as áreas comuns.' => 'as áreas comuns do Residencial Jardim Aurora.']),
            $this->descricao18(['locação no Tatuapé,' => 'locação no Residencial Jardim Aurora, no Tatuapé,']),
        ] as $comNome) {
            $this->assertContains('condominio_sem_relevancia', $this->codigos($imovel, $comNome));
            $this->assertSame([], $this->bloqueantes($imovel, $comNome));
        }
        // Apóstrofo e "quarto": no máximo aviso.
        $this->assertSame([], $this->bloqueantes($imovel, $this->descricao18(['para a cidade' => "para a cidade d'água"])));
        $quarto = $this->descricao18(['dormitório em suíte com armários' => 'quarto em suíte com armários']);
        $this->assertContains('quarto', $this->codigos($imovel, $quarto));
        $this->assertSame([], $this->bloqueantes($imovel, $quarto));
        // Marcação interna ou identificador técnico: texto quebrado (bloqueia).
        $this->assertContains('texto_quebrado', $this->bloqueantes($imovel, $this->descricao18(['para a cidade.' => 'para a cidade [confirmar com corretor].'])));
        $this->assertContains('texto_quebrado', $this->bloqueantes($imovel, $this->descricao18(['para a cidade.' => 'para a cidade (estado_conservacao).'])));
    }

    // ------------------------------------------------------------------
    // Fluxo: nova tentativa com motivo, edição humana, finalizar
    // ------------------------------------------------------------------

    public function test_metro_sem_fonte_e_salvo_com_aviso_e_sem_nova_chamada(): void
    {
        $imovel = $this->staging18();
        $comMetro = $this->descricao18(['Apartamento para locação no Tatuapé, com' => 'Apartamento para locação no Tatuapé, ao lado do metrô, com']);
        $corpos = [];

        Http::fake(function ($request) use (&$corpos, $comMetro) {
            $corpos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaIa($comMetro), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $corpos);
        $this->assertArrayNotHasKey('instrucao_corretiva', $corpos[0]);
        $this->assertSame($comMetro, $imovel->fresh()->descricao_gerada);
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('Confira a menção ao metrô: ela não consta na pesquisa de entorno.', $revisao['pontos']);
        $this->assertFalse($revisao['impede_concluir']);
    }

    /**
     * A IA entrega só o texto final: sem rascunho nem "revisão" interna
     * que cortava o texto até ficar mecânico.
     */
    public function test_ferramenta_exige_somente_o_texto_final(): void
    {
        $imovel = $this->staging18();
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaIa($this->descricao18()), 200)]);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        Http::assertSent(fn ($request) => $request->data()['tools'][0]['input_schema']['required'] === ['descricao']
            && array_keys($request->data()['tools'][0]['input_schema']['properties']) === ['descricao']);
    }

    public function test_edicao_humana_continua_protegida_e_ainda_assim_e_validada(): void
    {
        Http::fake();
        $humana = $this->descricao18(['Apartamento para locação no Tatuapé, com' => 'Apartamento para locação no Tatuapé, ao lado do metrô, com']);
        $imovel = $this->staging18(['descricao_gerada' => $humana]);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        Http::assertNothingSent();
        $this->assertSame($humana, $imovel->fresh()->descricao_gerada);

        // Não é sobrescrita; o relatório aponta o metrô sem fonte como alerta.
        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertTrue(collect($relatorio['alertas'])->contains(fn ($a) => $a['campo'] === 'descricao_gerada' && str_contains($a['mensagem'], 'metrô')));
        $this->assertSame($humana, $imovel->fresh()->descricao_gerada);
    }
}
