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
 * Script oficial §9 (alteração deliberada): a descrição final tem
 * obrigatoriamente entre 1.800 e 2.500 caracteres — mb_strlen(trim()),
 * contando espaços e títulos das seções. À IA se pede 1.950–2.300, com
 * alvo de ~2.100; o sistema aceita 1.800–2.500.
 *
 * Aqui a faixa é SEMPRE a real (sem IsolaFaixaDeTamanho). Nenhuma chamada
 * real à IA: as respostas são fakes.
 */
class FaixaTamanhoDescricaoTest extends TestCase
{
    use RefreshDatabase;

    private const CTA_INICIO = 'Agende uma visita';

    private const CTA_FIM = 'e conheça o imóvel.';

    private const DESCRICAO_ANTERIOR = "Descrição anterior, já salva.\n\nO IMÓVEL\nTexto anterior.";

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'chave-anthropic-de-teste']);
        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    private function staging(array $atributos = []): ImovelStaging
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
            'metragem' => 45,
            'quartos' => 1,
            'suites' => 1,
            'banheiros' => 1,
            'em_condominio' => true,
            'observacoes_corretor' => 'Piscina, academia e churrasqueira no condomínio.',
            'diferenciais_outros' => ['sacada com vista urbana', 'fechadura eletrônica'],
            'localizacao' => [
                'lat' => -23.54,
                'lng' => -46.57,
                'vias_acesso' => ['Avenida Salim Farah Maluf', 'Rua Tuiuti'],
                'metro' => ['nome' => 'Estação Tatuapé', 'distancia_km' => 0.8],
                'shoppings' => [['nome' => 'Shopping Metrô Tatuapé', 'distancia_km' => 0.9], ['nome' => 'Shopping Boulevard Tatuapé', 'distancia_km' => 1.1]],
                'comercios' => ['padarias' => 12, 'farmacias' => 9, 'mercados' => 6, 'academias' => 4],
                'lazer' => [['nome' => 'Parque Piqueri', 'distancia_km' => 1.4]],
                'educacao' => [['nome' => 'Colégio Agostiniano São José', 'distancia_km' => 0.7]],
            ],
        ], $atributos));
    }

    /** Texto válido em tudo, exceto possivelmente o tamanho; a chamada final é ajustável. */
    private function corpo(): string
    {
        return 'Apartamento com um dormitório em suíte, para locação no Tatuapé, com cozinha americana integrada à sala e sacada com vista urbana. '
            .'A unidade conta com armários planejados e fechadura eletrônica. O condomínio oferece piscina, academia e churrasqueira, reunindo lazer e praticidade em um mesmo endereço do bairro.'
            ."\n\nO IMÓVEL\nA planta reúne sala de estar e jantar, cozinha integrada e dormitório em suíte com armários planejados. "
            .'A sacada tem vista urbana e o acesso conta com fechadura eletrônica.'
            ."\n\nCONDOMÍNIO\nAs áreas comuns incluem piscina, academia e churrasqueira."
            ."\n\nACEITA PET\nMediante consulta ao proprietário."
            ."\n\nVIAS DE ACESSO\nA Avenida Salim Farah Maluf e a Rua Tuiuti ligam o endereço às principais regiões da zona leste. A Estação Tatuapé fica a cerca de 800 metros."
            ."\n\nSHOPPINGS PRÓXIMOS\nShopping Metrô Tatuapé, a 0,9 km, e Shopping Boulevard Tatuapé, a 1,1 km."
            ."\n\nCOMÉRCIOS PRÓXIMOS\nNum raio de 3 km há 12 padarias, 9 farmácias, 6 mercados e 4 academias."
            ."\n\nOPÇÕES DE LAZER\nO Parque Piqueri, a 1,4 km, oferece pista de caminhada e áreas verdes."
            ."\n\nCOLÉGIOS E UNIVERSIDADES\nO Colégio Agostiniano São José está a 0,7 km.";
    }

    /**
     * Mesmo texto válido com exatamente $tamanho caracteres (mb_strlen):
     * o ajuste é feito com espaços dentro da chamada final, que não
     * acrescentam fato nem frase.
     */
    private function descricaoCom(int $tamanho): string
    {
        $fixo = $this->corpo()."\n\n".self::CTA_INICIO.' '.self::CTA_FIM;
        $espacos = $tamanho - mb_strlen($fixo);
        $this->assertGreaterThanOrEqual(0, $espacos, 'texto-base maior que o tamanho pedido');

        $texto = $this->corpo()."\n\n".self::CTA_INICIO.str_repeat(' ', 1 + $espacos).self::CTA_FIM;
        $this->assertSame($tamanho, mb_strlen(trim($texto)));

        return $texto;
    }

    /** @return string[] */
    private function bloqueantes(ImovelStaging $imovel, string $texto): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto)), 'codigo');
    }

    private function respostaIa(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'input' => ['descricao' => $descricao]]], 'stop_reason' => 'tool_use'];
    }

    // ==================================================================
    // Limites exatos no validador
    // ==================================================================

    public static function limites(): array
    {
        return [
            '1.799 rejeitado' => [1799, false],
            '1.800 aceito' => [1800, true],
            '2.100 (alvo) aceito' => [2100, true],
            '2.500 aceito' => [2500, true],
            '2.501 rejeitado' => [2501, false],
        ];
    }

    #[DataProvider('limites')]
    public function test_limites_exatos_da_faixa(int $tamanho, bool $aceito): void
    {
        $imovel = $this->staging();
        $bloqueantes = $this->bloqueantes($imovel, $this->descricaoCom($tamanho));

        if ($aceito) {
            // Aceito = nenhuma violação bloqueante, de nenhuma regra.
            $this->assertSame([], $bloqueantes);
        } else {
            $this->assertSame([ValidadorDescricaoService::CODIGO_TAMANHO], $bloqueantes);
        }
    }

    public function test_parametros_da_faixa(): void
    {
        $this->assertSame(
            ['minimo' => 1800, 'maximo' => 2500, 'alvo' => 2100, 'recomendado_minimo' => 1950, 'recomendado_maximo' => 2300],
            ValidadorDescricaoService::faixaTamanho()
        );
    }

    public function test_acentos_contam_um_caractere_e_bordas_em_branco_nao_contam(): void
    {
        $imovel = $this->staging();

        // 1.800 caracteres acentuados ocupam bem mais de 1.800 bytes.
        $acentuado = $this->descricaoCom(1800);
        $this->assertGreaterThan(1800, strlen($acentuado));
        $this->assertNotContains(ValidadorDescricaoService::CODIGO_TAMANHO, $this->bloqueantes($imovel, $acentuado));
        $this->assertSame(1800, ValidadorDescricaoService::tamanhoDescricao($acentuado));

        // Contagem por bytes rejeitaria; por caracteres, 2.500 é aceito.
        $limite = $this->descricaoCom(2500);
        $this->assertGreaterThan(2500, strlen($limite));
        $this->assertNotContains(ValidadorDescricaoService::CODIGO_TAMANHO, $this->bloqueantes($imovel, $limite));

        // Puramente acentuado: "ç", "ã" e "é" contam 1 cada.
        $this->assertSame(1800, ValidadorDescricaoService::tamanhoDescricao(str_repeat('çãé', 600)));
        $this->assertSame(2501, ValidadorDescricaoService::tamanhoDescricao(str_repeat('ção', 833).'çã'));

        // trim(): espaços e quebras nas bordas não contam (1.799 + bordas continua 1.799).
        $curto = "  \n".$this->descricaoCom(1799)."\n\n   ";
        $this->assertSame(1799, ValidadorDescricaoService::tamanhoDescricao($curto));
        $this->assertContains(ValidadorDescricaoService::CODIGO_TAMANHO, $this->bloqueantes($imovel, $curto));
    }

    public function test_titulos_das_secoes_e_espacos_internos_contam(): void
    {
        $texto = $this->descricaoCom(1800);

        $this->assertStringContainsString("\n\nO IMÓVEL\n", $texto);
        $this->assertSame(1800, ValidadorDescricaoService::tamanhoDescricao($texto));
        $this->assertSame(1800 - mb_strlen("O IMÓVEL\n"), ValidadorDescricaoService::tamanhoDescricao(str_replace("O IMÓVEL\n", '', $texto)));
    }

    public function test_mensagens_de_tamanho_para_a_ia_e_para_o_corretor(): void
    {
        $imovel = $this->staging();

        $curta = collect(app(ValidadorDescricaoService::class)->validar($imovel, $this->descricaoCom(1799)))->firstWhere('codigo', ValidadorDescricaoService::CODIGO_TAMANHO);
        $this->assertStringContainsString('1799 caracteres', $curta['mensagem']);
        $this->assertStringContainsString('1.950 a 2.300', $curta['mensagem']);
        $this->assertStringContainsString('sem acrescentar fato novo', $curta['mensagem']);
        $this->assertSame('A descrição ficou abaixo de 1.800 caracteres.', $curta['resumo']);

        $longa = collect(app(ValidadorDescricaoService::class)->validar($imovel, $this->descricaoCom(2501)))->firstWhere('codigo', ValidadorDescricaoService::CODIGO_TAMANHO);
        $this->assertStringContainsString('2501 caracteres', $longa['mensagem']);
        $this->assertSame('A descrição ultrapassou 2.500 caracteres.', $longa['resumo']);
    }

    // ==================================================================
    // Geração: UMA chamada; fora da faixa é salvo e vira ponto de revisão
    // ==================================================================

    #[DataProvider('limites')]
    public function test_geracao_salva_sempre_e_a_faixa_vira_ponto_que_impede_concluir(int $tamanho, bool $aceito): void
    {
        $imovel = $this->staging(['descricao_gerada' => self::DESCRICAO_ANTERIOR, 'titulo_site' => 'Título anterior']);
        $texto = $this->descricaoCom($tamanho);
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados, $texto) {
            $enviados[] = $request->data();

            return Http::response($this->respostaIa($texto), 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $this->assertCount(1, $enviados, 'uma única chamada automática');
        $this->assertStringContainsString('entre 1.950 e 2.300 caracteres', preg_replace('/\s+/u', ' ', $enviados[0]['system'][1]['text']));
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status, (string) $fresh->descricao_geracao_erro);
        $this->assertSame($tamanho, mb_strlen(trim($fresh->descricao_gerada)));

        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        if ($aceito) {
            $this->assertFalse($revisao['impede_concluir']);
        } else {
            $this->assertTrue($revisao['impede_concluir']);
            $this->assertContains($tamanho < 1800 ? 'A descrição ficou abaixo de 1.800 caracteres.' : 'A descrição ultrapassou 2.500 caracteres.', $revisao['pontos']);
        }
    }

    public function test_prompts_e_script_orientam_a_nova_faixa(): void
    {
        $normalizar = fn (string $t) => (string) preg_replace('/\s+/u', ' ', $t);
        $adaptador = $normalizar(file_get_contents(resource_path('prompts/geracao_titulo_descricao.md')));
        $revisao = $normalizar(file_get_contents(resource_path('prompts/revisao_descricao.md')));
        $script = $normalizar(GeracaoTituloDescricaoService::scriptOficial());

        $this->assertStringContainsString('entre 1.950 e 2.300 caracteres', $adaptador);
        $this->assertStringContainsString('cerca de 2.100', $adaptador);
        $this->assertStringContainsString('entre 1.800 e 2.500 caracteres', $adaptador);
        $this->assertStringContainsString('faixa_recomendada', $revisao);
        $this->assertStringContainsString('entre 1.800 e 2.500 caracteres', $script);
        $this->assertStringContainsString('cerca de 2.100 caracteres', $script);
        $this->assertStringContainsString('1.950 a 2.300', $script);

        // A faixa antiga não sobrevive em nenhum lugar.
        foreach ([$adaptador, $revisao, $script] as $texto) {
            $this->assertStringNotContainsString('1.500 e 2.000', $texto);
            $this->assertStringNotContainsString('1.700', $texto);
        }
    }
}
