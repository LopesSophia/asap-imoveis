<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\PacoteProntosService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\TestCase;

/**
 * Regressão com o resultado REAL do staging 21: descrição chamando de
 * "mobiliado" um imóvel semimobiliado, "cozinha equipada" sem
 * eletrodomésticos confirmados, linguagem poética ("transforma o
 * cotidiano"), promessa "pronto para morar desde o primeiro dia",
 * enumeração "sendo uma suíte, e banheiro" e a vista urbana destacada no
 * lugar da proximidade do metrô informada pelo corretor.
 *
 * Nenhuma regra é específica do ID 21 — o staging é só o caso de prova da
 * lógica geral de consolidação, prompt, validação e escolha da candidata.
 */
class ConsolidacaoEditorialStaging21Test extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    /** Descrição REAL gerada para o staging 21 (incorreta). */
    private const DESCRICAO_REAL_INCORRETA = "Apartamento reformado de 82 m² no Tatuapé, com sacada de onde se tem vista para a cidade e integração entre sala, cozinha americana e varanda — um conjunto que transforma o cotidiano em algo mais confortável e acolhedor. Mobiliado com armários planejados e guarda-roupas em todos os ambientes, está pronto para morar desde o primeiro dia.\n\n"
        ."O IMÓVEL\nCom 3 dormitórios, sendo uma suíte, e banheiro, o apartamento foi reformado e chega mobiliado — armários embutidos nos dormitórios e cozinha equipada com armários planejados superiores e inferiores e ilha integrada à sala. Ar-condicionado instalado. Área de serviço com tanque. Uma vaga coberta completa o conjunto.\n\n"
        ."CONDOMÍNIO\nOferece piscina adulto e piscina infantil, churrasqueira e portaria 24 horas.\n\n"
        .'Agende uma visita e conheça o apartamento.';

    /** Abertura de referência (script §4: tipo, finalidade, bairro, dormitórios, suíte e vaga). */
    private const ABERTURA_21 = 'Apartamento reformado de 82 m² no Tatuapé, semimobiliado e a poucos metros do metrô, disponível para locação com 1 vaga coberta. '
        .'A cozinha americana com armários planejados é integrada à sala, enquanto os 3 dormitórios, sendo 1 suíte, contam com guarda-roupas planejados. '
        .'O condomínio tem piscinas e churrasqueira. Uma oportunidade de unir conforto e praticidade.';

    private const O_IMOVEL_21 = "O IMÓVEL\nO apartamento possui 3 dormitórios, sendo 1 suíte, sala integrada à cozinha americana, sacada, ar-condicionado e área de serviço. "
        .'Os dormitórios contam com guarda-roupas planejados, e a cozinha possui armários. Dispõe ainda de 1 vaga coberta.';

    private const CONDOMINIO_21 = "CONDOMÍNIO\nPiscinas adulto e infantil, churrasqueira e portaria 24 horas.";

    private const CTA = 'Agende uma visita e conheça o apartamento.';

    /**
     * Texto do corretor com os fatos confirmados do staging 21 (a nota
     * interna "ATENÇÃO..." é real e nunca pode virar fato publicável).
     */
    private const OBSERVACOES_CORRETOR_21 = 'Semi mobiliado (armários planejados e guarda-roupas). A poucos metros do metrô. '
        .'Guarda-roupas planejados nos dormitórios. Cozinha americana com armários planejados. Ar-condicionado. '
        .'Área de serviço com tanque. Condomínio com lazer completo. Piscina adulto e piscina infantil. Churrasqueira. Portaria 24hs. '
        ."ATENÇÃO: 'academia', 'piscina infantil', 'brinquedoteca', 'salão de festas' e 'espaço gourmet' não mapeados na lista fechada de diferenciais do Prontos — verificar dropdown 'Outros' antes de publicar.";

    /** Amostra fiel das observações visuais reais do staging 21. */
    private const OBSERVACOES_VISUAIS_21 = [
        'cozinha integrada à sala com ilha central em granito e cooktop a gás',
        'forno elétrico embutido sob a bancada',
        'varanda com guarda-corpo em gradil e vista para conjunto residencial urbano',
        'vista para prédios da cidade visível pela sacada',
        'área de serviço com tanque, armário aéreo e ponto de gás, bem iluminada por janela com vista para outros edifícios',
        'imóvel aparenta estar vazio, sem mobília',
        'quarto vazio com boa entrada de luz natural e vista para a cidade',
    ];

    /** Amostra fiel dos diferenciais "outros" reais da análise de fotos do staging 21. */
    private const OUTROS_FOTOS_21 = [
        'sacada/varanda com vista para prédios da cidade',
        'cooktop embutido na bancada em granito',
        'forno elétrico embutido',
        'armários planejados superiores e inferiores na cozinha',
        'vista panorâmica para a cidade',
        'ar condicionado no quarto',
        'churrasqueira na varanda',
    ];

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
     * Campos reais do staging 21: toggle "mobiliado" = 1 (a extração marcou
     * "Semi mobiliado" como mobiliado), sem localização do Google Maps
     * (GOOGLE_MAPS_API_KEY ausente), cozinha_mobiliada vinda das fotos.
     */
    private function staging21(array $sobrescrever = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'metragem' => 82,
            'quartos' => 3,
            'suites' => 1,
            'banheiros' => 1,
            'salas' => 1,
            'vagas' => 1,
            'vagas_cobertura' => 'coberta',
            'em_condominio' => true,
            'estado_conservacao' => 'reformado',
            'mobiliado' => true,
            'nome_edificio' => 'Praça Tatuapé',
            'diferenciais' => ['armario_embutido', 'portaria', 'cozinha_americana', 'piscina'],
            'diferenciais_fotos' => ['cozinha_americana', 'cozinha_mobiliada', 'armario_embutido', 'churrasqueira'],
            'diferenciais_outros_fotos' => self::OUTROS_FOTOS_21,
            'observacoes_visuais' => self::OBSERVACOES_VISUAIS_21,
            'observacoes_corretor' => self::OBSERVACOES_CORRETOR_21,
            'localizacao' => null,
            'fotos_analisadas_em' => now(),
        ], $sobrescrever));
    }

    private function descricaoBoa(array $trocas = []): string
    {
        return strtr(
            self::ABERTURA_21."\n\n".self::O_IMOVEL_21."\n\n".self::CONDOMINIO_21."\n\nACEITA PET\nMediante consulta ao proprietário.\n\n".self::CTA,
            $trocas
        );
    }

    private function fatos(ImovelStaging $imovel): array
    {
        return app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());
    }

    private function violacoes(ImovelStaging $imovel, string $descricao): array
    {
        return app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao);
    }

    /** @return string[] */
    private function codigos(ImovelStaging $imovel, string $descricao): array
    {
        return array_column($this->violacoes($imovel, $descricao), 'codigo');
    }

    /** @return string[] */
    private function codigosBloqueantes(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $descricao)), 'codigo');
    }

    /** @return string[] */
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
     */
    private function fakeIa(array $respostas, ?array &$corpos = null): void
    {
        $corpos = [];
        Http::fake(function ($request) use (&$corpos, $respostas) {
            if (! str_contains($request->url(), 'anthropic')) {
                return Http::response([], 500);
            }
            $corpos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaIa($respostas[min(count($corpos), count($respostas)) - 1]), 200);
        });
    }

    // ------------------------------------------------------------------
    // Descrição de referência
    // ------------------------------------------------------------------

    public function test_descricao_de_referencia_do_staging_21_e_aprovada_sem_nenhuma_violacao(): void
    {
        $imovel = $this->staging21();

        $this->assertSame([], $this->codigos($imovel, $this->descricaoBoa()));
    }

    public function test_descricao_real_do_staging_21_e_rejeitada_pelos_motivos_certos(): void
    {
        $imovel = $this->staging21();
        $bloqueantes = $this->codigosBloqueantes($imovel, self::DESCRICAO_REAL_INCORRETA);
        $avisos = $this->codigosAvisos($imovel, self::DESCRICAO_REAL_INCORRETA);

        $this->assertContains('contradicao_mobiliado', $bloqueantes);
        $this->assertContains('cozinha_equipada', $bloqueantes);
        // Imóvel reformado: "pronto para morar" é compatível (não bloqueia).
        $this->assertNotContains('promessa_pronto_para_morar', $bloqueantes);
        // Linguagem poética e enumeração são estilo: nunca bloqueiam.
        $this->assertNotContains('linguagem_artificial', $bloqueantes);

        // Comodidade inventada impede concluir; mobília é erro destacado
        // para o corretor, mas fora da lista que impede concluir.
        $criticas = array_column(array_filter($this->violacoes($imovel, self::DESCRICAO_REAL_INCORRETA), fn ($v) => $v['critica']), 'codigo');
        $this->assertContains('cozinha_equipada', $criticas);
        $this->assertNotContains('contradicao_mobiliado', $criticas);
    }

    // ------------------------------------------------------------------
    // Mobília
    // ------------------------------------------------------------------

    public function test_staging_21_usa_semimobiliado_e_nunca_mobiliado(): void
    {
        $imovel = $this->staging21();
        $fatos = $this->fatos($imovel);

        $this->assertSame('semimobiliado', $fatos['imovel']['condicao_mobilia']);
        $this->assertFalse($fatos['imovel']['mobiliado'], 'toggle = 1, mas o corretor disse semimobiliado');
        $this->assertTrue($fatos['permissoes']['mencionar_semimobiliado']);
        $this->assertFalse($fatos['permissoes']['mencionar_mobiliado']);

        // Toggle x texto do corretor: pendência interna, não bloqueio.
        $this->assertTrue(collect($fatos['contradicoes'])->contains(fn ($c) => $c['codigo'] === 'mobiliado_semimobiliado' && ! $c['bloqueante']));

        $this->assertStringContainsString('semimobiliado', $this->descricaoBoa());
        foreach ([
            'apartamento reformado de 82 m² no Tatuapé, semimobiliado' => 'apartamento reformado e mobiliado de 82 m² no Tatuapé',
            'semimobiliado e a poucos metros' => 'mobiliado e a poucos metros',
            'Dispõe ainda de 1 vaga coberta.' => 'Dispõe ainda de 1 vaga coberta. Chega mobiliado.',
        ] as $de => $para) {
            $texto = $this->descricaoBoa([ucfirst($de) => ucfirst($para), $de => $para]);
            $this->assertNotSame($this->descricaoBoa(), $texto, $de);
            $this->assertContains('contradicao_mobiliado', $this->codigosBloqueantes($imovel, $texto), $para);
        }
    }

    public function test_grafia_semi_mobiliado_e_normalizada_para_semimobiliado(): void
    {
        $this->assertSame('Apartamento semimobiliado e Semimobiliada.', GeracaoTituloDescricaoService::normalizarGrafias('Apartamento semi mobiliado e Semi-mobiliada.'));

        $imovel = $this->staging21();
        $comEspaco = $this->descricaoBoa(['semimobiliado e a poucos' => 'semi mobiliado e a poucos']);
        $this->assertNotContains('contradicao_mobiliado', $this->codigos($imovel, $comEspaco));

        // Na geração, a grafia sai normalizada antes de persistir.
        $this->fakeIa([$comEspaco]);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertSame($this->descricaoBoa(), $imovel->fresh()->descricao_gerada);
    }

    public function test_armarios_planejados_nao_transformam_imovel_em_mobiliado(): void
    {
        $imovel = $this->staging21([
            'mobiliado' => null,
            'observacoes_corretor' => 'Armários planejados na cozinha e guarda-roupas planejados nos dormitórios. A poucos metros do metrô. Condomínio com lazer completo. Ar-condicionado. Área de serviço com tanque.',
        ]);
        $fatos = $this->fatos($imovel);

        $this->assertNull($fatos['imovel']['condicao_mobilia']);
        $this->assertFalse($fatos['permissoes']['mencionar_mobiliado']);
        $this->assertDoesNotMatchRegularExpression('/\bmobiliad/iu', json_encode([$fatos['diferenciais'], $fatos['diferenciais_outros']], JSON_UNESCAPED_UNICODE));

        foreach (['Mobiliado com armários planejados e guarda-roupas.', 'O apartamento chega mobiliado, com armários planejados.'] as $frase) {
            $texto = $this->descricaoBoa(['semimobiliado e a poucos' => 'a poucos', 'Dispõe ainda de 1 vaga coberta.' => 'Dispõe ainda de 1 vaga coberta. '.$frase]);
            $this->assertContains('contradicao_mobiliado', $this->codigosBloqueantes($imovel, $texto), $frase);
        }
        // E também não pode virar "semimobiliado" sem o corretor dizer.
        $this->assertContains('contradicao_semimobiliado', $this->codigosBloqueantes($imovel, $this->descricaoBoa()));
    }

    // ------------------------------------------------------------------
    // Cozinha equipada
    // ------------------------------------------------------------------

    public function test_armarios_de_cozinha_nao_permitem_cozinha_equipada(): void
    {
        $imovel = $this->staging21();
        $fatos = $this->fatos($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_cozinha_equipada']);
        $this->assertTrue(collect($fatos['omitir'])->contains(fn ($o) => str_contains($o, 'cozinha equipada')));
        // "cozinha_mobiliada" das fotos vira "armários na cozinha", nunca
        // "cozinha mobiliada"; aparelhos vistos em foto não chegam à IA.
        $this->assertContains('armários na cozinha', array_column($fatos['diferenciais'], 'item'));
        $contexto = json_encode([$fatos['diferenciais'], $fatos['diferenciais_outros'], $fatos['observacoes_fotograficas_auxiliares']], JSON_UNESCAPED_UNICODE);
        $this->assertDoesNotMatchRegularExpression('/\b(forno|cooktop|cozinha mobiliada|cozinha equipada)\b/iu', $contexto);

        foreach ([
            'a cozinha possui armários.' => 'a cozinha é equipada com armários.',
            'e a cozinha possui armários.' => 'e a cozinha equipada possui armários.',
            'Dispõe ainda de 1 vaga coberta.' => 'A cozinha tem forno e cooktop. Dispõe ainda de 1 vaga coberta.',
        ] as $de => $para) {
            $texto = $this->descricaoBoa([$de => $para]);
            $this->assertNotSame($this->descricaoBoa(), $texto, $de);
            $this->assertContains('cozinha_equipada', $this->codigosBloqueantes($imovel, $texto), $para);
        }
    }

    public function test_eletrodomesticos_confirmados_permitem_cozinha_equipada(): void
    {
        $imovel = $this->staging21(['observacoes_corretor' => self::OBSERVACOES_CORRETOR_21.' Cozinha equipada com cooktop, forno e geladeira, que ficam no imóvel.']);
        $fatos = $this->fatos($imovel);

        $this->assertTrue($fatos['permissoes']['mencionar_cozinha_equipada']);
        $texto = $this->descricaoBoa(['e a cozinha possui armários.' => 'e a cozinha equipada tem armários, cooktop, forno e geladeira.']);
        $this->assertNotContains('cozinha_equipada', $this->codigos($imovel, $texto));
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
    }

    // ------------------------------------------------------------------
    // Localização confirmada pelo corretor
    // ------------------------------------------------------------------

    public function test_localizacao_confirmada_pelo_corretor_pode_ser_usada_sem_google_maps(): void
    {
        config(['services.google_maps.key' => null]);
        $imovel = $this->staging21();
        $fatos = $this->fatos($imovel);

        $this->assertSame([], $fatos['entorno']);
        $this->assertSame(['A poucos metros do metrô'], $fatos['localizacao_corretor']);
        $this->assertTrue($fatos['permissoes']['mencionar_metro']);
        $this->assertNotContains('localizacao_inventada', $this->codigos($imovel, $this->descricaoBoa()));

        // Nota interna do corretor nunca vira fato de localização/lazer.
        $this->assertDoesNotMatchRegularExpression('/aten[cç][aã]o|verificar|academia|brinquedoteca/iu', json_encode([$fatos['localizacao_corretor'], $fatos['lazer_condominio']['confirmados']], JSON_UNESCAPED_UNICODE));

        // Chega à IA mesmo sem nenhum dado de entorno.
        $this->fakeIa([$this->descricaoBoa()], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        // Chega como fato normalizado de escopo "localizacao", não como frase bruta.
        $this->assertArrayNotHasKey('localizacao_corretor', $corpos[0]);
        $this->assertTrue(collect($corpos[0]['fatos_autorizados'])->contains(fn (array $f) => $f['escopo'] === 'localizacao' && $f['fato'] === 'a poucos metros do metrô' && $f['origem'] === ['corretor']));
        $this->assertTrue($corpos[0]['permissoes']['mencionar_metro']);
        $this->assertSame([], $corpos[0]['secoes_entorno_permitidas']);
    }

    public function test_falha_da_google_maps_api_key_nao_remove_informacao_do_corretor(): void
    {
        config(['services.google_maps.key' => null]);
        Http::fake(['*' => Http::response([], 500)]);
        $imovel = $this->staging21(['logradouro' => 'Rua Exemplo', 'numero' => '100']);

        $resposta = $this->postJson("/api/imoveis-staging/{$imovel->id}/enriquecer-localizacao");
        $this->assertFalse($resposta->isSuccessful());

        $depois = $imovel->fresh();
        $this->assertNull($depois->localizacao);
        $this->assertSame(self::OBSERVACOES_CORRETOR_21, $depois->observacoes_corretor);

        $fatos = $this->fatos($depois);
        $this->assertSame(['A poucos metros do metrô'], $fatos['localizacao_corretor']);
        $this->assertTrue($fatos['permissoes']['mencionar_metro']);
    }

    public static function localizacoesInventadas(): array
    {
        return [
            'distância exata' => ['a poucos metros do metrô', 'a 300 metros do metrô', 'distancia_sem_local'],
            'distância em km' => ['a poucos metros do metrô', 'a 0,5 km do metrô', 'distancia_sem_local'],
            'tempo de caminhada' => ['a poucos metros do metrô', 'a 5 minutos a pé do metrô', 'tempo_sem_fonte'],
            'tempo por extenso' => ['a poucos metros do metrô', 'a cinco minutos de caminhada do metrô', 'tempo_sem_fonte'],
            'nome de estação' => ['a poucos metros do metrô', 'a poucos metros da estação Carrão', 'localizacao_inventada'],
            'metrô com nome' => ['a poucos metros do metrô', 'a poucos metros do metrô Tatuapé', 'localizacao_inventada'],
        ];
    }

    #[DataProvider('localizacoesInventadas')]
    public function test_estacao_distancia_ou_tempo_sem_fonte_viram_aviso_de_revisao(string $de, string $para, string $codigo): void
    {
        $imovel = $this->staging21();
        $texto = $this->descricaoBoa([$de => $para]);

        $this->assertNotSame($this->descricaoBoa(), $texto);
        // Dado de entorno: o corretor confere — nunca bloqueia.
        $this->assertContains($codigo, $this->codigosAvisos($imovel, $texto), $para);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto), $para);
    }

    public function test_metro_sem_nenhuma_fonte_e_bloqueado_e_entorno_real_continua_permitido(): void
    {
        $semFonte = $this->staging21(['observacoes_corretor' => 'Semi mobiliado. Condomínio com lazer completo. Ar-condicionado. Área de serviço com tanque.']);
        $this->assertFalse($this->fatos($semFonte)['permissoes']['mencionar_metro']);
        $this->assertContains('localizacao_inventada', $this->codigosAvisos($semFonte, $this->descricaoBoa()));

        // Entorno real (Google Maps) com estação nomeada e distância.
        $comEntorno = $this->staging21([
            'observacoes_corretor' => 'Semi mobiliado. Condomínio com lazer completo. Ar-condicionado. Área de serviço com tanque.',
            'localizacao' => ['vias_acesso' => ['Rua Tuiuti'], 'metro' => ['nome' => 'Estação Tatuapé', 'distancia_km' => 0.4], 'shoppings' => [], 'lazer' => [], 'educacao' => [], 'comercios' => []],
        ]);
        $this->assertTrue($this->fatos($comEntorno)['permissoes']['mencionar_metro']);
        $texto = str_replace(self::CTA, "VIAS DE ACESSO\nA Rua Tuiuti dá acesso ao bairro, e a Estação Tatuapé fica a 400 metros.\n\n".self::CTA, $this->descricaoBoa(['a poucos metros do metrô' => 'perto da Estação Tatuapé']));
        $this->assertNotContains('localizacao_inventada', $this->codigos($comEntorno, $texto));
    }

    // ------------------------------------------------------------------
    // Hierarquia da abertura
    // ------------------------------------------------------------------

    /**
     * A abertura destacar a vista em vez do metrô confirmado é escolha de
     * estilo: nunca bloqueia.
     */
    public function test_abertura_que_prioriza_vista_sobre_metro_nao_bloqueia(): void
    {
        $imovel = $this->staging21();
        $fatos = $this->fatos($imovel);
        $this->assertSame(['A poucos metros do metrô'], $fatos['localizacao_corretor']);

        $comVista = $this->descricaoBoa(['semimobiliado e a poucos metros do metrô,' => 'semimobiliado e com sacada voltada para a vista da cidade,']);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $comVista));
    }

    /**
     * Script oficial §4 e §9: a abertura não tem faixa de tamanho, mas
     * precisa apresentar tipo, finalidade, bairro, dormitórios e vagas.
     */
    public function test_abertura_traz_os_dados_essenciais_sem_faixa_de_tamanho(): void
    {
        $imovel = $this->staging21();

        // Configuração "3 dormitórios, sendo 1 suíte" não é ficha técnica.
        $this->assertNotContains('abertura_ficha_tecnica', $this->codigos($imovel, $this->descricaoBoa()));

        $longa = $this->descricaoBoa(['Uma oportunidade de unir conforto e praticidade.' => str_repeat('Uma oportunidade de unir conforto e praticidade. ', 3)]);
        $this->assertNotContains('abertura_tamanho', $this->codigos($imovel, $longa));

        // Fato da abertura ausente: só aviso, citando o fato.
        $semFinalidadeEVaga = $this->descricaoBoa([', disponível para locação com 1 vaga coberta.' => '.']);
        $this->assertContains('abertura_incompleta', $this->codigosAvisos($imovel, $semFinalidadeEVaga));
        $this->assertSame([], $this->codigosBloqueantes($imovel, $semFinalidadeEVaga));
        $mensagem = collect($this->violacoes($imovel, $semFinalidadeEVaga))->firstWhere('codigo', 'abertura_incompleta')['mensagem'];
        $this->assertStringContainsString('locação', $mensagem);
        $this->assertStringContainsString('1 vaga coberta', $mensagem);
    }

    // ------------------------------------------------------------------
    // Tom comercial
    // ------------------------------------------------------------------

    public static function frasesArtificiais(): array
    {
        return [
            'transforma o cotidiano' => ['um conjunto que transforma o cotidiano em algo mais confortável'],
            'experiência única' => ['uma experiência única de morar'],
            'refúgio urbano' => ['um verdadeiro refúgio urbano'],
            'conforto encontra sofisticação' => ['onde o conforto encontra a praticidade'],
            'desde o primeiro dia' => ['bem resolvido desde o primeiro dia'],
            'compondo um ambiente' => ['compondo um ambiente agradável'],
            'acolhedor' => ['um lar acolhedor'],
        ];
    }

    /** Linguagem comercial ou poética não é fato novo: nunca bloqueia. */
    #[DataProvider('frasesArtificiais')]
    public function test_frases_poeticas_e_genericas_nao_bloqueiam(string $frase): void
    {
        $imovel = $this->staging21();
        $texto = $this->descricaoBoa(['Uma oportunidade de unir conforto e praticidade.' => 'É '.$frase.'.']);

        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
    }

    public function test_pronto_para_morar_so_e_bloqueado_com_contradicao_factual(): void
    {
        $texto = $this->descricaoBoa(['Dispõe ainda de 1 vaga coberta.' => 'Dispõe ainda de 1 vaga coberta e está pronto para morar.']);

        // Reformado, sem o corretor dizer nada: expressão comercial válida.
        $this->assertNotContains('promessa_pronto_para_morar', $this->codigos($this->staging21(), $texto));
        $this->assertNotContains('promessa_pronto_para_morar', $this->codigos($this->staging21(['estado_conservacao' => null]), $texto));

        // Contradição factual: a reformar, ou o corretor diz que está em obras.
        $this->assertContains('promessa_pronto_para_morar', $this->codigosBloqueantes($this->staging21(['estado_conservacao' => 'a_reformar']), $texto));
        $emObras = $this->staging21(['observacoes_corretor' => self::OBSERVACOES_CORRETOR_21.' Imóvel em obras até dezembro.']);
        $this->assertContains('promessa_pronto_para_morar', $this->codigosBloqueantes($emObras, $texto));
    }

    // ------------------------------------------------------------------
    // Condição canônica: staging 21 salvo como Semimobiliado
    // ------------------------------------------------------------------

    public function test_staging_21_pode_ser_salvo_como_semimobiliado(): void
    {
        $imovel = $this->staging21();
        // Antes da revisão: só o booleano legado (mobiliado = 1) — o
        // cadastro fica sem condição e o Prontos não o anuncia como mobiliado.
        $this->assertNull($imovel->fresh()->condicao_mobilia);
        $this->assertNull($imovel->fresh()->mobiliadoParaIntegracao());
        $this->assertContains('mobiliado_semimobiliado', array_column($this->fatos($imovel)['contradicoes'], 'codigo'));

        $this->putJson("/api/imoveis-staging/{$imovel->id}", [
            'corretor_id' => $imovel->corretor_id,
            'tipo_imovel' => 'apartamento',
            'condicao_mobilia' => 'semimobiliado',
        ])->assertOk()->assertJsonPath('condicao_mobilia', 'semimobiliado')->assertJsonPath('mobiliado', false);

        $salvo = $imovel->fresh();
        $this->assertSame('semimobiliado', $salvo->condicao_mobilia);
        $this->assertFalse($salvo->mobiliado);
        $this->assertFalse($salvo->mobiliadoParaIntegracao());
        // Fotos e demais dados intactos.
        $this->assertSame(self::OBSERVACOES_CORRETOR_21, $salvo->observacoes_corretor);
        $this->assertSame(self::OUTROS_FOTOS_21, $salvo->diferenciais_outros_fotos);

        $fatos = $this->fatos($salvo);
        $this->assertSame('semimobiliado', $fatos['imovel']['condicao_mobilia']);
        $codigos = array_column($fatos['contradicoes'], 'codigo');
        $this->assertNotContains('mobiliado_semimobiliado', $codigos);
        $this->assertNotContains('condicao_mobilia_divergente', $codigos);
        $this->assertStringContainsString('Imóvel está Mobiliado?: Marque Não (Semimobiliado)', app(PacoteProntosService::class)->montarTextoCompleto($salvo));
    }

    public function test_descricao_do_staging_21_salvo_como_semimobiliado_e_enviada_como_semimobiliado(): void
    {
        $imovel = $this->staging21(['condicao_mobilia' => 'semimobiliado']);
        $this->fakeIa([$this->descricaoBoa()], $corpos);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame('semimobiliado', $corpos[0]['imovel']['condicao_mobilia']);
        $this->assertFalse($corpos[0]['imovel']['mobiliado']);
        $final = (string) $imovel->fresh()->descricao_gerada;
        $this->assertStringContainsString('semimobiliado', $final);
        $this->assertDoesNotMatchRegularExpression(ConsolidacaoFatosImovelService::PADRAO_MOBILIADO_ISOLADO, $final);
    }

    // ------------------------------------------------------------------
    // Lazer completo: piscina + academia + churrasqueira do condomínio
    // ------------------------------------------------------------------

    public function test_staging_21_sem_academia_confirmada_nao_usa_lazer_completo(): void
    {
        $imovel = $this->staging21();
        $fatos = $this->fatos($imovel);

        // Academia só aparece na nota interna "ATENÇÃO..." — não confirma.
        // "churrasqueira na varanda" (fotos) é da unidade, mas a do
        // condomínio está confirmada pelo corretor.
        $this->assertSame(['piscina' => 'corretor', 'churrasqueira' => 'corretor'], $fatos['lazer_condominio']['confirmados']);
        $this->assertFalse($fatos['permissoes']['mencionar_lazer_completo']);

        // O corretor escreveu "lazer completo": pendência, nunca publicação.
        $pendencia = collect($fatos['contradicoes'])->firstWhere('codigo', 'lazer_completo_sem_confirmacao');
        $this->assertNotNull($pendencia);
        $this->assertStringContainsString('academia', $pendencia['mensagem']);

        $comLazerCompleto = $this->descricaoBoa(['O condomínio tem piscinas e churrasqueira.' => 'O condomínio oferece lazer completo.']);
        $this->assertContains('lazer_completo_sem_base', $this->codigosBloqueantes($imovel, $comLazerCompleto));
        // Listar só as estruturas confirmadas é aceito.
        $this->assertSame([], $this->codigos($imovel, $this->descricaoBoa()));
    }

    public function test_staging_21_com_academia_confirmada_pelo_corretor_pode_usar_lazer_completo(): void
    {
        $imovel = $this->staging21(['observacoes_corretor' => str_replace('Churrasqueira. ', 'Churrasqueira. Academia no condomínio. ', self::OBSERVACOES_CORRETOR_21)]);
        $fatos = $this->fatos($imovel);

        $this->assertTrue($fatos['permissoes']['mencionar_lazer_completo']);
        $this->assertEqualsCanonicalizing(['piscina', 'academia', 'churrasqueira'], array_keys($fatos['lazer_condominio']['confirmados']));
        $comLazerCompleto = $this->descricaoBoa(['O condomínio tem piscinas e churrasqueira.' => 'O condomínio oferece lazer completo.']);
        $this->assertSame([], $this->codigos($imovel, $comLazerCompleto));
    }

    public function test_configuracao_3_dormitorios_sendo_1_suite_e_escrita_corretamente(): void
    {
        $imovel = $this->staging21();

        $this->assertSame(3, $this->fatos($imovel)['imovel']['dormitorios']);
        $this->assertStringContainsString('3 dormitórios, sendo 1 suíte', $this->descricaoBoa());
        // Vírgula e enumeração imperfeitas: pontuação, nunca bloqueio.
        $ruim = $this->descricaoBoa(['O apartamento possui 3 dormitórios, sendo 1 suíte, sala' => 'Com 3 dormitórios, sendo uma suíte, e banheiro, o apartamento tem sala']);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $ruim));
    }

    // ------------------------------------------------------------------
    // Geração: tentativas, escolha da candidata e resultado final
    // ------------------------------------------------------------------

    /**
     * Erro factual (mobiliado, cozinha equipada, "pronto para morar") gera
     * nova tentativa; a primeira descrição válida é publicada mesmo com
     * aviso de linguagem — aviso editorial não pede nova versão.
     */
    /**
     * O texto real do staging 21 (mobiliado, cozinha equipada) é SALVO na
     * única chamada: o corretor vê os pontos e corrige à mão, sem nova
     * chamada à IA; a comodidade inventada impede concluir.
     */
    public function test_texto_real_do_staging_21_e_salvo_e_os_pontos_aparecem_para_o_corretor(): void
    {
        $imovel = $this->staging21();
        $this->fakeIa([self::DESCRICAO_REAL_INCORRETA, $this->descricaoBoa()], $corpos);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $corpos);
        $this->assertSame(self::DESCRICAO_REAL_INCORRETA, $imovel->fresh()->descricao_gerada);
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('A descrição informou uma condição de mobília diferente do cadastro.', $revisao['pontos']);
        $this->assertContains('A descrição informou uma comodidade não confirmada.', $revisao['pontos']);
        $this->assertTrue($revisao['impede_concluir']);

        // Edição manual corrige: pontos refeitos sem nenhuma chamada à IA.
        $this->putJson("/api/imoveis-staging/{$imovel->id}", ['corretor_id' => $imovel->corretor_id, 'tipo_imovel' => 'apartamento', 'descricao_gerada' => $this->descricaoBoa()])->assertOk();
        $this->assertCount(1, $corpos);
    }

    public function test_texto_poetico_valido_e_salvo_sem_revisao(): void
    {
        $imovel = $this->staging21();
        $poetica = $this->descricaoBoa(['Uma oportunidade de unir conforto e praticidade.' => 'Um refúgio urbano.']);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $poetica));

        $this->fakeIa([$poetica, $this->descricaoBoa()], $corpos);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Sem bloqueio objetivo, nenhuma segunda chamada.
        $this->assertCount(1, $corpos);
        $this->assertSame($poetica, $imovel->fresh()->descricao_gerada);
    }

    public function test_descricao_final_e_factual_comercial_e_concisa(): void
    {
        $imovel = $this->staging21();
        $texto = $this->descricaoBoa();

        $this->assertSame([], $this->codigos($imovel, $texto));
        $this->assertLessThanOrEqual(ValidadorDescricaoService::faixaTamanho()['maximo'], mb_strlen($texto));
        // Sem relevância comprovada, o nome do condomínio não é destaque.
        $this->assertStringNotContainsString('Praça Tatuapé', $texto);
    }

    /**
     * Script oficial §3: quartos + vagas + finalidade + "no" bairro, sem
     * nome do condomínio. (O título JÁ salvo de um staging nunca é
     * regenerado — vale para títulos novos.)
     */
    public function test_titulo_deterministico_segue_o_script_e_nunca_tem_o_condominio(): void
    {
        $this->assertSame(
            'Apartamento 82 m², 3 quartos, 1 vaga, locação no Tatuapé',
            app(GeracaoTituloDescricaoService::class)->gerarTitulo($this->staging21())
        );
    }

    public function test_prompt_orienta_mobilia_localizacao_e_lazer_sem_lista_de_proibicoes(): void
    {
        $prompt = file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'));

        // A localização informada pelo corretor agora chega como fato de
        // escopo "localizacao" (fatos_autorizados) — mesma regra factual.
        foreach (['semimobiliado', 'cozinha equipada', 'Distâncias e tempos: só os da pesquisa de entorno ou do corretor', 'mencionar_lazer_completo', 'cite o "nome" apenas quando ele vier preenchido'] as $trecho) {
            $this->assertStringContainsString($trecho, (string) preg_replace('/\s+/u', ' ', $prompt), $trecho);
        }
        // O adaptador não reescreve o script nem volta a ser lista de proibições.
        foreach (['HIERARQUIA COMERCIAL', 'LINGUAGEM PROIBIDA', 'TOM DE VISTORIA', 'destaques_abertura', '220 a 400'] as $trecho) {
            $this->assertStringNotContainsString($trecho, $prompt, $trecho);
        }
        // Limite proporcional, não um número fixo: o adaptador é SUBORDINADO
        // ao script oficial (que vai inteiro no mesmo system prompt). Abaixo
        // de 60% do script ele continua sendo complemento — entrada, limites
        // factuais e estilo — e não um segundo roteiro concorrente.
        $script = file_get_contents(resource_path('prompts/script_oficial_descricao.md'));
        $this->assertLessThan(0.6 * mb_strlen($script), mb_strlen($prompt));
    }
}
