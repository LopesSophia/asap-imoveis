<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regras simplificadas da descrição: o ASAP produz um ANÚNCIO, não um
 * laudo. Só bloqueiam erros objetivos (tamanho, números, negociação, tipo,
 * bairro, comodidade sem fonte, nome ou distância fora dos dados, garantia
 * de pet/mobília/condição, texto quebrado); estilo e estrutura são avisos.
 *
 * Faixa de tamanho REAL (1.800–2.500). Google e Anthropic sempre falsos:
 * nenhuma chamada paga.
 */
class RegrasSimplificadasDescricaoTest extends TestCase
{
    use RefreshDatabase;

    private const ANTERIOR = "Descrição anterior, já salva.\n\nO IMÓVEL\nTexto anterior.";

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'chave-anthropic-de-teste']);
        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    /** Dados estruturados com "Metrô: Tatuapé — 0,4 km". */
    private function imovel(array $sobrescrever = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'logradouro' => 'Rua Tuiuti',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'metragem' => 82,
            'quartos' => 3,
            'suites' => 1,
            'banheiros' => 2,
            'vagas' => 2,
            'em_condominio' => true,
            'condicao_mobilia' => 'semimobiliado',
            'observacoes_corretor' => 'Semimobiliado. Armários planejados. Sacada com vista para a cidade. Portaria 24 horas. Piscina, academia e salão de festas no condomínio.',
            'localizacao' => [
                'lat' => -23.54,
                'lng' => -46.57,
                'vias_acesso' => ['Avenida Radial Leste', 'Avenida Salim Farah Maluf'],
                'metro' => ['nome' => 'Tatuapé', 'distancia_km' => 0.4],
                'shoppings' => [['nome' => 'Shopping Metrô Tatuapé', 'distancia_km' => 0.5], ['nome' => 'Shopping Boulevard Tatuapé', 'distancia_km' => 1.1]],
                'comercios' => ['padarias' => 12, 'farmacias' => 9, 'mercados' => 6],
                'lazer' => [['nome' => 'Parque Piqueri', 'distancia_km' => 1.4]],
                'educacao' => [['nome' => 'Colégio Agostiniano São José', 'distancia_km' => 0.7]],
            ],
        ], $sobrescrever));
    }

    /** Anúncio comercial válido, dentro da faixa recomendada. */
    private function descricao(array $trocas = []): string
    {
        $texto = 'Apartamento semimobiliado de 82 m² para locação no Tatuapé, com 3 dormitórios, sendo 1 suíte, e 2 vagas de garagem. '
            .'A cozinha integrada à sala favorece a convivência e a circulação, enquanto a sacada com vista para a cidade amplia o uso social do imóvel. '
            .'Uma opção prática, confortável e bem localizada, a poucos passos do Metrô Tatuapé.'
            ."\n\nO IMÓVEL\n"
            .'A planta é bem distribuída e reúne sala de estar e jantar integrada à cozinha, três dormitórios — um deles suíte — e 2 banheiros no total. '
            .'Os armários planejados oferecem organização e praticidade no dia a dia, e a condição de semimobiliado facilita a mudança. '
            .'A sacada recebe boa iluminação natural e é um espaço agradável para momentos de descanso. '
            .'A suíte garante mais privacidade, e os demais dormitórios se adaptam bem a hóspedes ou a um escritório em casa.'
            ."\n\nCONDOMÍNIO\n"
            .'O condomínio conta com portaria 24 horas, piscina, academia e salão de festas, ampliando as opções de lazer e convivência sem sair de casa. '
            .'A estrutura atende diferentes perfis de moradores, de famílias a quem trabalha em casa e valoriza a praticidade.'
            ."\n\nACEITA PET\nMediante consulta ao proprietário."
            ."\n\nVIAS DE ACESSO\n"
            .'O endereço fica a 0,4 km do Metrô Tatuapé e próximo da Avenida Radial Leste e da Avenida Salim Farah Maluf, o que destaca a mobilidade para diferentes regiões da cidade.'
            ."\n\nSHOPPINGS PRÓXIMOS\n"
            .'O Shopping Metrô Tatuapé, a 0,5 km, e o Shopping Boulevard Tatuapé, a 1,1 km, reúnem lojas, restaurantes e serviços.'
            ."\n\nCOMÉRCIOS PRÓXIMOS\n"
            .'A região tem ampla oferta de comércio, com 12 padarias, 9 farmácias e 6 mercados num raio de 3 km, trazendo praticidade para a rotina. '
            .'Ter tudo isso por perto facilita as compras do dia a dia.'
            ."\n\nOPÇÕES DE LAZER\n"
            .'O Parque Piqueri, a 1,4 km, é uma boa alternativa para caminhadas e atividades ao ar livre, com áreas verdes que complementam a rotina de quem gosta de se exercitar.'
            ."\n\nCOLÉGIOS E UNIVERSIDADES\n"
            .'O Colégio Agostiniano São José fica a 0,7 km, uma comodidade para famílias com crianças em idade escolar.'
            ."\n\nAgende uma visita e conheça pessoalmente este apartamento no Tatuapé.";

        $resultado = strtr($texto, $trocas);
        $this->assertNotSame($trocas === [] ? '' : $texto, $resultado, 'a troca precisa alterar o texto');

        return $resultado;
    }

    /** @return array<int, array<string, mixed>> */
    private function violacoes(ImovelStaging $imovel, string $texto): array
    {
        return app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto);
    }

    /** @return string[] */
    private function bloqueios(ImovelStaging $imovel, string $texto): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $texto)), 'codigo');
    }

    /** @return string[] */
    private function avisos(ImovelStaging $imovel, string $texto): array
    {
        return array_column(ValidadorDescricaoService::avisos($this->violacoes($imovel, $texto)), 'codigo');
    }

    private function resposta(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]], 'stop_reason' => 'tool_use'];
    }

    /**
     * @param  string[]  $respostas  uma por chamada (a última se repete)
     * @return array<int, array<string, mixed>> corpos enviados (por referência)
     */
    private function fakeIa(array $respostas, ?array &$enviados): void
    {
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados, $respostas) {
            $enviados[] = $request->data();

            return Http::response($this->resposta($respostas[min(count($enviados), count($respostas)) - 1]), 200);
        });
    }

    // ==================================================================
    // Texto de referência
    // ==================================================================

    public function test_anuncio_comercial_de_referencia_e_valido_e_esta_na_faixa_recomendada(): void
    {
        $tamanho = ValidadorDescricaoService::tamanhoDescricao($this->descricao());
        $this->assertGreaterThanOrEqual(1950, $tamanho);
        $this->assertLessThanOrEqual(2300, $tamanho);

        $this->assertSame([], $this->bloqueios($this->imovel(), $this->descricao()));
    }

    // ==================================================================
    // Linguagem comercial permitida
    // ==================================================================

    public static function linguagemComercial(): array
    {
        return [
            '"ampliando" não é "amplo"' => ['convivência sem sair de casa.', 'convivência, ampliando o uso das áreas comuns.'],
            '"ampla oferta"' => ['tem ampla oferta de comércio', 'tem ampla oferta de comércio e serviços'],
            '"bem localizado"' => ['Uma opção prática, confortável e bem localizada', 'Um imóvel bem localizado'],
            '"amplo"' => ['A planta é bem distribuída', 'A planta ampla é bem distribuída'],
            '"espaçoso" e "agradável"' => ['é um espaço agradável', 'é um espaço espaçoso e agradável'],
            'benefício de fato verdadeiro' => ['oferecem organização e praticidade no dia a dia', 'oferecem organização, aproveitamento do espaço e praticidade no dia a dia'],
            'portaria como comodidade' => ['O condomínio conta com portaria 24 horas', 'Para mais comodidade, o condomínio conta com portaria 24 horas'],
            'metrô destaca mobilidade' => ['o que destaca a mobilidade', 'o que garante excelente mobilidade'],
        ];
    }

    #[DataProvider('linguagemComercial')]
    public function test_linguagem_comercial_nao_bloqueia(string $de, string $para): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao([$de => $para]);

        $this->assertSame([], $this->bloqueios($imovel, $texto));
        // "ampliando" nunca vira aviso de "amplo".
        $this->assertDoesNotMatchRegularExpression('/ampl/iu', implode(' ', array_column($this->violacoes($imovel, $texto), 'mensagem')));
    }

    // ==================================================================
    // Metrô e entorno pelos dados estruturados
    // ==================================================================

    public static function formasDaEstacao(): array
    {
        return [
            // "Metrô Tatuapé" é a forma do texto-base (teste de referência).
            'metrô Tatuapé' => ['do metrô Tatuapé'],
            'Estação Tatuapé' => ['da Estação Tatuapé'],
            'estação Tatuapé do Metrô' => ['da estação Tatuapé do Metrô'],
            'estação de metrô Tatuapé' => ['da estação de metrô Tatuapé'],
        ];
    }

    #[DataProvider('formasDaEstacao')]
    public function test_estacao_dos_dados_estruturados_e_aceita_em_qualquer_forma(string $forma): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao([
            'a poucos passos do Metrô Tatuapé.' => "a poucos passos {$forma}.",
            'a 0,4 km do Metrô Tatuapé' => "a 0,4 km {$forma}",
        ]);

        $this->assertSame([], $this->bloqueios($imovel, $texto));
    }

    public function test_palavra_metro_generica_nunca_e_nome_de_estacao(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(['a poucos passos do Metrô Tatuapé.' => 'próxima do Metrô, de ônibus e de ciclovias.']);

        $this->assertSame([], $this->bloqueios($imovel, $texto));
    }

    public function test_estacao_diferente_da_pesquisa_vira_aviso_para_o_corretor(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(['a poucos passos do Metrô Tatuapé.' => 'a poucos passos da Estação Carrão.']);

        $this->assertContains('localizacao_inventada', $this->avisos($imovel, $texto));
        $this->assertSame([], $this->bloqueios($imovel, $texto));
        $resumo = collect($this->violacoes($imovel, $texto))->firstWhere('codigo', 'localizacao_inventada')['resumo'];
        $this->assertSame('Confira o nome da estação Carrão.', $resumo);
    }

    public function test_distancia_igual_a_da_pesquisa_e_aceita_e_diferente_vira_aviso(): void
    {
        $imovel = $this->imovel();

        // 0,4 km = 400 metros: mesma distância.
        $this->assertSame([], $this->violacoesEntorno($imovel, $this->descricao(['a 0,4 km do Metrô Tatuapé' => 'a 400 metros do Metrô Tatuapé'])));
        // Distância diferente da pesquisa para o metrô: aviso específico.
        $errada = $this->descricao(['a 0,4 km do Metrô Tatuapé' => 'a 1,2 km do Metrô Tatuapé']);
        $this->assertSame([], $this->bloqueios($imovel, $errada));
        $this->assertContains('Confira a distância informada para o Metrô Tatuapé.', array_column($this->violacoes($imovel, $errada), 'resumo'));
        // Tempo de caminhada que ninguém informou: aviso.
        $this->assertContains('tempo_sem_fonte', $this->avisos($imovel, $this->descricao(['a poucos passos do Metrô Tatuapé.' => 'a 5 minutos a pé do Metrô Tatuapé.'])));
    }

    public function test_estabelecimento_fora_da_pesquisa_vira_aviso(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(['e o Shopping Boulevard Tatuapé, a 1,1 km,' => 'e o Shopping Anália Franco, a 1,1 km,']);

        $this->assertContains('local_inexistente', $this->avisos($imovel, $texto));
        $this->assertSame([], $this->bloqueios($imovel, $texto));
    }

    /** @return array<int, array<string, mixed>> */
    private function violacoesEntorno(ImovelStaging $imovel, string $texto): array
    {
        return array_values(array_filter($this->violacoes($imovel, $texto), fn (array $v) => $v['camada'] === ValidadorDescricaoService::CAMADA_ENTORNO));
    }

    // ==================================================================
    // Estrutura flexível e repetição
    // ==================================================================

    /** @return string[] bloqueios exceto o de tamanho (assunto destes testes é a estrutura) */
    private function bloqueiosSemTamanho(ImovelStaging $imovel, string $texto): array
    {
        return array_values(array_diff($this->bloqueios($imovel, $texto), [ValidadorDescricaoService::CODIGO_TAMANHO]));
    }

    public function test_secao_fora_de_ordem_nao_bloqueia(): void
    {
        $imovel = $this->imovel();
        $petNoFim = $this->descricao([
            "\n\nACEITA PET\nMediante consulta ao proprietário." => '',
            "\n\nAgende uma visita" => "\n\nACEITA PET\nMediante consulta ao proprietário.\n\nAgende uma visita",
        ]);

        $this->assertSame([], $this->bloqueios($imovel, $petNoFim));
        $this->assertContains('ordem_rotulos', $this->avisos($imovel, $petNoFim));
    }

    public static function secoesOpcionais(): array
    {
        return [
            'sem COLÉGIOS E UNIVERSIDADES' => ["\n\nCOLÉGIOS E UNIVERSIDADES\nO Colégio Agostiniano São José fica a 0,7 km, uma comodidade para famílias com crianças em idade escolar.", ''],
            'sem ACEITA PET' => ["\n\nACEITA PET\nMediante consulta ao proprietário.", ''],
            'sem CONDOMÍNIO (texto vira parágrafo)' => ["CONDOMÍNIO\n", ''],
            'entorno agrupado em uma seção' => ["\n\nSHOPPINGS PRÓXIMOS\n", ' '],
            'sem chamada final' => ["\n\nAgende uma visita e conheça pessoalmente este apartamento no Tatuapé.", ''],
        ];
    }

    #[DataProvider('secoesOpcionais')]
    public function test_ausencia_de_secao_opcional_nao_bloqueia(string $de, string $para): void
    {
        $imovel = $this->imovel();
        $this->assertSame([], $this->bloqueiosSemTamanho($imovel, $this->descricao([$de => $para])));
    }

    public function test_repeticao_moderada_gera_no_maximo_aviso(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao([
            "\n\nACEITA PET" => "\n\nDIFERENCIAIS\nA sacada com vista para a cidade é um dos destaques do apartamento.\n\nACEITA PET",
        ]);

        $this->assertSame([], $this->bloqueiosSemTamanho($imovel, $texto));
    }

    public function test_quarto_em_vez_de_dormitorio_e_so_aviso(): void
    {
        $imovel = $this->imovel();
        $texto = $this->descricao(['três dormitórios — um deles suíte —' => 'três quartos — um deles suíte —']);

        $this->assertSame([], $this->bloqueios($imovel, $texto));
        $this->assertContains('quarto', $this->avisos($imovel, $texto));
    }

    // ==================================================================
    // Bloqueios objetivos
    // ==================================================================

    public static function numerosIncorretos(): array
    {
        return [
            'dormitórios' => ['com 3 dormitórios', 'com 4 dormitórios', 'A quantidade de dormitórios está diferente do cadastro.'],
            'suítes' => ['sendo 1 suíte', 'sendo 2 suítes', 'A quantidade de suítes está diferente do cadastro.'],
            'banheiros' => ['e 2 banheiros no total', 'e 3 banheiros no total', 'A quantidade de banheiros está diferente do cadastro.'],
            'vagas' => ['e 2 vagas de garagem', 'e 1 vaga de garagem', 'A quantidade de vagas está diferente do cadastro.'],
            'área' => ['de 82 m²', 'de 95 m²', 'A área informada está diferente do cadastro.'],
        ];
    }

    #[DataProvider('numerosIncorretos')]
    public function test_numero_incorreto_bloqueia_com_motivo_claro(string $de, string $para, string $resumo): void
    {
        $imovel = $this->imovel();
        $violacoes = ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $this->descricao([$de => $para])));

        $this->assertNotSame([], $violacoes);
        $this->assertContains($resumo, array_column($violacoes, 'resumo'));
    }

    public static function dadosCadastraisIncorretos(): array
    {
        return [
            'negociação' => ['para locação no Tatuapé', 'à venda no Tatuapé', 'negociacao_divergente'],
            'tipo' => ['Apartamento semimobiliado de 82 m²', 'Casa semimobiliada de 82 m²', 'tipo_divergente'],
            'bairro' => ['para locação no Tatuapé', 'para locação no Carrão', 'bairro_divergente'],
        ];
    }

    #[DataProvider('dadosCadastraisIncorretos')]
    public function test_negociacao_tipo_ou_bairro_incorretos_bloqueiam(string $de, string $para, string $codigo): void
    {
        $this->assertContains($codigo, $this->bloqueios($this->imovel(), $this->descricao([$de => $para])));
    }

    public static function comodidadesInventadas(): array
    {
        return [
            'churrasqueira' => ['piscina, academia e salão de festas', 'piscina, academia, churrasqueira e salão de festas'],
            'sauna' => ['piscina, academia e salão de festas', 'piscina, academia, sauna e salão de festas'],
            'elevador' => ['A planta é bem distribuída', 'Com acesso por elevador, a planta é bem distribuída'],
            'lazer completo' => ['portaria 24 horas, piscina, academia e salão de festas', 'portaria 24 horas e lazer completo'],
            'cozinha equipada' => ['A cozinha integrada à sala', 'A cozinha equipada e integrada à sala'],
        ];
    }

    #[DataProvider('comodidadesInventadas')]
    public function test_comodidade_inventada_bloqueia(string $de, string $para): void
    {
        $imovel = $this->imovel();
        $violacoes = ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $this->descricao([$de => $para])));

        $this->assertNotSame([], $violacoes);
        $this->assertContains('A descrição informou uma comodidade não confirmada.', array_column($violacoes, 'resumo'));
    }

    public function test_garantias_indevidas_bloqueiam(): void
    {
        $imovel = $this->imovel();

        $this->assertContains('garantia_pet', $this->bloqueios($imovel, $this->descricao(['Mediante consulta ao proprietário.' => 'Aceita pets de pequeno porte.'])));
        $this->assertContains('contradicao_mobiliado', $this->bloqueios($imovel, $this->descricao(['Apartamento semimobiliado de' => 'Apartamento mobiliado de'])));
        $this->assertContains('estado_reformado', $this->bloqueios($imovel, $this->descricao(['Uma opção prática' => 'Recém-reformado, é uma opção prática'])));
    }

    public function test_texto_quebrado_ou_que_nao_e_anuncio_bloqueia(): void
    {
        $imovel = $this->imovel();

        $this->assertContains('texto_quebrado', $this->bloqueios($imovel, $this->descricao(['Agende uma visita e conheça pessoalmente este apartamento no Tatuapé.' => 'Agende uma visita e conheça pessoalmente este apartamento com'])));
        $this->assertContains('texto_quebrado', $this->bloqueios($imovel, $this->descricao(['com 3 dormitórios' => 'com [INSERIR] dormitórios'])));
        $this->assertContains('descricao_vazia', $this->bloqueios($imovel, "  \n "));
    }

    // ==================================================================
    // Fluxo de geração (Anthropic falso)
    // ==================================================================

    public function test_texto_valido_com_avisos_e_salvo_sem_segunda_chamada(): void
    {
        $imovel = $this->imovel();
        $comAvisos = $this->descricao(['três dormitórios — um deles suíte —' => 'três quartos — um deles suíte —']);
        $this->assertNotSame([], $this->avisos($imovel, $comAvisos));

        $this->fakeIa([$comAvisos, $this->descricao()], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $enviados);
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status, (string) $fresh->descricao_geracao_erro);
        $this->assertSame($comAvisos, $fresh->descricao_gerada);
    }

    public function test_texto_com_erro_objetivo_e_salvo_em_uma_chamada_com_o_ponto_de_revisao(): void
    {
        $imovel = $this->imovel(['descricao_gerada' => self::ANTERIOR, 'titulo_site' => 'Título anterior']);
        $comErro = $this->descricao(['e 2 vagas de garagem' => 'e 1 vaga de garagem']);

        $this->fakeIa([$comErro, $this->descricao()], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $this->assertCount(1, $enviados);
        $this->assertSame(1, GeracaoTituloDescricaoService::MAX_CHAMADAS_IA);
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertSame($comErro, $fresh->descricao_gerada);

        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertSame('Descrição gerada. Revise os pontos abaixo antes de concluir.', $revisao['mensagem']);
        $this->assertSame('A quantidade de vagas está diferente do cadastro.', $revisao['pontos'][0]);
        $this->assertTrue($revisao['impede_concluir']);
    }

    public function test_erro_tecnico_preserva_a_descricao_anterior(): void
    {
        $imovel = $this->imovel(['descricao_gerada' => self::ANTERIOR, 'titulo_site' => 'Título anterior']);
        $chamadas = 0;
        Http::fake(function () use (&$chamadas) {
            $chamadas++;

            return Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $this->assertSame(1, $chamadas);
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $fresh->descricao_geracao_status);
        $this->assertSame(self::ANTERIOR, $fresh->descricao_gerada);
        $this->assertSame('Título anterior', $fresh->titulo_site);
        $this->assertStringNotContainsString('Overloaded', (string) $fresh->descricao_geracao_erro);
    }

    public function test_texto_longo_demais_e_salvo_e_informa_o_limite(): void
    {
        $imovel = $this->imovel();
        $longo = $this->descricao(['Agende uma visita' => str_repeat('Venha conhecer este apartamento com calma e atenção. ', 9).'Agende uma visita']);
        $this->assertGreaterThan(2500, ValidadorDescricaoService::tamanhoDescricao($longo));

        $this->fakeIa([$longo], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame($longo, $imovel->fresh()->descricao_gerada);
        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('A descrição ultrapassou 2.500 caracteres.', $revisao['pontos']);
    }
}
