<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\PacoteProntosService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Condição da mobília canônica (mobiliado / semimobiliado / sem mobília /
 * desconhecida) e a regra definitiva de "lazer completo" (piscina +
 * academia + churrasqueira confirmadas no condomínio).
 */
class CondicaoMobiliaLazerCompletoTest extends TestCase
{
    use RefreshDatabase;

    private function imovel(array $sobrescrever = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'metragem' => 82,
            'quartos' => 3,
            'suites' => 1,
            'banheiros' => 2,
            'vagas' => 1,
            'em_condominio' => true,
            'estado_conservacao' => 'usado',
        ], $sobrescrever));
    }

    private function fatos(ImovelStaging $imovel): array
    {
        return app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());
    }

    /** @return array<int, array{codigo: string, critica: bool, bloqueante: bool}> */
    private function violacoes(ImovelStaging $imovel, string $descricao): array
    {
        return app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao);
    }

    /** @return string[] */
    private function bloqueantes(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes($this->violacoes($imovel, $descricao)), 'codigo');
    }

    /** @return string[] */
    private function criticas(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(array_filter($this->violacoes($imovel, $descricao), fn ($v) => $v['critica']), 'codigo');
    }

    private function descricao(string $abertura, string $condominio = 'Piscina e portaria 24 horas.'): string
    {
        return $abertura."\n\nO IMÓVEL\nO apartamento possui 3 dormitórios, sendo 1 suíte, sala e cozinha.\n\nCONDOMÍNIO\n".$condominio
            ."\n\nACEITA PET\nMediante consulta ao proprietário.\n\nAgende uma visita e conheça o apartamento.";
    }

    /** Resposta da IA de extração usada pelo fake (uma por teste). */
    private array $respostaIa = [];

    private function extrair(string $texto, array $respostaIa): array
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->respostaIa = $respostaIa;
        Http::fake(function ($request) {
            if (isset($request->data()['tools'])) {
                return Http::response(['content' => [['type' => 'tool_use', 'name' => 'extrair_dados_imovel', 'input' => ['tipo_imovel' => 'apartamento', ...$this->respostaIa]]]], 200);
            }

            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ano_construcao' => null])]]], 200);
        });

        return $this->postJson('/api/extrair-imovel', ['texto' => $texto])->assertOk()->json();
    }

    /** PUT com os campos obrigatórios do cadastro. */
    private function salvar(ImovelStaging $imovel, array $dados): TestResponse
    {
        return $this->putJson("/api/imoveis-staging/{$imovel->id}", ['corretor_id' => $imovel->corretor_id, 'tipo_imovel' => $imovel->tipo_imovel, ...$dados]);
    }

    // ==================================================================
    // Interface
    // ==================================================================

    public function test_interface_apresenta_mobiliado_semimobiliado_e_sem_mobilia_num_unico_grupo(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-toggle="condicao_mobilia"[^>]*role="radiogroup"/u', $html);
        preg_match('/<div class="toggle-grupo" data-toggle="condicao_mobilia".*?<\/div>/su', $html, $grupo);
        $this->assertNotEmpty($grupo);
        preg_match_all('/data-valor="([^"]*)"[^>]*>([^<]+)</u', $grupo[0], $opcoes, PREG_SET_ORDER);
        $this->assertSame(
            ['' => 'Não informado', 'mobiliado' => 'Mobiliado', 'semimobiliado' => 'Semimobiliado', 'sem_mobilia' => 'Sem mobília'],
            array_combine(array_column($opcoes, 1), array_column($opcoes, 2))
        );
        // Seleção única (radiogroup) e "Não informado" como estado inicial.
        $this->assertSame(1, substr_count($grupo[0], 'aria-checked="true"'));
        $this->assertStringContainsString('class="toggle-opcao selecionada" data-valor=""', $grupo[0]);
        // O antigo toggle booleano "Mobiliado?" não existe mais.
        $this->assertStringNotContainsString('data-toggle="mobiliado"', $html);
        $this->assertStringContainsString("condicao_mobilia: valorEscolha('condicao_mobilia')", $html);
    }

    // ==================================================================
    // Persistência, restauração e booleano legado
    // ==================================================================

    public function test_selecao_e_persistida_restaurada_e_gera_o_booleano_legado(): void
    {
        $imovel = $this->imovel();

        foreach (['semimobiliado' => false, 'mobiliado' => true, 'sem_mobilia' => false, null => null] as $condicao => $legado) {
            $condicao = $condicao === '' ? null : $condicao;
            $this->salvar($imovel, ['condicao_mobilia' => $condicao])->assertOk();

            $this->getJson("/api/imoveis-staging/{$imovel->id}")
                ->assertOk()
                ->assertJsonPath('condicao_mobilia', $condicao)
                ->assertJsonPath('mobiliado', $legado);
        }
    }

    /**
     * Payload EXATO que a tela envia ao clicar numa opção (capturado do
     * navegador no staging 21): formulário completo + condicao_mobilia,
     * sem o booleano legado, sem título/descrição (não editados).
     */
    private function payloadDaTela(ImovelStaging $imovel, ?string $condicao): array
    {
        return [
            'corretor_id' => $imovel->corretor_id, 'tipo_imovel' => 'apartamento', 'negociacao' => 'locacao', 'utilizacao' => 'residencial',
            'logradouro' => 'Rua Bom Sucesso', 'numero' => '366', 'sem_numero' => false, 'complemento' => 'APTO 56 - Bloco 2',
            'bairro' => 'Tatuapé', 'cidade' => 'São Paulo', 'estado' => 'SP', 'cep' => '03305-000', 'nome_edificio' => 'Praça Tatuapé',
            'metragem' => 82, 'area_total' => null, 'quartos' => 3, 'suites' => 1, 'banheiros' => 1, 'salas' => 1, 'vagas' => 1,
            'vagas_cobertura' => 'coberta', 'valor' => 6300, 'condominio' => 1300, 'iptu' => 390, 'iptu_isento' => false,
            'em_condominio' => true, 'estado_conservacao' => 'reformado', 'condicao_mobilia' => $condicao, 'chaves' => null,
            'diferenciais' => ['armario_embutido', 'portaria', 'cozinha_americana', 'piscina'],
            'observacoes_corretor' => $imovel->observacoes_corretor,
        ];
    }

    public function test_payload_completo_da_tela_salva_cada_condicao_sem_alterar_titulo_descricao_e_fotos(): void
    {
        // Registro antigo como o staging 21: booleano legado = 1, sem condição.
        $imovel = $this->imovel([
            'titulo_site' => 'Apartamento 82 m², 3 quartos, locação Tatuapé',
            'descricao_gerada' => 'Descrição existente que não pode mudar.',
            'descricao_geracao_status' => 'concluida',
            'observacoes_corretor' => 'Semi mobiliado (armários planejados e guarda-roupas).',
        ]);
        DB::table('imovel_stagings')->where('id', $imovel->id)->update(['mobiliado' => true, 'condicao_mobilia' => null]);
        foreach ([1, 2, 3] as $ordem) {
            ImovelStagingFoto::create(['imovel_staging_id' => $imovel->id, 'caminho' => "imoveis/{$imovel->id}/foto{$ordem}.jpg", 'ordem' => $ordem]);
        }
        $fotosAntes = $imovel->fotos()->get(['id', 'caminho', 'ordem'])->toArray();

        foreach (['mobiliado' => true, 'sem_mobilia' => false, 'semimobiliado' => false] as $condicao => $legado) {
            $this->putJson("/api/imoveis-staging/{$imovel->id}", $this->payloadDaTela($imovel, $condicao))
                ->assertOk()
                ->assertJsonPath('id', $imovel->id)
                ->assertJsonPath('condicao_mobilia', $condicao)
                ->assertJsonPath('mobiliado', $legado);

            $salvo = $imovel->fresh();
            $this->assertSame($condicao, $salvo->condicao_mobilia);
            $this->assertSame($legado, $salvo->mobiliado);
            $this->assertSame('Apartamento 82 m², 3 quartos, locação Tatuapé', $salvo->titulo_site);
            $this->assertSame('Descrição existente que não pode mudar.', $salvo->descricao_gerada);
            $this->assertSame($fotosAntes, $salvo->fotos()->get(['id', 'caminho', 'ordem'])->toArray());
        }

        // Reabrir (GET usado pela tela no F5/link) restaura Semimobiliado.
        $this->getJson("/api/imoveis-staging/{$imovel->id}")
            ->assertOk()
            ->assertJsonPath('condicao_mobilia', 'semimobiliado')
            ->assertJsonPath('mobiliado', false)
            ->assertJsonCount(3, 'fotos');
    }

    public function test_tela_mostra_erro_real_e_oferece_nova_tentativa_ao_salvar(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $this->assertStringContainsString('id="btn-salvar-novamente" hidden', $html);
        $this->assertStringContainsString('AsapRascunho.enviarRascunho(', $html);
        $this->assertStringContainsString('AsapRascunho.criarAutosave(', $html);
        // O indicador mudo de antes não existe mais.
        $this->assertStringNotContainsString('alterações ainda não salvas', $html);
    }

    public function test_condicao_invalida_e_rejeitada(): void
    {
        $imovel = $this->imovel();

        $this->salvar($imovel, ['condicao_mobilia' => 'parcial'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('condicao_mobilia');
    }

    public function test_cliente_legado_com_mobiliado_true_nunca_sobrescreve_escolha_humana(): void
    {
        $imovel = $this->imovel(['condicao_mobilia' => 'semimobiliado']);

        $this->salvar($imovel, ['mobiliado' => true])->assertOk();
        $this->assertSame('semimobiliado', $imovel->fresh()->condicao_mobilia);
        $this->assertFalse($imovel->fresh()->mobiliado);

        // Sem condição salva, mobiliado=true legado é interpretado como mobiliado.
        $semCondicao = $this->imovel();
        $this->salvar($semCondicao, ['mobiliado' => true])->assertOk();
        $this->assertSame('mobiliado', $semCondicao->fresh()->condicao_mobilia);

        // mobiliado=false legado NUNCA vira "sem mobília".
        $falso = $this->imovel();
        $this->salvar($falso, ['mobiliado' => false])->assertOk();
        $this->assertNull($falso->fresh()->condicao_mobilia);
    }

    public function test_migracao_legada_converte_true_em_mobiliado_e_mantem_false_desconhecido(): void
    {
        $verdadeiro = $this->imovel();
        $falso = $this->imovel();
        $nulo = $this->imovel();
        $semiNoTexto = $this->imovel(['observacoes_corretor' => 'Semi mobiliado, com armários planejados.']);
        $jaRevisado = $this->imovel(['condicao_mobilia' => 'sem_mobilia']);
        // Estado anterior à migration: só o booleano legado.
        DB::table('imovel_stagings')->whereIn('id', [$verdadeiro->id, $semiNoTexto->id])->update(['mobiliado' => true, 'condicao_mobilia' => null]);
        DB::table('imovel_stagings')->where('id', $falso->id)->update(['mobiliado' => false, 'condicao_mobilia' => null]);
        DB::table('imovel_stagings')->where('id', $jaRevisado->id)->update(['mobiliado' => true]);

        $migracao = require database_path('migrations/2026_11_12_120000_add_condicao_mobilia_to_imovel_stagings_table.php');
        $migracao->preencherCondicaoLegada();

        $this->assertSame('mobiliado', $verdadeiro->fresh()->condicao_mobilia);
        $this->assertNull($falso->fresh()->condicao_mobilia, 'mobiliado=false pode ter sido semimobiliado: fica desconhecido');
        $this->assertFalse($falso->fresh()->mobiliado, 'o booleano legado nunca é apagado');
        $this->assertNull($nulo->fresh()->condicao_mobilia);
        $this->assertNull($semiNoTexto->fresh()->condicao_mobilia, 'texto "semi mobiliado" com mobiliado=true vai para revisão');
        $this->assertTrue($semiNoTexto->fresh()->mobiliado);
        $this->assertSame('sem_mobilia', $jaRevisado->fresh()->condicao_mobilia);

        // Desconhecido nunca é presumido "sem mobília" na consolidação.
        $this->assertNull($this->fatos($falso)['imovel']['condicao_mobilia']);
        $this->assertNull($this->fatos($falso)['imovel']['mobiliado']);
        $this->assertSame('mobiliado', $this->fatos($verdadeiro)['imovel']['condicao_mobilia']);
    }

    // ==================================================================
    // Extração automática
    // ==================================================================

    public static function textosDeMobilia(): array
    {
        return [
            'semimobiliado' => ['Apartamento semimobiliado no Tatuapé.', ['condicao_mobilia' => 'mobiliado'], 'semimobiliado'],
            'semi mobiliado' => ['Apê semi mobiliado, 3 quartos.', ['mobiliado' => true], 'semimobiliado'],
            'semi-mobiliado' => ['Imóvel semi-mobiliado.', ['condicao_mobilia' => null], 'semimobiliado'],
            'parcialmente mobiliado' => ['Está parcialmente mobiliado.', ['condicao_mobilia' => 'mobiliado'], 'semimobiliado'],
            'mobiliado explícito' => ['Apartamento mobiliado, pronto.', ['condicao_mobilia' => null], 'mobiliado'],
            'vem com os móveis' => ['Vem com os móveis da sala.', ['condicao_mobilia' => 'mobiliado'], 'mobiliado'],
            'sem mobília' => ['Imóvel sem mobília.', ['condicao_mobilia' => null], 'sem_mobilia'],
            'apartamento vazio' => ['O apartamento está vazio.', ['condicao_mobilia' => 'mobiliado'], 'sem_mobilia'],
            'só armários planejados' => ['Armários planejados na cozinha.', ['condicao_mobilia' => 'mobiliado'], null],
            'só guarda-roupas' => ['Guarda-roupas em todos os dormitórios.', ['condicao_mobilia' => 'semimobiliado'], null],
            'marcenaria e gabinetes' => ['Gabinetes nos banheiros e marcenaria fixa.', ['mobiliado' => true], null],
        ];
    }

    #[DataProvider('textosDeMobilia')]
    public function test_extracao_distingue_as_tres_condicoes(string $texto, array $respostaIa, ?string $esperada): void
    {
        $dados = $this->extrair($texto, $respostaIa);

        $this->assertSame($esperada, $dados['condicao_mobilia']);
        // O booleano legado nunca sai da extração (é derivado ao salvar).
        $this->assertArrayNotHasKey('mobiliado', $dados);
    }

    public function test_semimobiliado_extraido_e_salvo_nunca_gera_mobiliado_true(): void
    {
        foreach (['Semimobiliado.', 'Semi mobiliado.', 'Parcialmente mobiliado.'] as $texto) {
            $dados = $this->extrair($texto, ['mobiliado' => true]);
            $id = $this->actingAs(User::factory()->create())->postJson('/api/imoveis-staging', ['corretor_id' => User::factory()->create()->id, 'tipo_imovel' => 'apartamento', 'condicao_mobilia' => $dados['condicao_mobilia']])
                ->assertCreated()->json('id');

            $salvo = ImovelStaging::find($id);
            $this->assertSame('semimobiliado', $salvo->condicao_mobilia, $texto);
            $this->assertFalse($salvo->mobiliado, $texto);
        }
    }

    // ==================================================================
    // Hierarquia: escolha humana > texto > fotografia
    // ==================================================================

    public function test_escolha_humana_prevalece_sobre_texto_e_fotografia(): void
    {
        $imovel = $this->imovel([
            'condicao_mobilia' => 'sem_mobilia',
            'observacoes_corretor' => 'Semi mobiliado.',
            'observacoes_visuais' => ['apartamento mobiliado com sofá e mesa de jantar'],
            'diferenciais_outros_fotos' => ['imóvel totalmente mobiliado'],
        ]);
        $fatos = $this->fatos($imovel);

        $this->assertSame('sem_mobilia', $fatos['imovel']['condicao_mobilia']);
        $this->assertFalse($fatos['imovel']['mobiliado']);
        $this->assertFalse($fatos['permissoes']['mencionar_mobiliado']);
        $this->assertFalse($fatos['permissoes']['mencionar_semimobiliado']);
        // Divergência vira pendência para revisão, nunca muda a condição.
        $codigos = array_column($fatos['contradicoes'], 'codigo');
        $this->assertContains('condicao_mobilia_divergente', $codigos);
        $this->assertContains('mobiliado_fotos', $codigos);

        $semi = $this->imovel(['condicao_mobilia' => 'semimobiliado', 'observacoes_visuais' => ['imóvel aparenta estar vazio, sem mobília']]);
        $this->assertSame('semimobiliado', $this->fatos($semi)['imovel']['condicao_mobilia']);
    }

    // ==================================================================
    // Pacote Prontos
    // ==================================================================

    public function test_pacote_prontos_marca_mobiliado_somente_para_imovel_mobiliado(): void
    {
        $esperado = ['mobiliado' => 'Sim', 'semimobiliado' => 'Não', 'sem_mobilia' => 'Não'];
        foreach ($esperado as $condicao => $rotulo) {
            $texto = app(PacoteProntosService::class)->montarSecoes($this->imovel(['condicao_mobilia' => $condicao]))['adicionais'];
            $this->assertStringContainsString("Mobiliado: {$rotulo}\n", $texto, $condicao);
        }
        $semi = app(PacoteProntosService::class)->montarSecoes($this->imovel(['condicao_mobilia' => 'semimobiliado']))['adicionais'];
        $this->assertStringContainsString('Condição da mobília: Semimobiliado', $semi);

        // Registro antigo sem condição revisada, mesmo com o booleano legado
        // marcado (ex.: "semi mobiliado" extraído como mobiliado=true), nunca
        // é anunciado como mobiliado.
        $legado = $this->imovel(['observacoes_corretor' => 'Semi mobiliado.']);
        DB::table('imovel_stagings')->where('id', $legado->id)->update(['mobiliado' => true]);
        $texto = app(PacoteProntosService::class)->montarSecoes($legado->fresh())['adicionais'];
        $this->assertStringContainsString("Mobiliado: —\n", $texto);
        $this->assertStringContainsString('Condição da mobília: Não informada (revisar)', $texto);
        $this->assertStringNotContainsString('Mobiliado: Sim', $texto);
    }

    // ==================================================================
    // Validação da descrição: mobília
    // ==================================================================

    private const ABERTURA = 'Apartamento de 82 m² no Tatuapé, %s com 3 dormitórios, sendo 1 suíte, sala integrada à cozinha e armários planejados. '
        .'O condomínio tem piscina e portaria 24 horas. Uma boa opção para quem procura espaço e praticidade no bairro.';

    public function test_descricao_respeita_exatamente_a_condicao_selecionada(): void
    {
        $semi = $this->imovel(['condicao_mobilia' => 'semimobiliado']);
        $this->assertContains('contradicao_mobiliado', $this->bloqueantes($semi, $this->descricao(sprintf(self::ABERTURA, 'mobiliado,'))));
        $this->assertNotContains('contradicao_semimobiliado', $this->bloqueantes($semi, $this->descricao(sprintf(self::ABERTURA, 'semimobiliado,'))));
        $this->assertNotContains('contradicao_mobiliado', $this->bloqueantes($semi, $this->descricao(sprintf(self::ABERTURA, 'semimobiliado,'))));

        $mobiliado = $this->imovel(['condicao_mobilia' => 'mobiliado']);
        $this->assertContains('contradicao_semimobiliado', $this->bloqueantes($mobiliado, $this->descricao(sprintf(self::ABERTURA, 'semimobiliado,'))));
        $this->assertNotContains('contradicao_mobiliado', $this->bloqueantes($mobiliado, $this->descricao(sprintf(self::ABERTURA, 'mobiliado,'))));

        $vazio = $this->imovel(['condicao_mobilia' => 'sem_mobilia']);
        $this->assertContains('contradicao_semimobiliado', $this->bloqueantes($vazio, $this->descricao(sprintf(self::ABERTURA, 'semimobiliado,'))));
        $this->assertContains('contradicao_mobiliado', $this->bloqueantes($vazio, $this->descricao(sprintf(self::ABERTURA, 'mobiliado,'))));
        $this->assertNotContains('contradicao_mobiliado', $this->bloqueantes($vazio, $this->descricao(sprintf(self::ABERTURA, 'reformado,'))));
    }

    // ==================================================================
    // Lazer completo
    // ==================================================================

    public static function combinacoesDeLazer(): array
    {
        return [
            'piscina + academia, sem churrasqueira' => ['Condomínio com piscina e academia.', false],
            'piscina + churrasqueira, sem academia' => ['Condomínio com piscina e churrasqueira.', false],
            'academia + churrasqueira, sem piscina' => ['Condomínio com academia e churrasqueira.', false],
            'adicionais não substituem academia' => ['Condomínio com piscina, churrasqueira, salão de festas, brinquedoteca, espaço gourmet e playground.', false],
            'academia externa não conta' => ['Condomínio com piscina e churrasqueira. Academia ao lado do prédio.', false],
            'perto de academia não conta' => ['Piscina e churrasqueira no condomínio, perto de academia.', false],
            'churrasqueira na varanda não conta' => ['Condomínio com piscina e academia. Churrasqueira na varanda.', false],
            'sacada gourmet com churrasqueira não conta' => ['Condomínio com piscina e academia. Sacada gourmet com churrasqueira.', false],
            'academia negada' => ['Condomínio com piscina e churrasqueira, não tem academia.', false],
            'os três confirmados' => ['Condomínio com piscina, academia e churrasqueira.', true],
            'piscinas adulto e infantil contam' => ['Piscina adulto e piscina infantil. Academia. Churrasqueira.', true],
            'piscina coberta conta' => ['Piscina coberta, sala de ginástica e espaço churrasco no condomínio.', true],
        ];
    }

    #[DataProvider('combinacoesDeLazer')]
    public function test_lazer_completo_exige_piscina_academia_e_churrasqueira_do_condominio(string $observacoes, bool $permitido): void
    {
        $imovel = $this->imovel(['observacoes_corretor' => $observacoes]);
        $fatos = $this->fatos($imovel);

        $this->assertSame($permitido, $fatos['permissoes']['mencionar_lazer_completo'], $observacoes);
        $this->assertSame($permitido, count(array_intersect(array_keys($fatos['lazer_condominio']['confirmados']), ['piscina', 'academia', 'churrasqueira'])) === 3);

        $descricao = $this->descricao(sprintf(self::ABERTURA, 'reformado,'), 'Lazer completo e portaria 24 horas.');
        if ($permitido) {
            $this->assertNotContains('lazer_completo_sem_base', $this->bloqueantes($imovel, $descricao));
        } else {
            $this->assertContains('lazer_completo_sem_base', $this->criticas($imovel, $descricao));
        }
    }

    public function test_academia_e_churrasqueira_externas_nao_podem_ser_apresentadas_como_do_condominio(): void
    {
        $academiaExterna = $this->imovel(['observacoes_corretor' => 'Condomínio com piscina e churrasqueira. Academia ao lado do prédio.']);
        $fatos = $this->fatos($academiaExterna);
        $this->assertSame(['piscina', 'churrasqueira'], array_keys($fatos['lazer_condominio']['confirmados']));
        $this->assertSame(['academia'], $fatos['lazer_condominio']['externos']);

        $texto = $this->descricao(sprintf(self::ABERTURA, 'reformado,'), 'Piscina, academia e churrasqueira.');
        $this->assertContains('lazer_externo_como_condominio', $this->criticas($academiaExterna, $texto));
        // Listar só o que é do condomínio é aceito.
        $this->assertNotContains('lazer_externo_como_condominio', $this->bloqueantes($academiaExterna, $this->descricao(sprintf(self::ABERTURA, 'reformado,'), 'Piscina e churrasqueira.')));

        $churrasqueiraPrivativa = $this->imovel(['observacoes_corretor' => 'Condomínio com piscina e academia. Churrasqueira na varanda.']);
        $this->assertSame(['churrasqueira'], $this->fatos($churrasqueiraPrivativa)['lazer_condominio']['privativos']);
        $this->assertContains('lazer_externo_como_condominio', $this->criticas($churrasqueiraPrivativa, $texto));
        // Na unidade, a churrasqueira da varanda pode ser citada.
        $naUnidade = str_replace('sala e cozinha.', 'sala, cozinha e varanda com churrasqueira.', $this->descricao(sprintf(self::ABERTURA, 'reformado,'), 'Piscina e academia.'));
        $this->assertNotContains('lazer_externo_como_condominio', $this->bloqueantes($churrasqueiraPrivativa, $naUnidade));
    }

    public function test_lazer_completo_escrito_pelo_corretor_sem_os_tres_itens_vira_pendencia(): void
    {
        $imovel = $this->imovel(['observacoes_corretor' => 'Condomínio com lazer completo. Piscina e churrasqueira.']);
        $fatos = $this->fatos($imovel);

        $this->assertFalse($fatos['permissoes']['mencionar_lazer_completo']);
        $pendencia = collect($fatos['contradicoes'])->firstWhere('codigo', 'lazer_completo_sem_confirmacao');
        $this->assertNotNull($pendencia);
        $this->assertFalse($pendencia['bloqueante']);
        $this->assertStringContainsString('academia', $pendencia['mensagem']);
        $this->assertTrue(collect($fatos['omitir'])->contains(fn ($o) => str_contains($o, 'lazer completo')));
        $this->assertEqualsCanonicalizing(['piscina', 'churrasqueira'], array_keys($fatos['lazer_condominio']['confirmados']));
    }

    public function test_dado_estruturado_confirma_e_foto_de_alta_confianca_confirma_os_tres_itens(): void
    {
        // Estruturado (diferenciais piscina/churrasqueira) + corretor (academia).
        $estruturado = $this->imovel(['diferenciais' => ['piscina', 'churrasqueira'], 'observacoes_corretor' => 'Academia no condomínio.']);
        $fatos = $this->fatos($estruturado);
        $this->assertTrue($fatos['permissoes']['mencionar_lazer_completo']);
        $this->assertSame(['piscina' => 'estruturado', 'academia' => 'corretor', 'churrasqueira' => 'estruturado'], $fatos['lazer_condominio']['confirmados']);

        // Análise fotográfica de ALTA confiança: o item situado na área comum.
        $fotos = $this->imovel(['diferenciais_outros_fotos' => [
            'piscina adulto na área de lazer do condomínio',
            'academia do condomínio com esteiras e bicicletas',
            'churrasqueira na área comum do condomínio',
        ]]);
        $fatos = $this->fatos($fotos);
        $this->assertTrue($fatos['permissoes']['mencionar_lazer_completo']);
        $this->assertSame(['piscina' => 'fotos', 'academia' => 'fotos', 'churrasqueira' => 'fotos'], $fatos['lazer_condominio']['confirmados']);

        // Foto incerta ou sem situar o item na área comum não confirma.
        $incerta = $this->imovel(['diferenciais_outros_fotos' => [
            'piscina adulto na área de lazer do condomínio',
            'possível academia no condomínio',
            'churrasqueira na área comum do condomínio',
        ]]);
        $this->assertFalse($this->fatos($incerta)['permissoes']['mencionar_lazer_completo']);
        $semAreaComum = $this->imovel(['diferenciais_fotos' => ['piscina', 'churrasqueira'], 'diferenciais_outros_fotos' => ['academia com esteiras']]);
        $this->assertFalse($this->fatos($semAreaComum)['permissoes']['mencionar_lazer_completo']);
    }

    public function test_churrasqueira_marcada_por_eco_das_fotos_na_varanda_nao_vira_estrutura_do_condominio(): void
    {
        // Caso real do staging 21: a tela gravou nos diferenciais a união
        // fala + fotos, e a única evidência da churrasqueira é a varanda.
        $dadosReais = [
            'diferenciais' => ['armario_embutido', 'cozinha_mobiliada', 'portaria', 'churrasqueira', 'cozinha_americana', 'piscina'],
            'diferenciais_fotos' => ['cozinha_americana', 'cozinha_mobiliada', 'armario_embutido', 'churrasqueira'],
            'diferenciais_outros_fotos' => ['churrasqueira embutida com coifa preta na varanda', 'churrasqueira na varanda'],
            'observacoes_corretor' => 'Semi mobiliado (armários planejados e guarda-roupas). Piscina adulto e piscina infantil. Salão de festas.',
        ];
        $imovel = $this->imovel($dadosReais);
        $fatos = $this->fatos($imovel);

        $this->assertSame(['piscina' => 'corretor'], $fatos['lazer_condominio']['confirmados']);
        $this->assertSame(['churrasqueira'], $fatos['lazer_condominio']['privativos']);
        $this->assertFalse($fatos['permissoes']['mencionar_lazer_completo']);
        $this->assertArrayNotHasKey('churrasqueira', $fatos['lazer_condominio']['confirmados']);
        $this->assertTrue(collect($fatos['omitir'])->contains(fn ($o) => str_starts_with($o, 'churrasqueira no condomínio')));

        $texto = $this->descricao(sprintf(self::ABERTURA, 'semimobiliado,'), 'Piscina, churrasqueira e salão de festas.');
        $this->assertContains('lazer_externo_como_condominio', $this->criticas($imovel, $texto));

        // Confirmação textual do corretor continua valendo.
        $confirmado = $this->imovel([...$dadosReais, 'observacoes_corretor' => $dadosReais['observacoes_corretor'].' Churrasqueira no condomínio.']);
        $this->assertSame(['piscina' => 'corretor', 'churrasqueira' => 'corretor'], $this->fatos($confirmado)['lazer_condominio']['confirmados']);

        // Marcação estruturada sem eco das fotos continua confirmando.
        $semFotos = $this->imovel(['diferenciais' => ['churrasqueira'], 'observacoes_corretor' => 'Piscina.']);
        $this->assertSame('estruturado', $this->fatos($semFotos)['lazer_condominio']['confirmados']['churrasqueira'] ?? null);
    }

    public function test_imovel_fora_de_condominio_nunca_tem_lazer_completo(): void
    {
        $casa = $this->imovel(['em_condominio' => false, 'tipo_imovel' => 'casa', 'observacoes_corretor' => 'Piscina, academia e churrasqueira.']);

        $this->assertFalse($this->fatos($casa)['permissoes']['mencionar_lazer_completo']);
    }
}
