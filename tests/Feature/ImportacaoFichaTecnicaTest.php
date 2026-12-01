<?php

namespace Tests\Feature;

use App\Exceptions\FichaTecnicaIlegivelException;
use App\Http\Controllers\ImportarFichaTecnicaController;
use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ImportacaoFichaTecnicaService;
use App\Services\Pdf\LeitorTextoPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\GeraFichaTecnicaPdf;
use Tests\TestCase;

/**
 * Entrada de imóveis por ficha técnica em PDF (formato Lopes Premier):
 * leitura determinística, sem IA nem Google; só preenche a revisão; dados
 * pessoais do proprietário nunca entram em staging, prompts ou logs. Todo
 * HTTP externo é falso: nenhuma chamada real.
 */
class ImportacaoFichaTecnicaTest extends TestCase
{
    use GeraFichaTecnicaPdf;
    use RefreshDatabase;

    private const URL = '/api/importar-ficha-tecnica';

    private const DADOS_PESSOAIS = [
        self::PROPRIETARIO_NOME, 'Exemplo Fictícia', self::PROPRIETARIO_CPF, '12345678909', self::PROPRIETARIO_RG,
        self::PROPRIETARIO_EMAIL, 'maria.exemplo', self::PROPRIETARIO_CELULAR, '91234-5678',
    ];

