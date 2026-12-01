<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Support\EnderecoTexto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O endereço digitado no campo "Endereço completo do imóvel" chega
 * à revisão mesmo sem a IA, e o texto original fica salvo no rascunho.
 */
class EnderecoInformadoTest extends TestCase
{
    use RefreshDatabase;

    private const ENDERECO = 'Rua Vergueiro, 1000, apto 52, Vila Mariana, São Paulo - SP, CEP 04101-000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'teste']);
        $this->actingAs(User::factory()->create());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function enderecos(): array
    {
        return [
            'completo com CEP' => [self::ENDERECO, ['logradouro' => 'Rua Vergueiro', 'numero' => '1000', 'complemento' => 'apto 52', 'bairro' => 'Vila Mariana', 'cidade' => 'São Paulo', 'estado' => 'SP', 'cep' => '04101-000']],
            'número junto e Cidade/UF' => ['Av. Paulista 1578, Bela Vista, São Paulo/SP 01310-200', ['logradouro' => 'Av. Paulista', 'numero' => '1578', 'bairro' => 'Bela Vista', 'cidade' => 'São Paulo', 'estado' => 'SP', 'cep' => '01310-200']],
            'sem número e dois complementos' => ['Rua das Flores, s/n, Bloco B, Apto 12, Tatuapé, São Paulo, SP', ['logradouro' => 'Rua das Flores', 'numero' => null, 'sem_numero' => true, 'complemento' => 'Bloco B, Apto 12', 'bairro' => 'Tatuapé', 'cidade' => 'São Paulo', 'estado' => 'SP']],
            'separado por hífens' => ['Alameda Santos, 45 - Jardim Paulista - São Paulo - SP', ['logradouro' => 'Alameda Santos', 'numero' => '45', 'bairro' => 'Jardim Paulista', 'cidade' => 'São Paulo', 'estado' => 'SP']],
            'só bairro, sem cidade: não inventa' => ['Rua Itapura, 300, Tatuapé', ['logradouro' => 'Rua Itapura', 'numero' => '300', 'bairro' => 'Tatuapé', 'cidade' => null, 'estado' => null, 'cep' => null]],
            'sem rua' => ['Vila Mariana, São Paulo - SP', ['logradouro' => null, 'bairro' => 'Vila Mariana', 'cidade' => 'São Paulo', 'estado' => 'SP']],
            'CEP sem hífen' => ['Estrada do Campo Limpo, 1234, casa 2, Campo Limpo, São Paulo - SP, 05777001', ['cep' => '05777-001', 'complemento' => 'casa 2']],
            'outra UF' => ['Rua XV de Novembro, 50, Centro, Curitiba - PR', ['cidade' => 'Curitiba', 'estado' => 'PR', 'bairro' => 'Centro']],
        ];
    }

    #[DataProvider('enderecos')]
    public function test_leitura_do_texto(string $texto, array $esperado): void
    {
        $lido = EnderecoTexto::interpretar($texto);

        foreach ($esperado as $campo => $valor) {
            $this->assertSame($valor, $lido[$campo], $campo);
        }
    }

    public function test_ia_indisponivel_ainda_devolve_o_endereco_digitado(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);

        $this->postJson('/api/extrair-endereco', ['texto' => self::ENDERECO])
            ->assertOk()
            ->assertJson([
                'logradouro' => 'Rua Vergueiro', 'numero' => '1000', 'complemento' => 'apto 52', 'bairro' => 'Vila Mariana',
                'cidade' => 'São Paulo', 'estado' => 'SP', 'cep' => '04101-000',
                'origem' => 'texto', 'consulta_indisponivel' => true, 'completo' => false,
                'endereco_informado' => self::ENDERECO,
            ]);
    }

    public function test_resposta_invalida_da_ia_tambem_nao_perde_o_endereco(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'desculpe, não entendi']]], 200)]);

        $this->postJson('/api/extrair-endereco', ['texto' => self::ENDERECO])
            ->assertOk()->assertJsonPath('logradouro', 'Rua Vergueiro')->assertJsonPath('consulta_indisponivel', true);
    }

    public function test_ia_vale_e_campos_que_ela_deixar_vazios_vem_do_texto(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
            'logradouro' => 'Rua Vergueiro', 'numero' => '1000', 'bairro' => 'Vila Mariana', 'cidade' => 'São Paulo',
            'estado' => 'sp', 'cep' => null, 'complemento' => null, 'confianca' => 'alta',
        ])]]], 200)]);

        $this->postJson('/api/extrair-endereco', ['texto' => self::ENDERECO])
            ->assertOk()
            ->assertJson(['cep' => '04101-000', 'complemento' => 'apto 52', 'estado' => 'SP', 'origem' => 'ia', 'consulta_indisponivel' => false, 'completo' => true]);
    }

    public function test_texto_original_fica_salvo_no_rascunho(): void
    {
        $id = $this->postJson('/api/imoveis-staging', ['tipo_imovel' => 'apartamento', 'endereco_informado' => self::ENDERECO, 'logradouro' => 'Rua Vergueiro'])
            ->assertCreated()->json('id');

        $this->assertSame(self::ENDERECO, ImovelStaging::find($id)->endereco_informado);
        $this->getJson("/api/imoveis-staging/{$id}")->assertOk()->assertJsonPath('endereco_informado', self::ENDERECO);

        $this->putJson("/api/imoveis-staging/{$id}", ['tipo_imovel' => 'apartamento', 'endereco_informado' => 'Rua Vergueiro, 1002'])->assertOk();
        $this->assertSame('Rua Vergueiro, 1002', ImovelStaging::find($id)->endereco_informado);
    }

    public function test_tela_tem_logo_titulo_botao_falar_e_campo_de_conferencia(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $this->assertStringContainsString('img/logo-lopes-premier.png', $html);
        $this->assertStringContainsString('class="topo-app"', $html);
        $this->assertStringContainsString('Cadastro de imóvel', $html);
        $this->assertStringContainsString('id="btn-mic"', $html);
        $this->assertStringContainsString('class="icone-mic"', $html);
        $this->assertStringContainsString('id="endereco_informado"', $html);
        $this->assertStringContainsString('id="btn-processar"', $html);
        $this->assertStringContainsString('id="btn-importar-ficha"', $html);
        $this->assertFileExists(public_path('img/logo-lopes-premier.png'));
    }
}
