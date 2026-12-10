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
 * Regressão com os dados REAIS do staging 18 (segunda rodada): descrição
 * com tom de vistoria, lavabo e "Área de serviço" publicados sem existir,
 * e "Observações úteis" vazando para o pacote público.
 *
 * Nenhuma regra é específica do ID 18 — o staging é só o caso de prova
 * da lógica geral de consolidação, prompt e validação.
 */
class ConsolidacaoEditorialStaging18Test extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    /** Abertura comercial na direção editorial do script oficial para o staging 18. */
    private const ABERTURA_COMERCIAL = 'Imóvel de primeira locação, nunca habitado: seja o primeiro morador deste apartamento novo no Tatuapé, '
        .'pensado para quem busca praticidade sem abrir mão de conforto. A integração entre sala, cozinha americana e sacada deixa os ambientes '
        .'mais agradáveis, e um dormitório em suíte com armário e ar-condicionado garante comodidade. No condomínio, piscina, academia e churrasqueira completam a experiência.';

    private const O_IMOVEL = "O IMÓVEL\nA sala é integrada à cozinha americana e tem acesso à sacada com vista urbana. "
        .'O dormitório é uma suíte com armário embutido e ar-condicionado. O imóvel é novo, em primeira locação, e não possui vaga de garagem.';

    private const CONDOMINIO = "CONDOMÍNIO\nPortaria, piscina no rooftop, academia e churrasqueira estão entre as áreas comuns.";

    private const CTA = 'Agende uma visita e conheça o imóvel.';

    /** Observações visuais reais da análise de fotos do staging 18 (amostra fiel). */
    private const OBSERVACOES_VISUAIS_18 = [
        'sala de estar/lounge com sofá/banco em L na cor caramelo e base branca',
        'parede de destaque em azul escuro com painel ripado branco',
        'sala/estar integrada à cozinha americana com bancada em granito escuro',
        'janelas amplas com esquadria escura e vista para a cidade',
        'ambiente amplo com boa entrada de luz natural',
        'armário embutido visível ao fundo da sala',
        'piso laminado em tom de madeira clara em toda a área social',
        'sacada com esquadria de alumínio preto e guarda-corpo em vidro/grade',
        'ambiente vazio e limpo, sem mobília no espaço principal',
        'porta de entrada com fechadura eletrônica visível',
        'teto com sancas e trilho de spots em preto',
        'paredes em branco com acabamento clean e rodapé branco',
        'sala integrada à sacada por porta de vidro deslizante com esquadria preta',
        'sala com piso em vinílico tom madeira escura',
        'rack suspenso em madeira natural com prateleira superior',
        'banheiro com bancada em madeira, espelho redondo com alça preta e revestimento escuro visíveis ao fundo',
        'ambiente vazio e sem mobília além dos itens planejados, aparentando ser imóvel novo ou recém-entregue',
        'armário embutido de 4 portas com cabideiros, prateleiras e gavetas, em acabamento branco',
        'rack/painel em madeira na sala (foto id=464)',
        'trilho de spots no teto da cozinha (foto id=466)',
        'vista para skyline com prédios ao redor, sugerindo andar elevado',
        "parede com arte gráfica e frase motivacional 'Fit. Fierce. Fabulous.'",
        'equipamentos visíveis incluem torre de musculação, banco regulável e esteiras elétricas (marca Titanium)',
        'piscina de raia em área de cobertura com deck de madeira e piso em porcelanato claro',
        'mesas e cadeiras externas dispostas em corredor coberto com paisagismo lateral',
        'ambiente bem iluminado com luz natural abundante',
    ];

    /** Diferenciais "outros" reais da análise de fotos do staging 18 (amostra fiel). */
    private const OUTROS_FOTOS_18 = [
        'vista para a cidade com múltiplos prédios',
        'iluminação com spots de trilho',
        'piso em madeira laminada/vinílico',
        'sacada/varanda com vista para a cidade',
        'sacada/varanda com guarda-corpo metálico e porta de vidro deslizante',
        'piso vinílico tipo madeira na sala',
        'móvel painel de TV embutido na sala',
        'ar condicionado no quarto',
        'rack suspenso planejado na sala',
        'ar condicionado no quarto (visível na foto id=461)',
        'iluminação com trilho de spots (foto id=466)',
        'academia/fitness no condomínio',
        'iluminação embutida com sancas de LED',
        'salão de festas ou espaço de convivência com mesa alta e cadeiras',
        'TV fixada na parede no espaço de convivência',
        'área de lazer com piscina em rooftop',
        'área externa com mesas e cadeiras',
        'piso em deck de madeira ao redor da piscina',
        'cobertura parcial com estrutura metálica em área comum',
        'balcão com pia na área de lazer',
        'sacada com vista para a cidade',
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
     * Campos reais do staging 18: banheiros não informado, lavabo e
     * "servicos" marcados nos diferenciais (união fala + fotos gravada
     * pela revisão), corretor dizendo "Sem área de serviço", estado novo
     * com o booleano legado reformado = 1.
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
            'estado' => 'SP',
            'metragem' => 36,
            'quartos' => 1,
            'suites' => 1,
            'banheiros' => null,
            'salas' => 1,
            'vagas' => 0,
            'em_condominio' => true,
            'estado_conservacao' => 'novo',
            'reformado' => true,
            'nome_edificio' => 'Edifício Exemplo Praça',
            'diferenciais' => ['armario_embutido', 'portaria', 'lavabo', 'churrasqueira', 'servicos', 'cozinha_americana', 'piscina'],
            'diferenciais_fotos' => ['cozinha_americana', 'armario_embutido', 'portaria', 'servicos', 'piscina', 'churrasqueira'],
            'diferenciais_outros_fotos' => self::OUTROS_FOTOS_18,
            'observacoes_visuais' => self::OBSERVACOES_VISUAIS_18,
            'observacoes_corretor' => 'Imóvel nunca habitado — primeira locação. Sem área de serviço. Possui guarda-roupa embutido (mapeado como armario_embutido).',
            'fotos_analisadas_em' => now(),
        ], $sobrescrever));
    }

    private function descricaoBoa(array $trocas = []): string
    {
        return strtr(
            self::ABERTURA_COMERCIAL."\n\n".self::O_IMOVEL."\n\n".self::CONDOMINIO."\n\nACEITA PET\nMediante consulta ao proprietário.\n\n".self::CTA,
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

    private function respostaIa(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]]];
    }

    /** Gera via API (job assíncrono) e devolve o contexto JSON enviado à IA. */
    private function contextoEnviadoAIa(ImovelStaging $imovel): string
    {
        $enviado = null;
        Http::fake(function ($request) use (&$enviado) {
            $enviado = $request->data()['messages'][0]['content'];

            return Http::response($this->respostaIa($this->descricaoBoa()), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertNotNull($enviado);

        return $enviado;
    }

    // ------------------------------------------------------------------
    // Descrição boa do staging 18
    // ------------------------------------------------------------------

    public function test_descricao_comercial_do_staging_18_e_aprovada_sem_nenhuma_violacao(): void
    {
        $imovel = $this->staging18();
        $abertura = app(ValidadorDescricaoService::class)->estruturar($this->descricaoBoa())['abertura'];

        // Script §4: tipo, finalidade, bairro e dormitórios na abertura;
        // nenhuma faixa de tamanho (§9).
        foreach (['apartamento', 'locação', 'Tatuapé', 'um dormitório'] as $essencial) {
            $this->assertStringContainsString($essencial, $abertura);
        }
        $this->assertSame([], $this->codigos($imovel, $this->descricaoBoa()));
    }

    // ------------------------------------------------------------------
    // Lavabo
    // ------------------------------------------------------------------

    public function test_staging_18_nao_publica_lavabo(): void
    {
        $imovel = $this->staging18();
        $fatos = $this->fatos($imovel);

        // Marcado nos diferenciais, mas banheiros = null: não há como
        // conferir suíte + lavabo — nunca publicável.
        $this->assertFalse($fatos['permissoes']['mencionar_lavabo']);
        $this->assertNotContains('lavabo', array_column($fatos['diferenciais'], 'item'));
        $this->assertTrue(collect($fatos['contradicoes'])->contains('codigo', 'lavabo'));

        $comLavabo = $this->descricaoBoa(['O dormitório é uma suíte com armário embutido' => 'O dormitório é uma suíte com armário embutido, e há lavabo']);
        $this->assertContains('contradicao_lavabo', $this->codigosBloqueantes($imovel, $comLavabo));

        $contexto = json_decode($this->contextoEnviadoAIa($imovel), true);
        $this->assertFalse($contexto['permissoes']['mencionar_lavabo']);
        $this->assertStringNotContainsString('lavabo', json_encode($contexto['fatos_autorizados'], JSON_UNESCAPED_UNICODE));

        // Pendência interna para o corretor confirmar a configuração.
        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertTrue(collect([...$relatorio['alertas'], ...$relatorio['bloqueios']])->contains(fn ($p) => str_contains($p['mensagem'], 'Lavabo')));
    }

    public function test_lavabo_visto_somente_em_foto_nunca_e_publicado_mesmo_com_banheiros_compativeis(): void
    {
        $imovel = $this->staging18([
            'banheiros' => 2,
            'diferenciais' => ['cozinha_americana'],
            'diferenciais_fotos' => ['lavabo'],
            'observacoes_visuais' => ['lavabo com cuba de apoio'],
        ]);

        $this->assertFalse($this->fatos($imovel)['permissoes']['mencionar_lavabo']);
    }

    public function test_lavabo_confirmado_pelo_corretor_pode_ser_publicado(): void
    {
        $imovel = $this->staging18(['observacoes_corretor' => 'Possui lavabo para visitas.']);
        $this->assertTrue($this->fatos($imovel)['permissoes']['mencionar_lavabo']);

        $marcadoCompativel = $this->staging18(['banheiros' => 2]);
        $this->assertTrue($this->fatos($marcadoCompativel)['permissoes']['mencionar_lavabo']);
    }

    public function test_lavabo_negado_pelo_corretor_nunca_e_publicado_e_vira_pendencia_bloqueante_se_marcado(): void
    {
        $imovel = $this->staging18(['banheiros' => 2, 'observacoes_corretor' => 'Não possui lavabo.']);
        $fatos = $this->fatos($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_lavabo']);
        $this->assertTrue(collect($fatos['contradicoes'])->contains(fn ($c) => $c['codigo'] === 'lavabo' && $c['bloqueante']));
    }

    // ------------------------------------------------------------------
    // Ar-condicionado e portaria
    // ------------------------------------------------------------------

    public function test_ar_condicionado_confirmado_pode_ser_publicado(): void
    {
        $imovel = $this->staging18();
        $fatos = $this->fatos($imovel);

        $this->assertTrue($fatos['permissoes']['mencionar_ar_condicionado']);
        $this->assertStringContainsString('ar-condicionado', $this->descricaoBoa());
        $this->assertNotContains('termo_inferido', $this->codigos($imovel, $this->descricaoBoa()));

        // Sem confirmação nenhuma, continua bloqueado.
        $semAr = $this->staging18(['diferenciais_outros_fotos' => ['sacada com vista para a cidade']]);
        $this->assertContains('termo_inferido', $this->codigos($semAr, $this->descricaoBoa()));
    }

    public function test_portaria_confirmada_pode_ser_publicada(): void
    {
        $imovel = $this->staging18();
        $fatos = $this->fatos($imovel);

        $this->assertContains('portaria', array_column($fatos['diferenciais'], 'item'));
        $this->assertStringContainsString('Portaria', $this->descricaoBoa());
        $this->assertSame([], $this->codigosBloqueantes($imovel, $this->descricaoBoa()));
    }

    // ------------------------------------------------------------------
    // Área de serviço x "servicos"
    // ------------------------------------------------------------------

    public function test_imovel_sem_area_de_servico_nao_recebe_esse_diferencial(): void
    {
        $imovel = $this->staging18();
        $fatos = $this->fatos($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_area_servico']);
        $this->assertTrue(collect($fatos['omitir'])->contains(fn ($o) => str_contains($o, 'área de serviço')));
        $this->assertDoesNotMatchRegularExpression('/[aá]rea de servi[cç]o/iu', json_encode([$fatos['diferenciais'], $fatos['diferenciais_outros'], $fatos['observacoes_fotograficas_auxiliares']], JSON_UNESCAPED_UNICODE));

        $comArea = $this->descricaoBoa(["\n\nACEITA PET" => "\n\nDIFERENCIAIS\nÁrea de serviço e fechadura eletrônica.\n\nACEITA PET"]);
        $this->assertContains('contradicao_area_servico', $this->codigosBloqueantes($imovel, $comArea));

        $pacote = app(PacoteProntosService::class)->montarTextoCompleto($imovel->fresh());
        $this->assertStringNotContainsStringIgnoringCase('área de serviço', $pacote);
        $this->assertStringContainsString('Serviços', $pacote);
    }

    public function test_codigo_servicos_nunca_vira_area_de_servico(): void
    {
        $imovel = $this->staging18([
            'diferenciais' => ['servicos'],
            'diferenciais_fotos' => ['servicos'],
            'diferenciais_outros_fotos' => [],
            'observacoes_corretor' => null,
        ]);
        $fatos = $this->fatos($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_area_servico']);
        $this->assertSame([], $fatos['diferenciais'], '"servicos" é o checkbox do Prontos, nunca diferencial publicável.');

        $contexto = $this->contextoEnviadoAIa($imovel);
        $this->assertDoesNotMatchRegularExpression('/[aá]rea de servi[cç]o/iu', $contexto);

        $this->assertStringNotContainsStringIgnoringCase('área de serviço', app(PacoteProntosService::class)->montarTextoCompleto($imovel->fresh()));
    }

    public function test_area_de_servico_confirmada_pelo_corretor_pode_ser_publicada(): void
    {
        $imovel = $this->staging18(['observacoes_corretor' => 'Possui área de serviço separada da cozinha.']);
        $this->assertTrue($this->fatos($imovel)['permissoes']['mencionar_area_servico']);
    }

    // ------------------------------------------------------------------
    // Abertura comercial
    // ------------------------------------------------------------------

    /**
     * Sem hierarquia pré-ordenada (destaques_abertura): a IA recebe os
     * fatos confirmados e escreve a abertura pelo script oficial. Ficha
     * técnica é aviso; acabamento técnico das fotos é bloqueado.
     */
    public function test_abertura_prioriza_apelo_comercial_e_nao_ficha_tecnica(): void
    {
        $imovel = $this->staging18();
        $this->assertArrayNotHasKey('destaques_abertura', $this->fatos($imovel));

        $contexto = json_decode($this->contextoEnviadoAIa($imovel), true);
        $this->assertArrayNotHasKey('destaques_abertura', $contexto);

        // Abertura com cara de ficha técnica e acabamentos vistos nas fotos:
        // estilo, nunca bloqueio.
        $ficha = 'Apartamento com 1 dormitório, 1 suíte, 1 sala no Tatuapé, sacada com porta de vidro deslizante e esquadria em alumínio, '
            .'cozinha americana com bancada em granito e condomínio com piscina, academia e churrasqueira para locação.';
        $texto = $this->descricaoBoa([self::ABERTURA_COMERCIAL => $ficha]);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
    }

    /**
     * O prompt enviado é o script oficial + adaptador técnico: o adaptador
     * só explica os campos e os limites factuais.
     */
    public function test_prompt_oficial_orienta_abertura_comercial_e_selecao_de_evidencias(): void
    {
        $adaptador = file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'));
        $script = file_get_contents(resource_path('prompts/script_oficial_descricao.md'));

        $this->assertStringContainsString('4. Primeiro parágrafo — abertura comercial', $script);
        $this->assertStringContainsString('A IA não deve transformar toda observação visual em afirmação comercial.', $script);
        $this->assertStringContainsString('SCRIPT OFICIAL', $adaptador);
        $this->assertStringContainsString('"permissoes"', $adaptador);
        // Observações das fotos chegam como fatos de origem "fotos (apoio)".
        $this->assertStringContainsString('"fotos (apoio)" só reforça', (string) preg_replace('/\s+/u', ' ', $adaptador));
        $this->assertDoesNotMatchRegularExpression('/220 a 400|destaques_abertura|HIERARQUIA COMERCIAL/u', $adaptador);
    }

    public static function aberturasComVistoria(): array
    {
        return [
            'esquadria' => ['e sacada deixa os ambientes', 'e sacada com esquadria em alumínio deixa os ambientes'],
            'material do piso' => ['deixa os ambientes mais agradáveis', 'com piso laminado deixa os ambientes agradáveis'],
            'porta deslizante' => ['e sacada deixa os ambientes', 'e sacada com porta deslizante deixa os ambientes'],
            'cor do piso' => ['deixa os ambientes mais agradáveis', 'e o piso em tom amadeirado agradam'],
        ];
    }

    /**
     * Acabamento visto nas fotos é fonte válida (script §6): não bloqueia.
     * Só o material do piso em CONFLITO nos dados (laminado x vinílico nas
     * fotos do staging 18) continua bloqueado.
     */
    #[DataProvider('aberturasComVistoria')]
    public function test_acabamento_visto_nas_fotos_nao_bloqueia(string $de, string $para): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricaoBoa([$de => $para]);

        $this->assertNotSame($this->descricaoBoa(), $texto);
        $bloqueantes = $this->codigosBloqueantes($imovel, $texto);
        if (str_contains($para, 'laminado')) {
            $this->assertSame(['contradicao_piso'], $bloqueantes);
        } else {
            $this->assertSame([], $bloqueantes);
        }
    }

    // ------------------------------------------------------------------
    // O IMÓVEL com detalhes técnicos: estilo, não bloqueio
    // ------------------------------------------------------------------

    public function test_o_imovel_com_detalhes_tecnicos_das_fotos_nao_bloqueia(): void
    {
        $imovel = $this->staging18();

        $vistoria = $this->descricaoBoa([
            'O dormitório é uma suíte com armário embutido e ar-condicionado.' => 'A sacada é acessada por porta de vidro deslizante com esquadria em alumínio. '
                .'A sala tem piso em porcelanato claro, rodapé branco e trilho de spots no teto. O dormitório é uma suíte com armário embutido e ar-condicionado.',
        ]);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $vistoria));
    }

    public function test_detalhes_tecnicos_comercialmente_irrelevantes_sao_descartados_da_consolidacao(): void
    {
        $fatos = $this->fatos($this->staging18());
        $textos = [...array_column($fatos['diferenciais_outros'], 'item'), ...$fatos['observacoes_fotograficas_auxiliares']];

        foreach ($textos as $texto) {
            foreach (ConsolidacaoFatosImovelService::PADROES_TECNICOS_IRRELEVANTES as $padrao) {
                $this->assertDoesNotMatchRegularExpression($padrao, $texto, $texto);
            }
        }

        // O que é comercialmente útil continua: ar-condicionado, academia,
        // sacada com vista, piscina no rooftop.
        $outros = implode(' | ', array_column($fatos['diferenciais_outros'], 'item'));
        $this->assertStringContainsString('ar condicionado no quarto', $outros);
        $this->assertStringContainsString('academia', $outros);
        $this->assertStringContainsString('sacada/varanda com vista para a cidade', $outros);

        // Sem repetição do mesmo conceito ("vista", "ar condicionado"...).
        $this->assertSame(1, substr_count($outros, 'ar condicionado'));
        $this->assertLessThanOrEqual(6, count($fatos['observacoes_fotograficas_auxiliares']));
    }

    // ------------------------------------------------------------------
    // Observações fotográficas: só internas
    // ------------------------------------------------------------------

    public function test_observacoes_fotograficas_brutas_nunca_vao_para_a_ia(): void
    {
        $contexto = $this->contextoEnviadoAIa($this->staging18());

        foreach (self::OBSERVACOES_VISUAIS_18 as $observacao) {
            if ($observacao === 'ambiente bem iluminado com luz natural abundante') {
                continue; // única evidência comercial e limpa da amostra
            }
            $this->assertStringNotContainsString($observacao, $contexto);
        }
        foreach (['id=', 'Titanium', 'Fierce', 'sugerindo', 'aparentando', 'esquadria', 'porta de vidro', 'rodapé', 'trilho', 'caramelo', 'azul escuro', 'rack', 'granito', 'Observações úteis'] as $proibido) {
            $this->assertStringNotContainsStringIgnoringCase($proibido, $contexto, $proibido);
        }
    }

    public function test_ids_de_fotos_nunca_aparecem_no_conteudo_publico(): void
    {
        $imovel = $this->staging18();
        $fatos = $this->fatos($imovel);
        $this->assertDoesNotMatchRegularExpression('/\bid\s*=|\bfoto\s*\d/iu', json_encode($fatos['diferenciais_outros'], JSON_UNESCAPED_UNICODE));

        foreach (['(foto id=464)', 'na foto 3', '(id=466)'] as $id) {
            $texto = $this->descricaoBoa(['estão entre as áreas comuns.' => "estão entre as áreas comuns {$id}."]);
            // Identificador técnico no texto = texto quebrado (bloqueia).
            $this->assertContains('texto_quebrado', $this->codigosBloqueantes($imovel, $texto), $id);
        }

        $relatorio = $this->postJson("/api/imoveis-staging/{$imovel->id}/validar")->json();
        $this->assertIsArray($relatorio);
    }

    public function test_trecho_copiado_da_analise_sem_identificador_nao_bloqueia(): void
    {
        $imovel = $this->staging18();

        // Sem ID de foto nem marcação, é só estilo: o corretor pode revisar.
        $copiada = $this->descricaoBoa(['estão entre as áreas comuns.' => 'estão entre as áreas comuns. Há piscina de raia em área de cobertura com deck de madeira e piso em porcelanato claro.']);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $copiada));
    }

    public static function decorativos(): array
    {
        return [
            'marca' => ['academia e churrasqueira', 'academia com esteiras Titanium e churrasqueira'],
            'frase decorativa' => ['estão entre as áreas comuns.', 'estão entre as áreas comuns, com a frase "Fit. Fierce. Fabulous." na academia.'],
            'cor e objeto' => ['estão entre as áreas comuns.', 'estão entre as áreas comuns, com sofá caramelo e paredes em azul escuro.'],
        ];
    }

    /** Marca, frase decorativa, cor e objeto: estilo — nunca bloqueiam. */
    #[DataProvider('decorativos')]
    public function test_marcas_cores_objetos_e_frases_decorativas_nao_bloqueiam(string $de, string $para): void
    {
        $imovel = $this->staging18();
        $texto = $this->descricaoBoa([$de => $para]);
        $this->assertSame([], $this->codigosBloqueantes($imovel, $texto));
        if (str_contains($para, 'Titanium')) {
            $this->assertContains('marca', $this->codigos($imovel, $texto));
        }
    }

    public function test_pacote_de_publicacao_nao_inclui_observacoes_uteis(): void
    {
        $imovel = $this->staging18(['descricao_gerada' => $this->descricaoBoa(), 'titulo_site' => 'Apartamento 36 m², 1 quarto, locação Tatuapé']);

        $texto = app(PacoteProntosService::class)->montarTextoCompleto($imovel->fresh());
        $api = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->assertOk()->json();

        foreach ([$texto, $api['texto_completo'], json_encode($api['relatorio'], JSON_UNESCAPED_UNICODE)] as $publico) {
            $this->assertStringNotContainsString('Observações úteis', $publico);
            $this->assertStringNotContainsString('id=', $publico);
            $this->assertStringNotContainsString('Titanium', $publico);
            $this->assertStringNotContainsString('guarda-roupa embutido (mapeado', $publico, 'nota interna do corretor também não vai ao pacote');
            foreach (self::OBSERVACOES_VISUAIS_18 as $observacao) {
                $this->assertStringNotContainsString($observacao, $publico);
            }
        }
        // A descrição em si continua no pacote.
        $this->assertStringContainsString(self::ABERTURA_COMERCIAL, $texto);
    }

    public function test_relatorio_interno_continua_disponivel_na_tela_recolhido(): void
    {
        $imovel = $this->staging18();

        // A API continua entregando as observações para o relatório interno.
        $this->assertSame(self::OBSERVACOES_VISUAIS_18, $this->getJson("/api/imoveis-staging/{$imovel->id}")->json('observacoes_visuais'));

        $html = $this->get('/asap')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<details class="analise-interna" id="analise-fotografica-interna" hidden>/', $html, 'recolhido por padrão (sem "open")');
        $this->assertDoesNotMatchRegularExpression('/id="lista-analise-fotografica-interna"[^>]*data-field/', $html);
        $this->assertStringContainsString('uso interno (não vai para o anúncio)', $html);
    }

    // ------------------------------------------------------------------
    // Fatos confirmados continuam protegidos + fluxo
    // ------------------------------------------------------------------

    public function test_fatos_confirmados_continuam_protegidos(): void
    {
        $imovel = $this->staging18();

        $this->assertContains('contradicao_quantidade', $this->codigosBloqueantes($imovel, $this->descricaoBoa(['O dormitório é uma suíte' => 'São 2 dormitórios, um deles suíte'])));
        $this->assertContains('contradicao_vaga', $this->codigosBloqueantes($imovel, $this->descricaoBoa(['e não possui vaga de garagem.' => 'e conta com vaga de garagem.'])));
        // Nome cadastrado, sem relevância confirmada: aviso (não é inventado).
        $comNome = $this->descricaoBoa(['estão entre as áreas comuns.' => 'estão entre as áreas comuns do Edifício Exemplo Praça.']);
        $this->assertContains('condominio_sem_relevancia', $this->codigos($imovel, $comNome));
        $this->assertSame([], $this->codigosBloqueantes($imovel, $comNome));
        // Nome que não existe no cadastro: bloqueia.
        $this->assertContains('condominio_inexistente', $this->codigosBloqueantes($imovel, $this->descricaoBoa(['estão entre as áreas comuns.' => 'estão entre as áreas comuns do Edifício Solar das Flores.'])));
        $this->assertContains('metragem_texto', $this->codigos($imovel, $this->descricaoBoa(['deste apartamento novo no Tatuapé' => 'deste apartamento novo de 36 m² no Tatuapé'])));

        // Estado novo é canônico (reformado legado ignorado).
        $this->assertNotContains('estado_novo', $this->codigos($imovel, $this->descricaoBoa()));
        $this->assertContains('estado_reformado', $this->codigos($imovel, $this->descricaoBoa(['apartamento novo no Tatuapé' => 'apartamento reformado no Tatuapé'])));
    }

    public function test_geracao_assincrona_polling_e_edicao_humana_continuam_funcionando(): void
    {
        $imovel = $this->staging18();
        $chamadas = 0;
        Http::fake(function () use (&$chamadas) {
            $chamadas++;

            return Http::response($this->respostaIa($this->descricaoBoa()), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $status = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->assertOk()->json();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        $this->assertSame($this->descricaoBoa(), $imovel->fresh()->descricao_gerada);
        $this->assertStringContainsString(self::ABERTURA_COMERCIAL, json_encode($status, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $chamadas, 'texto válido: só a geração, sem revisão');

        // Edição humana não é sobrescrita por nova geração.
        $humana = $this->descricaoBoa([self::CTA => 'Agende sua visita.']);
        $imovel->update(['descricao_gerada' => $humana]);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertSame(1, $chamadas, 'edição humana: nenhuma chamada nova');
        $this->assertSame($humana, $imovel->fresh()->descricao_gerada);
    }

    public function test_texto_com_tom_de_vistoria_e_salvo_sem_segunda_chamada(): void
    {
        $imovel = $this->staging18();
        $vistoria = $this->descricaoBoa(['e sacada deixa os ambientes' => 'e sacada com porta de vidro deslizante deixa os ambientes']);
        $corpos = [];

        Http::fake(function ($request) use (&$corpos, $vistoria) {
            $corpos[] = json_decode($request->data()['messages'][0]['content'], true);

            return Http::response($this->respostaIa(count($corpos) === 1 ? $vistoria : $this->descricaoBoa()), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $corpos);
        $this->assertSame($vistoria, $imovel->fresh()->descricao_gerada);
    }
}
