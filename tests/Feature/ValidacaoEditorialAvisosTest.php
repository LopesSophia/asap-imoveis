<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\TestCase;

/**
 * Regressão do staging 18 (três respostas da IA descartadas, descrição
 * vazia): separa SEGURANÇA FACTUAL e ESTRUTURA DO ROTEIRO (bloqueantes)
 * de QUALIDADE EDITORIAL (aviso). Estado de conservação canônico, sem
 * faixa de tamanho da abertura (script oficial §9), redundância por
 * bloco, primeira descrição válida publicada (aviso não pede nova versão)
 * e tela que nunca fica presa em "Gerando descrição...".
 */
class ValidacaoEditorialAvisosTest extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    /** 264 caracteres — tentativa 3 real do staging 18. */
    private const ABERTURA_264 = 'Apartamento novo para locação no Tatuapé, com 1 dormitório em suíte, cozinha americana integrada à sala e sacada com vista urbana. '
        .'A unidade conta com armários planejados. O condomínio oferece piscina no rooftop, academia e churrasqueira para o dia a dia de todos.';

    /** 292 caracteres — tentativa 2 real do staging 18. */
    private const ABERTURA_292 = 'Apartamento novo para locação no Tatuapé, com um dormitório em suíte, cozinha americana integrada à sala e sacada com vista urbana. '
        .'A unidade conta com armários planejados e boa iluminação natural. O condomínio oferece piscina no rooftop, academia e churrasqueira para o dia a dia do morador.';

    private const ABERTURA_CURTA_DEMAIS = 'Apartamento novo para locação no Tatuapé, com um dormitório em suíte e sacada com vista urbana. O condomínio oferece piscina no rooftop, academia e churrasqueira.';

    private const ABERTURA_LONGA_DEMAIS = 'Apartamento novo para locação no Tatuapé, com um dormitório em suíte, cozinha americana integrada à sala e sacada com vista urbana. '
        .'A unidade conta com armários planejados e boa iluminação natural. O condomínio oferece piscina no rooftop, academia e churrasqueira, '
        .'reunindo opções de lazer e praticidade em um mesmo endereço, perto de tudo o que o morador precisa no dia a dia da zona leste da cidade.';

    private const IMOVEL = "O IMÓVEL\nA planta tem sala e cozinha americana no mesmo ambiente, dormitório em suíte com armários e sacada com vista urbana para os prédios do bairro. "
        .'O imóvel não possui vaga de garagem.';

    private const CONDOMINIO = "CONDOMÍNIO\nPiscina no rooftop, academia, churrasqueira e lavanderia estão entre as áreas comuns.";

    private const CTA = 'Agende uma visita e conheça o imóvel.';

    /** Chamada final acima de 180 caracteres: só aviso (cta_longo). */
    private const CTA_LONGA = 'Agende uma visita e venha conhecer pessoalmente cada ambiente deste apartamento, com calma, no dia e no horário que forem mais convenientes para você e para toda a sua família, acompanhado por um de nossos corretores.';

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
     * Combinação REAL do staging 18: estado_conservacao = novo e o
     * booleano legado reformado = 1.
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
            'estado_conservacao' => 'novo',
            'reformado' => true,
            'nome_edificio' => 'Residencial Jardim Aurora',
            'diferenciais' => ['cozinha_americana'],
            'diferenciais_fotos' => ['piscina', 'academia', 'churrasqueira', 'armario_embutido'],
            'diferenciais_outros_fotos' => ['sacada com vista urbana'],
            'localizacao' => [
                'shoppings' => [], 'lazer' => [], 'educacao' => [], 'vias_acesso' => [], 'metro' => null,
                'comercios' => ['padarias' => 0, 'farmacias' => 0, 'mercados' => 0, 'academias' => 0],
            ],
        ], $sobrescrever));
    }

    private function descricao(string $abertura = self::ABERTURA_292, array $trocas = []): string
    {
        return strtr($abertura."\n\n".self::IMOVEL."\n\n".self::CONDOMINIO."\n\nACEITA PET\nMediante consulta ao proprietário.\n\n".self::CTA, $trocas);
    }

    /**
     * @return array<int, array{codigo: string, mensagem: string, critica: bool, bloqueante: bool}>
     */
    private function violacoes(ImovelStaging $imovel, string $descricao): array
    {
        return app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao);
    }

    private function codigosBloqueantes(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $descricao)), 'codigo');
    }

    private function codigosAvisos(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::avisos($this->violacoes($imovel, $descricao)), 'codigo');
    }

    private function respostaIa(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]]];
    }

    /**
     * @param  string[]  $respostas  uma por chamada (a última se repete)
     * @param  array<int, array>  $corpos  contextos recebidos pela IA
     */
    private function fakeIa(array $respostas, ?array &$corpos = null): void
    {
        $corpos = [];
        Http::fake(function ($request) use (&$corpos, $respostas) {
            $corpos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaIa($respostas[min(count($corpos), count($respostas)) - 1]), 200);
        });
    }

    // ------------------------------------------------------------------
    // 1. Estado de conservação canônico
    // ------------------------------------------------------------------

    public function test_staging_18_com_estado_novo_e_reformado_legado_permite_novo(): void
    {
        $imovel = $this->staging18();
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel);

        $this->assertTrue($fatos['permissoes']['mencionar_novo']);
        $this->assertFalse($fatos['permissoes']['mencionar_reformado']);
        $this->assertSame('novo', $fatos['imovel']['estado_conservacao']);
        $this->assertNotContains('estado_conservacao', array_column($fatos['contradicoes'], 'codigo'));
        $this->assertSame([], $fatos['omitir']);

        $texto = $this->descricao();
        $this->assertStringContainsString('Apartamento novo', $texto);
        $this->assertNotContains('estado_novo', array_column($this->violacoes($imovel, $texto), 'codigo'));
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));

        // Relatório interno: nenhum bloqueio de estado de conservação.
        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertFalse(collect($relatorio['bloqueios'])->contains('campo', 'estado_conservacao'));
    }

    public function test_estado_conservacao_prevalece_sobre_reformado_legado(): void
    {
        $reformada = $this->descricao(self::ABERTURA_292, ['Apartamento novo para' => 'Apartamento reformado para']);

        $usado = $this->staging18(['estado_conservacao' => 'usado', 'reformado' => true]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($usado);
        $this->assertFalse($fatos['permissoes']['mencionar_reformado']);
        $this->assertFalse($fatos['permissoes']['mencionar_novo']);
        $this->assertSame('usado', $fatos['imovel']['estado_conservacao']);
        $this->assertContains('estado_reformado', $this->codigosBloqueantes($usado, $reformada));

        $aReformar = $this->staging18(['estado_conservacao' => 'a_reformar', 'reformado' => true]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($aReformar);
        $this->assertTrue($fatos['permissoes']['mencionar_a_reformar']);
        $this->assertFalse($fatos['permissoes']['mencionar_reformado']);
        $this->assertNotContains('estado_conservacao', array_column($fatos['contradicoes'], 'codigo'));
    }

    public function test_reformado_so_vale_como_fallback_quando_estado_conservacao_e_nulo(): void
    {
        $legado = $this->staging18(['estado_conservacao' => null, 'reformado' => true]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($legado);
        $this->assertTrue($fatos['permissoes']['mencionar_reformado']);
        $this->assertFalse($fatos['permissoes']['mencionar_novo']);
        $this->assertSame('reformado', $fatos['imovel']['estado_conservacao']);

        $reformada = $this->descricao(self::ABERTURA_292, ['Apartamento novo para' => 'Apartamento reformado para']);
        $this->assertNotContains('estado_reformado', $this->codigosBloqueantes($legado, $reformada));
        $this->assertContains('estado_novo', $this->codigosBloqueantes($legado, $this->descricao()));

        $semNada = $this->staging18(['estado_conservacao' => null, 'reformado' => null]);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($semNada);
        $this->assertNull($fatos['imovel']['estado_conservacao']);
        $this->assertFalse($fatos['permissoes']['mencionar_reformado']);
        $this->assertFalse($fatos['permissoes']['mencionar_novo']);
    }

    public function test_novos_cadastros_nao_gravam_o_booleano_reformado(): void
    {
        $user = User::factory()->create();

        $comEstado = $this->actingAs($user)->postJson('/api/imoveis-staging', [
            'corretor_id' => $user->id, 'tipo_imovel' => 'apartamento', 'reformado' => true, 'estado_conservacao' => 'novo',
        ])->assertCreated();
        $registro = ImovelStaging::find($comEstado->json('id'));
        $this->assertNull($registro->reformado);
        $this->assertSame('novo', $registro->estado_conservacao);

        // Cliente antigo mandando só o booleano: vira estado canônico.
        $soBooleano = $this->actingAs($user)->postJson('/api/imoveis-staging', [
            'corretor_id' => $user->id, 'tipo_imovel' => 'apartamento', 'reformado' => true,
        ])->assertCreated();
        $registro = ImovelStaging::find($soBooleano->json('id'));
        $this->assertNull($registro->reformado);
        $this->assertSame('reformado', $registro->estado_conservacao);

        // Registro antigo: o legado nunca é sobrescrito pela tela nova.
        $antigo = $this->staging18();
        $this->putJson("/api/imoveis-staging/{$antigo->id}", ['corretor_id' => $antigo->corretor_id, 'tipo_imovel' => 'apartamento', 'reformado' => false, 'estado_conservacao' => 'novo'])->assertOk();
        $this->assertTrue($antigo->fresh()->reformado);
        $this->assertSame('novo', $antigo->fresh()->estado_conservacao);
    }

    public function test_tela_nao_exibe_nem_envia_o_toggle_reformado(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-toggle="reformado"', $html);
        $this->assertStringNotContainsString('Reformado?', $html);
        $this->assertDoesNotMatchRegularExpression('/reformado:\s*valorToggle/', $html);
        $this->assertDoesNotMatchRegularExpression("/TOGGLES\s*=\s*\[[^\]]*'reformado'/", $html);
        // O select canônico continua, com a opção "Reformado".
        $this->assertStringContainsString('id="estado_conservacao"', $html);
        $this->assertStringContainsString('<option value="reformado">Reformado</option>', $html);
    }

    // ------------------------------------------------------------------
    // 2. Abertura 220–400 (ideal 280–400)
    // ------------------------------------------------------------------

    /**
     * Script oficial §9: não existe quantidade mínima de caracteres nem
     * faixa de tamanho da abertura — curta ou longa, com os dados
     * essenciais do §4 ela é aceita sem bloqueio nem aviso de tamanho.
     */
    public function test_abertura_com_264_caracteres_e_aceita_sem_aviso_de_tamanho(): void
    {
        $this->assertSame(264, mb_strlen(self::ABERTURA_264));
        $imovel = $this->staging18();
        $texto = $this->descricao(self::ABERTURA_264);

        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
        $this->assertNotContains('abertura_curta', $this->codigosAvisos($imovel, $texto));
    }

    public function test_abertura_com_292_caracteres_e_aceita_sem_bloqueio(): void
    {
        $this->assertSame(292, mb_strlen(self::ABERTURA_292));
        $imovel = $this->staging18();
        $texto = $this->descricao(self::ABERTURA_292);

        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
    }

    public function test_abertura_abaixo_de_220_caracteres_nao_e_bloqueada_por_tamanho(): void
    {
        $this->assertLessThan(220, mb_strlen(self::ABERTURA_CURTA_DEMAIS));
        $imovel = $this->staging18();

        $this->assertSame([], $this->codigosBloqueantes($imovel, $this->descricao(self::ABERTURA_CURTA_DEMAIS)));
    }

    public function test_abertura_acima_de_400_caracteres_nao_e_bloqueada_por_tamanho(): void
    {
        $this->assertGreaterThan(400, mb_strlen(self::ABERTURA_LONGA_DEMAIS));
        $imovel = $this->staging18();
        $codigos = array_column($this->violacoes($imovel, $this->descricao(self::ABERTURA_LONGA_DEMAIS)), 'codigo');

        $this->assertNotContains('abertura_tamanho', $codigos);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $this->descricao(self::ABERTURA_LONGA_DEMAIS)));
    }

    // ------------------------------------------------------------------
    // 4. Redundância por bloco
    // ------------------------------------------------------------------

    public function test_vista_na_abertura_mais_o_imovel_e_permitida(): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao();

        $this->assertMatchesRegularExpression('/vista urbana/u', self::ABERTURA_292);
        $this->assertStringContainsString('sacada com vista urbana para os prédios', $texto);
        $this->assertNotContains('redundancia', array_column($this->violacoes($imovel, $texto), 'codigo'));
    }

    public function test_integracao_cozinha_sala_na_abertura_mais_o_imovel_e_permitida(): void
    {
        $imovel = $this->staging18();

        foreach ([
            'sala e cozinha americana no mesmo ambiente',
            'integração entre sala e cozinha',
        ] as $detalhe) {
            $texto = $this->descricao(self::ABERTURA_292, ['sala e cozinha americana no mesmo ambiente' => $detalhe]);
            $this->assertNotContains('redundancia', array_column($this->violacoes($imovel, $texto), 'codigo'), $detalhe);
        }
    }

    public function test_vista_da_unidade_e_vista_da_area_comum_sao_conceitos_distintos(): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao(self::ABERTURA_292, [
            'Piscina no rooftop,' => 'Piscina no rooftop com vista para o bairro,',
        ]);

        $this->assertNotContains('redundancia', array_column($this->violacoes($imovel, $texto), 'codigo'));
    }

    public function test_terceira_repeticao_e_excesso_geram_so_aviso(): void
    {
        $imovel = $this->staging18();

        // Terceira parte (DIFERENCIAIS) com "vista": repetição moderada,
        // nunca bloqueia.
        $terceira = str_replace(
            "\n\nACEITA PET",
            "\n\nDIFERENCIAIS\nA vista da sala acompanha o pôr do sol.\n\nACEITA PET",
            $this->descricao()
        );
        $this->assertSame([], $this->codigosBloqueantes($imovel, $terceira));

        // Quarta parte com o mesmo conceito: excesso, ainda só aviso.
        $excesso = str_replace(
            ['estão entre as áreas comuns.', "\n\nACEITA PET"],
            ['estão entre as áreas comuns. A sacada da unidade garante vista livre.', "\n\nDIFERENCIAIS\nA vista da sala acompanha o pôr do sol.\n\nACEITA PET"],
            $this->descricao()
        );
        $this->assertContains('redundancia', $this->codigosAvisos($imovel, $excesso));
        $this->assertNotContains('redundancia', $this->codigosBloqueantes($imovel, $excesso));
    }

    // ------------------------------------------------------------------
    // 3 e 5. Fluxo: avisos persistem, melhor candidata, erro factual
    // ------------------------------------------------------------------

    public function test_resposta_somente_com_avisos_e_persistida_e_status_e_concluida(): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricao(self::ABERTURA_264, [self::CTA => self::CTA_LONGA]);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
        $this->assertContains('cta_longo', $this->codigosAvisos($imovel, $texto));
        $this->fakeIa([$texto], $corpos);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertNull($fresh->descricao_geracao_erro);
        $this->assertSame($texto, $fresh->descricao_gerada);

        // Aviso editorial não justifica segunda chamada: nenhuma revisão.
        $this->assertCount(1, $corpos);
        $this->assertArrayNotHasKey('instrucao_corretiva', $corpos[0]);

        // Aviso fica no relatório interno, nunca dentro do texto.
        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertTrue(collect($relatorio['alertas'])->contains(fn ($a) => str_contains($a['mensagem'], 'aviso editorial') && str_contains($a['mensagem'], 'chamada final longa')));
        $this->assertFalse(collect($relatorio['bloqueios'])->contains('campo', 'descricao_gerada'));
    }

    public function test_primeira_descricao_valida_e_publicada_mesmo_com_avisos(): void
    {
        $imovel = $this->staging18();
        $comAvisos = $this->descricao(self::ABERTURA_264, [self::CTA => self::CTA_LONGA]);
        $outra = $this->descricao(self::ABERTURA_292);
        $this->assertNotSame([], $this->codigosAvisos($imovel, $comAvisos));

        $this->fakeIa([$comAvisos, $outra], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Válida com avisos: salva na primeira resposta, sem revisão.
        $this->assertCount(1, $corpos);
        $this->assertSame($comAvisos, $imovel->fresh()->descricao_gerada);
    }

    public function test_erro_factual_e_salvo_em_uma_chamada_e_aparece_para_o_corretor(): void
    {
        $imovel = $this->staging18();
        $comErroFactual = $this->descricao(self::ABERTURA_292, ['com um dormitório em suíte' => 'com dois dormitórios em suíte']);
        $this->assertContains('contradicao_quantidade', $this->codigosBloqueantes($imovel, $comErroFactual));

        $this->fakeIa([$comErroFactual, $this->descricao(self::ABERTURA_264)], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $corpos);
        $this->assertSame($comErroFactual, $imovel->fresh()->descricao_gerada);
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('A quantidade de dormitórios está diferente do cadastro.', $revisao['pontos']);
    }

    public function test_reproducao_das_tres_tentativas_reais_do_staging_18_nao_deixa_a_descricao_vazia(): void
    {
        $imovel = $this->staging18();

        // T1: "vista" na abertura e detalhada em O IMÓVEL (antes: descartada).
        $t1 = $this->descricao(self::ABERTURA_292);
        // T2: "novo" com estado_conservacao=novo e reformado=1 (antes: descartada).
        $t2 = $this->descricao(self::ABERTURA_292, ['para o dia a dia do morador.' => 'para o dia a dia da família.']);
        // T3: abertura de 264 + vista + integração (antes: descartada).
        $t3 = $this->descricao(self::ABERTURA_264);

        foreach ([$t1, $t2, $t3] as $i => $t) {
            $this->assertSame([], $this->codigosBloqueantes($imovel, $t), 'tentativa '.($i + 1));
        }

        $this->fakeIa([$t1, $t2, $t3], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Rascunho válido (T1) é salvo direto: nenhuma revisão.
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertSame($t1, $fresh->descricao_gerada);
        $this->assertCount(1, $corpos, 'Texto válido não gera segunda chamada.');
    }

    /** Contradição em dado essencial: salva na geração; só impede CONCLUIR. */
    public function test_contradicao_em_dado_essencial_so_bloqueia_ao_concluir(): void
    {
        $imovel = $this->staging18();
        $contradicao = $this->descricao(self::ABERTURA_292, ['O imóvel não possui vaga de garagem.' => 'O imóvel conta com vaga de garagem.']);
        $this->assertContains('contradicao_vaga', $this->codigosBloqueantes($imovel, $contradicao));

        $this->fakeIa([$contradicao], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $fresh = $imovel->fresh();
        $this->assertCount(1, $corpos);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertSame($contradicao, $fresh->descricao_gerada);
        $this->assertNull($fresh->descricao_geracao_erro);

        // Só na conclusão: é crítica (impede concluir) e aparece para o corretor.
        $criticas = array_column(array_filter($this->violacoes($imovel, $contradicao), fn ($v) => $v['critica']), 'codigo');
        $this->assertContains('contradicao_vaga', $criticas);
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertTrue($revisao['impede_concluir']);
        $this->assertContains('A descrição citou vaga, mas o cadastro não tem vaga.', $revisao['pontos']);
    }

    /**
     * Descrição válida (mesmo com aviso editorial) é publicada na primeira
     * resposta: uma sobrecarga da API depois disso não tem como descartá-la,
     * porque nenhuma nova chamada é feita.
     */
    public function test_descricao_valida_com_aviso_nao_depende_de_novas_chamadas(): void
    {
        $imovel = $this->staging18();
        $comAviso = $this->descricao(self::ABERTURA_264, [self::CTA => self::CTA_LONGA]);
        $chamadas = 0;
        Http::fake(function () use (&$chamadas, $comAviso) {
            $chamadas++;

            return $chamadas === 1
                ? Http::response($this->respostaIa($comAviso), 200)
                : Http::response(['error' => ['message' => 'overloaded']], 529);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Nenhuma revisão é pedida: a sobrecarga posterior não interfere.
        $this->assertSame(1, $chamadas);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        $this->assertSame($comAviso, $imovel->fresh()->descricao_gerada);
    }

    // ------------------------------------------------------------------
    // 6. Tela não fica presa em "Gerando descrição..."
    // ------------------------------------------------------------------

    public function test_geracao_travada_alem_do_prazo_vira_erro_no_status(): void
    {
        $imovel = $this->staging18([
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_PROCESSANDO,
            'descricao_geracao_iniciada_em' => now()->subMinutes(ImovelStaging::DESCRICAO_PRAZO_MAXIMO_MINUTOS + 1),
        ]);

        $status = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->assertOk()->json();

        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $status['descricao_geracao_status']);
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO_PRAZO, $status['descricao_geracao_erro']);
    }

    public function test_geracao_recente_continua_em_andamento(): void
    {
        $imovel = $this->staging18([
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_PROCESSANDO,
            'descricao_geracao_iniciada_em' => now()->subMinute(),
        ]);

        $status = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->assertOk()->json();

        $this->assertSame(ImovelStaging::DESCRICAO_PROCESSANDO, $status['descricao_geracao_status']);
    }
}
