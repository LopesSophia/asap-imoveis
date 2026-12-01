<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\GeracaoTituloDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * As orientações de estilo do adaptador (COMO ESCREVER) chegam
 * integralmente à IA, junto com as regras factuais já aprovadas — e são
 * instruções positivas, não uma nova lista de palavras proibidas.
 */
class OrientacaoEstiloDescricaoTest extends TestCase
{
    use RefreshDatabase;

    /** Trechos da seção COMO ESCREVER (espaços normalizados). */
    private const ORIENTACOES_ESTILO = [
        'COMO ESCREVER',
        'ANÚNCIO imobiliário simples, atraente, natural e comercial',
        'Escreva como um corretor experiente',
        'Linguagem comercial é bem-vinda',
        'Benefícios razoáveis derivados de fatos confirmados são permitidos',
        'prefira "dormitório" a "quarto"',
        'ESTRUTURA (recomendada, flexível)',
        'não é preciso uma seção para cada categoria',
    ];

    /** Regras factuais aprovadas que continuam no mesmo texto. */
    private const REGRAS_FACTUAIS = [
        'entre 1.950 e 2.300 caracteres',
        'só aceita textos entre 1.800 e 2.500 caracteres',
        'semimobiliado (uma palavra)',
        '"Mediante consulta ao proprietário."',
        '"imovel.banheiros" é o TOTAL do imóvel',
        'não acrescente "banheiro social"',
        'vagas exatamente como em "imovel"',
        'só com permissoes.mencionar_lazer_completo',
        'false = não afirme',
        'Distâncias e tempos: só os da pesquisa de entorno ou do corretor',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    private static function normalizar(string $texto): string
    {
        return (string) preg_replace('/\s+/u', ' ', $texto);
    }

    private function adaptador(): string
    {
        return (string) file_get_contents(resource_path('prompts/geracao_titulo_descricao.md'));
    }

    public function test_orientacoes_de_estilo_chegam_integralmente_a_ia(): void
    {
        $imovel = ImovelStaging::create([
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
            'vagas' => 1,
            'em_condominio' => true,
            'condicao_mobilia' => 'semimobiliado',
        ]);

        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados) {
            $enviados[] = $request->data();

            return Http::response(['content' => [['type' => 'tool_use', 'name' => 'gerar_descricao_imovel', 'input' => ['descricao' => 'texto']]], 'stop_reason' => 'tool_use'], 200);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertNotEmpty($enviados);
        $system = $enviados[0]['system'];
        $this->assertCount(2, $system);

        // Byte a byte igual ao arquivo: nada é cortado ou reescrito no envio.
        $this->assertSame($this->adaptador(), $system[1]['text']);

        $enviado = self::normalizar($system[1]['text']);
        foreach ([...self::ORIENTACOES_ESTILO, ...self::REGRAS_FACTUAIS] as $trecho) {
            $this->assertStringContainsString($trecho, $enviado, $trecho);
        }

        // Toda chamada de GERAÇÃO recebe o mesmo adaptador (a revisão usa o
        // prompt de revisão, verificado em FluxoGeracaoRevisaoTest).
        $geracoes = array_filter($enviados, fn (array $d) => $d['tools'][0]['name'] === 'gerar_descricao_imovel');
        $this->assertNotEmpty($geracoes);
        foreach ($geracoes as $dados) {
            $this->assertSame($this->adaptador(), $dados['system'][1]['text']);
        }
    }

    public function test_estilo_vem_antes_dos_dados_e_dos_limites_e_e_positivo(): void
    {
        $adaptador = $this->adaptador();

        // COMO ESCREVER vem antes da entrada, e a entrada antes do que
        // nunca pode ser inventado.
        $this->assertLessThan(strpos($adaptador, 'ENTRADA (JSON)'), strpos($adaptador, 'COMO ESCREVER'));
        $this->assertLessThan(strpos($adaptador, 'O QUE NUNCA PODE SER INVENTADO'), strpos($adaptador, 'ENTRADA (JSON)'));

        // Linguagem comercial liberada — nunca lista de proibição de estilo.
        foreach (['amplo', 'bem localizado', 'ampla oferta'] as $expressao) {
            $this->assertStringContainsString($expressao, self::normalizar($adaptador), $expressao);
        }
        $this->assertStringNotContainsString('frases vazias', $adaptador);

        // O adaptador não carrega fatos de nenhum imóvel real.
        $this->assertDoesNotMatchRegularExpression('/Tatuap|82 m²|Praça/u', $adaptador);
    }
}