    /** @var array<int, string> mensagens de log emitidas durante o teste */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'chave-anthropic-de-teste', 'services.google.maps_key' => 'chave-google-de-teste']);
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $evento) {
            $this->logs[] = $evento->message.' '.json_encode($evento->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
    }

    private function enviar(string $conteudo, string $nome = 'ficha.pdf', string $mime = 'application/pdf'): TestResponse
    {
        return $this->post(self::URL, ['ficha' => UploadedFile::fake()->createWithContent($nome, $conteudo)->mimeType($mime)], ['Accept' => 'application/json']);
    }

    private function assertSemDadosPessoais(string $texto, string $onde): void
    {
        foreach (self::DADOS_PESSOAIS as $dado) {
            $this->assertStringNotContainsStringIgnoringCase($dado, $texto, "dado pessoal \"{$dado}\" apareceu em {$onde}");
        }
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    public static function fontes(): array
    {
        return ['fonte simples WinAnsi' => ['winansi'], 'fonte composta Type0/ToUnicode' => ['type0']];
    }

    #[DataProvider('fontes')]
    public function test_upload_de_pdf_valido_preenche_os_principais_campos(string $fonte): void
    {
        $resposta = $this->enviar($this->gerarPdf($this->linhasFichaReferencia(), $fonte))->assertOk();

        $resposta->assertJsonPath('message', ImportarFichaTecnicaController::MENSAGEM_SUCESSO);
        $dados = $resposta->json('dados');

        $this->assertSame('locacao', $dados['negociacao']);
        $this->assertSame('residencial', $dados['utilizacao']);
        $this->assertSame('apartamento', $dados['tipo_imovel']);
        $this->assertSame('Avenida Vereador José Diniz', $dados['logradouro']);
        $this->assertSame('2275', $dados['numero']);
        $this->assertSame('Apto 32', $dados['complemento']);
        $this->assertSame('Brooklin', $dados['bairro']);
        $this->assertSame('São Paulo', $dados['cidade']);
        $this->assertSame('SP', $dados['estado']);
        $this->assertSame('04603-001', $dados['cep']);
        $this->assertEquals(66, $dados['metragem']);
        $this->assertSame(2022, $dados['ano_construcao']);
        $this->assertSame(2, $dados['quartos']);
        $this->assertSame(1, $dados['suites']);
        $this->assertSame(1, $dados['salas']);
        $this->assertSame(1, $dados['vagas']);
        $this->assertSame('coberta', $dados['vagas_cobertura']);
        $this->assertEquals(5200, $dados['valor']);
        $this->assertEquals(1000, $dados['condominio']);
        $this->assertEquals(370, $dados['iptu']);
        $this->assertSame('semimobiliado', $dados['condicao_mobilia']);
        $this->assertEqualsCanonicalizing(['cozinha_americana', 'piscina', 'portaria'], $dados['diferenciais']);

        $obs = $dados['observacoes_corretor'];
        foreach ([
            'Cozinha: americana.', 'Área de serviço: sim.', 'Lavabo: não possui.', 'Dependência de serviço: não possui.',
            'Banheiro de serviço: não possui.', 'Vaga coberta: sim; fixa: sim; presa: sim.', 'Aceita pet: sim.',
            'Imóvel reformado: não.', 'armários, armários planejados, guarda-roupas',
            'Amenidades do condomínio: academia, piscina, espaço gourmet, pet ground, portaria 24 horas, salão de festas.',
        ] as $trecho) {
            $this->assertStringContainsString($trecho, $obs);
        }

        Http::assertNothingSent();
    }

    public function test_arquivo_que_nao_e_pdf_e_rejeitado(): void
    {
        $this->enviar('Apartamento 2 dormitórios', 'ficha.txt', 'text/plain')
            ->assertStatus(422)
            ->assertJsonPath('errors.ficha.0', 'Envie a ficha técnica em formato PDF.');

        // Extensão .pdf, mas conteúdo que não é PDF.
        $this->enviar("PK\x03\x04 planilha disfarçada", 'ficha.pdf', 'application/pdf')->assertStatus(422);

        $this->postJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors('ficha');
        $this->assertSame(0, ImovelStaging::count());
    }

    public function test_pdf_so_de_imagem_pede_preenchimento_manual(): void
    {
        $this->enviar($this->gerarPdfSoImagem())
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Não foi possível ler esta ficha automaticamente. Preencha os dados manualmente.']);

        $this->assertSame(0, ImovelStaging::count());
        Http::assertNothingSent();
        // Caminho previsto (ficha ilegível), não um erro inesperado registrado em log.
        $this->assertSame([], $this->logs);

        $this->expectException(FichaTecnicaIlegivelException::class);
        app(ImportacaoFichaTecnicaService::class)->importar($this->gerarPdfSoImagem());
    }

    public function test_importacao_nao_grava_nada_no_banco(): void
    {
        $this->enviar($this->gerarPdf($this->linhasFichaReferencia()))->assertOk();

        $this->assertSame(0, ImovelStaging::count());
    }

    // ------------------------------------------------------------------
    // Normalização e regras de não dedução
    // ------------------------------------------------------------------

    public function test_banheiro_e_o_total_do_imovel_e_nunca_soma_suites(): void
    {
        $linhas = $this->linhasFichaReferencia(['2' => '3']); // dormitórios 3, banheiros 3
        $dados = $this->enviar($this->gerarPdf($linhas))->assertOk()->json('dados');

        $this->assertSame(3, $dados['quartos']);
        $this->assertSame(1, $dados['suites']);
        $this->assertSame(3, $dados['banheiros'], 'banheiro da ficha é o total: nunca suítes + banheiros');

        $referencia = $this->enviar($this->gerarPdf($this->linhasFichaReferencia()))->json('dados');
        $this->assertSame(2, $referencia['banheiros']);
    }

    public function test_campos_ausentes_na_ficha_ficam_vazios_e_nada_e_deduzido(): void
    {
        $resposta = $this->enviar($this->gerarPdf($this->linhasFichaReferencia()))->assertOk();
        $dados = $resposta->json('dados');

        // Apto 32 não vira andar; ano 2022 não vira "novo"; reformado "Não"
        // não vira "usado"; sem nome de condomínio, bloco ou torre; IPTU
        // sem periodicidade; disponibilidade de visita nunca inventada.
        foreach (['andar', 'nome_edificio', 'estado_conservacao', 'iptu_periodicidade', 'disponibilidade_visita', 'em_condominio', 'chaves', 'area_total', 'iptu_isento', 'condominio_situacao'] as $campo) {
            $this->assertArrayNotHasKey($campo, $dados, "{$campo} não consta na ficha e não pode ser preenchido");
        }
        $this->assertStringNotContainsStringIgnoringCase('bloco', $dados['complemento']);
        // Armários sem cômodo: nada de "armários na cozinha" nem "embutidos".
        $this->assertNotContains('cozinha_mobiliada', $dados['diferenciais']);
        $this->assertNotContains('armario_embutido', $dados['diferenciais']);
        $this->assertStringNotContainsStringIgnoringCase('cozinha com armários', $dados['observacoes_corretor']);
        $this->assertStringNotContainsStringIgnoringCase('mensal', $dados['observacoes_corretor']);
        $this->assertStringNotContainsStringIgnoringCase('anual', $dados['observacoes_corretor']);

        $this->assertEqualsCanonicalizing(['nome_edificio', 'estado_conservacao'], $resposta->json('campos_ausentes'));
    }

    public function test_condominio_vazio_na_ficha_continua_vazio(): void
    {
        $dados = $this->enviar($this->gerarPdf($this->linhasFichaReferencia(['R$ 1.000,00' => ''])))->assertOk()->json('dados');

        $this->assertArrayNotHasKey('condominio', $dados);
        $this->assertEquals(370, $dados['iptu']);
    }

    /** Valores monetários e números no formato brasileiro (e variações). */
    public static function valores(): array
    {
        return [
            'milhar e centavos' => ['R$ 1.234.567,89', 1234567.89],
            'sem centavos' => ['R$ 850', 850.0],
            'só centavos com vírgula' => ['370,50', 370.5],
            'milhar sem centavos' => ['R$ 5.200', 5200.0],
            'formato com ponto decimal' => ['1,000.50', 1000.5],
        ];
    }

    #[DataProvider('valores')]
    public function test_valores_monetarios_sao_normalizados(string $texto, float $esperado): void
    {
        $dados = $this->interpretar([
            [[54, 'Transação'], [200, 'Tipo']],
            [[54, 'Venda'], [200, 'Casa']],
            [[54, 'Valor de venda'], [221, 'Valor do condomínio']],
            [[54, $texto], [221, $texto]],
        ]);

        $this->assertSame('venda', $dados['negociacao']);
        $this->assertSame('casa', $dados['tipo_imovel']);
        $this->assertSame($esperado, $dados['valor']);
        $this->assertSame($esperado, $dados['condominio']);
    }

    public function test_numeros_cep_uf_e_area_sao_normalizados(): void
    {
        $dados = $this->interpretar([
            [[54, 'Área útil (m²)'], [284, 'Ano de construção']],
            [[54, '66,5'], [284, '1890']],
            [[54, 'Bairro'], [179, 'UF'], [300, 'CEP']],
            [[54, 'Moema'], [179, 'sp'], [300, '04603001']],
            [[54, 'Dormitórios'], [158, 'Suítes'], [263, 'Banheiro'], [368, 'Lavabo'], [473, 'Vagas na garagem']],
            [[54, '3'], [158, 'Não possui'], [263, '2'], [368, '1'], [473, 'Não possui']],
        ]);

        $this->assertSame(66.5, $dados['metragem']);
        $this->assertSame(1890, $dados['ano_construcao']);
        $this->assertSame('SP', $dados['estado']);
        $this->assertSame('04603-001', $dados['cep']);
        $this->assertSame(3, $dados['quartos']);
        $this->assertSame(0, $dados['suites']);
        $this->assertSame(2, $dados['banheiros']);
        $this->assertSame(0, $dados['vagas']);
        $this->assertContains('lavabo', $dados['diferenciais']);
    }

    public function test_formato_rotulo_dois_pontos_tambem_e_lido(): void
    {
        $dados = $this->interpretar([
            [[54, 'Tipo: Apartamento']],
            [[54, 'Dormitórios: 2']],
            [[54, 'Valor do aluguel: R$ 3.500,00']],
            [[54, 'CPF: '.self::PROPRIETARIO_CPF]],
        ]);

        $this->assertSame(['tipo_imovel' => 'apartamento', 'quartos' => 2, 'valor' => 3500.0], array_intersect_key($dados, ['tipo_imovel' => 1, 'quartos' => 1, 'valor' => 1]));
        $this->assertSemDadosPessoais(json_encode($dados, JSON_UNESCAPED_UNICODE), 'formato rótulo: valor');
    }

    // ------------------------------------------------------------------
    // Dados pessoais
    // ------------------------------------------------------------------

    public function test_dados_pessoais_nunca_entram_no_staging_nos_prompts_nem_nos_logs(): void
    {
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados) {
            $enviados[] = $request->url().' '.$request->body();

            if (str_contains($request->url(), 'anthropic')) {
                return Http::response(['content' => [['type' => 'tool_use', 'input' => ['descricao' => "Apartamento para locação no Brooklin.\n\nO IMÓVEL\nTexto."]]]], 200);
            }

            return Http::response(['status' => 'ZERO_RESULTS', 'results' => []], 200);
        });

        $importacao = $this->enviar($this->gerarPdf($this->linhasFichaReferencia(), 'type0'))->assertOk();
        $this->assertSemDadosPessoais($importacao->getContent(), 'resposta da importação');

        // Corretor revisa e continua: o rascunho é criado com os dados importados.
        $criado = $this->actingAs(User::factory()->create())->postJson('/api/imoveis-staging', [
            ...$importacao->json('dados'),
            'corretor_id' => User::factory()->create()->id,
        ])->assertCreated();
        $imovel = ImovelStaging::findOrFail($criado->json('id'));
        $this->assertSemDadosPessoais(json_encode($imovel->getAttributes(), JSON_UNESCAPED_UNICODE), 'staging');

        // Geração acionada manualmente depois: o prompt não leva nada pessoal.
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertNotEmpty($enviados);
        foreach ($enviados as $corpo) {
            $this->assertSemDadosPessoais($corpo, 'requisição externa (prompt/pesquisa)');
        }

        $this->assertSemDadosPessoais(implode("\n", $this->logs), 'logs');
        $this->assertSemDadosPessoais(json_encode(ImovelStaging::all()->toArray(), JSON_UNESCAPED_UNICODE), 'banco');
    }

    public function test_leitor_corta_a_secao_do_proprietario_mesmo_com_rotulos_soltos(): void
    {
        $dados = $this->interpretar([
            [[54, 'Bairro']],
            [[54, 'Moema']],
            [[54, 'Dados do proprietário']],
            [[54, 'Bairro']],
            [[54, 'Outro bairro']],
            [[54, self::PROPRIETARIO_EMAIL]],
        ]);

        $this->assertSame(['bairro' => 'Moema'], $dados);
    }

    // ------------------------------------------------------------------
    // Sem fotos e fluxo atual
    // ------------------------------------------------------------------

    public function test_imovel_sem_fotos_e_criado_sem_analise_fotografica_nem_geracao_automatica(): void
    {
        Http::fake();
        $dados = $this->enviar($this->gerarPdf($this->linhasFichaReferencia()))->assertOk()->json('dados');

        $criado = $this->actingAs(User::factory()->create())->postJson('/api/imoveis-staging', [...$dados, 'corretor_id' => User::factory()->create()->id])->assertCreated();

        $imovel = ImovelStaging::findOrFail($criado->json('id'));
        $this->assertSame('rascunho', $imovel->status_propagacao);
        $this->assertSame(0, $imovel->fotos()->count());
        $this->assertNull($imovel->fotos_analisadas_em);
        $this->assertNull($imovel->titulo_site);
        $this->assertNull($imovel->descricao_gerada);
        $this->assertNull($imovel->descricao_geracao_status);
        $this->assertSame(2022, $imovel->ano_construcao);
        $this->assertSame(2, $imovel->banheiros);
        $this->assertSame('semimobiliado', $imovel->condicao_mobilia);
        $this->assertStringContainsString('Aceita pet: sim.', $imovel->observacoes_corretor);
        Http::assertNothingSent();

        // A tela informa "Fotos ainda não adicionadas" (texto vem do helper JS).
        $this->assertStringContainsString('Fotos ainda não adicionadas', (string) file_get_contents(public_path('js/asap-rascunho.js')));
        $this->get('/asap')->assertOk()->assertSee('id="aviso-sem-fotos"', false);
    }

    public function test_tela_inicial_tem_o_botao_e_mantem_a_entrada_atual(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $this->assertStringContainsString('Importar ficha técnica em PDF', $html);
        $this->assertStringContainsString('id="input-ficha-pdf" accept="application/pdf,.pdf"', $html);
        $this->assertStringContainsString('importar-ficha-tecnica"', $html);
        // Entrada por fala/texto continua igual.
        foreach (['id="texto-livre"', 'id="endereco-completo"', 'id="btn-processar"', 'id="btn-revisao-continuar"', 'id="dados-ficha"'] as $trecho) {
            $this->assertStringContainsString($trecho, $html);
        }
        // O botão fica na tela inicial (captura), antes da revisão.
        $this->assertLessThan(strpos($html, 'id="screen-revisao"'), strpos($html, 'id="btn-importar-ficha"'));
    }

    public function test_leitor_de_pdf_devolve_texto_nas_duas_codificacoes(): void
    {
        $leitor = new LeitorTextoPdf;
        foreach (['winansi', 'type0'] as $fonte) {
            $texto = $leitor->extrair($this->gerarPdf([[[54, 'Área útil (m²)'], [284, 'Ano de construção']], [[54, '66'], [284, '2022']]], $fonte));
            $this->assertSame("Área útil (m²) | Ano de construção\n66 | 2022", $texto, $fonte);
        }
    }

    /**
     * @param  array<int, array<int, array{0: float, 1: string}>>  $linhas
     * @return array<string, mixed>
     */
    private function interpretar(array $linhas): array
    {
        $estruturadas = array_map(fn (array $linha) => array_map(fn (array $c) => ['x' => (float) $c[0], 'texto' => $c[1]], $linha), $linhas);

        return app(ImportacaoFichaTecnicaService::class)->interpretar($estruturadas);
    }
}
