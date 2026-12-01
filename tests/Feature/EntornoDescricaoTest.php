<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Validação do ENTORNO pelos dados estruturados (caso real do staging 21,
 * reproduzido aqui sem tocar no banco nem chamar a IA): nomes comparados
 * sem acento, maiúsculas ou pontuação e com abreviações usuais; cada
 * distância comparada com o local a que pertence. Entorno nunca bloqueia:
 * divergência clara vira aviso específico; associação incerta, aviso
 * genérico.
 */
class EntornoDescricaoTest extends TestCase
{
    use RefreshDatabase;

    private function imovel(array $localizacao = []): ImovelStaging
    {
        return ImovelStaging::create([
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
            'vagas' => 1,
            'em_condominio' => true,
            'localizacao' => array_replace([
                'lat' => -23.54,
                'lng' => -46.57,
                'vias_acesso' => ['Av. Reg. Feijó', 'Av. Salim Farah Maluf'],
                'metro' => ['nome' => 'Tatuapé', 'distancia_km' => 0.4],
                'shoppings' => [['nome' => 'Shopping Anália Franco', 'distancia_km' => 2.5]],
                'lazer' => [['nome' => 'Parque Tatuapé', 'distancia_km' => 1.4]],
                'educacao' => [],
                'comercios' => [],
            ], $localizacao),
        ]);
    }

    /** @return array<int, array<string, mixed>> violações da camada de entorno */
    private function entorno(ImovelStaging $imovel, string $texto): array
    {
        return array_values(array_filter(
            app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto),
            fn (array $v) => $v['camada'] === ValidadorDescricaoService::CAMADA_ENTORNO
        ));
    }

    // ------------------------------------------------------------------
    // Nomes de vias: abreviações, acentos, maiúsculas e pontuação
    // ------------------------------------------------------------------

    public function test_avenida_regente_feijo_corresponde_a_av_reg_feijo(): void
    {
        $imovel = $this->imovel();

        $this->assertSame([], $this->entorno($imovel, 'O endereço fica perto da Avenida Regente Feijó e da Avenida Salim Farah Maluf.'));
        $this->assertSame([], $this->entorno($imovel, 'O endereço fica perto da AVENIDA REGENTE FEIJO.'));
    }

    public function test_av_reg_feijo_no_texto_corresponde_a_avenida_regente_feijo_nos_dados(): void
    {
        $imovel = $this->imovel(['vias_acesso' => ['Avenida Regente Feijó']]);

        $this->assertSame([], $this->entorno($imovel, 'O endereço fica perto da Av. Reg. Feijó.'));
    }

    public function test_abreviacao_cap_corresponde_a_capitao(): void
    {
        $imovel = $this->imovel(['vias_acesso' => ['Av. Cap. Pacheco e Chaves']]);

        $this->assertSame([], $this->entorno($imovel, 'O acesso pela Avenida Capitão Pacheco e Chaves é rápido.'));
    }

    public function test_via_que_a_pesquisa_nao_retornou_vira_aviso_com_o_nome(): void
    {
        $avisos = $this->entorno($this->imovel(), 'O endereço fica perto da Avenida Paulista.');

        $this->assertSame(['local_inexistente'], array_column($avisos, 'codigo'));
        $this->assertFalse($avisos[0]['bloqueante']);
        $this->assertSame('Confira o nome da via Avenida Paulista.', $avisos[0]['resumo']);
    }

    // ------------------------------------------------------------------
    // Distâncias: cada uma com o local a que pertence
    // ------------------------------------------------------------------

    public static function distanciasCorretas(): array
    {
        return [
            'Shopping Anália Franco — 2,5 km' => ['O Shopping Anália Franco fica a 2,5 km.'],
            'Shopping Anália Franco — 2.5 km' => ['O Shopping Anália Franco fica a 2.5 km.'],
            'Parque Tatuapé — 1,4 km' => ['O Parque Tatuapé, a 1,4 km, é ótimo para caminhadas.'],
            'Metrô Tatuapé — 0,4 km' => ['O Metrô Tatuapé fica a 0,4 km.'],
            'Metrô Tatuapé — 400 m' => ['O Metrô Tatuapé fica a 400 m.'],
            'Metrô Tatuapé — 400 metros' => ['A estação Tatuapé do Metrô fica a 400 metros.'],
            'vários locais na mesma frase' => ['O Metrô Tatuapé, a 400 m, o Parque Tatuapé, a 1,4 km, e o Shopping Anália Franco, a 2,5 km, ficam próximos.'],
            'distância antes do nome' => ['A 2,5 km fica o Shopping Anália Franco.'],
        ];
    }

    #[DataProvider('distanciasCorretas')]
    public function test_distancia_igual_a_da_pesquisa_nao_gera_aviso(string $frase): void
    {
        $this->assertSame([], $this->entorno($this->imovel(), $frase));
    }

    public static function distanciasErradas(): array
    {
        return [
            'shopping' => ['O Shopping Anália Franco fica a 4 km.', 'Confira a distância informada para o Shopping Anália Franco.'],
            'parque com a distância do metrô' => ['O Parque Tatuapé fica a 0,4 km.', 'Confira a distância informada para o Parque Tatuapé.'],
            'metrô com a distância do parque' => ['O Metrô Tatuapé fica a 1,4 km.', 'Confira a distância informada para o Metrô Tatuapé.'],
        ];
    }

    /** Distância realmente errada, com o local claramente identificado. */
    #[DataProvider('distanciasErradas')]
    public function test_distancia_realmente_errada_e_apontada_com_o_local(string $frase, string $resumo): void
    {
        $avisos = $this->entorno($this->imovel(), $frase);

        $this->assertSame(['distancia_divergente'], array_column($avisos, 'codigo'));
        $this->assertSame($resumo, $avisos[0]['resumo']);
        // Dado de entorno: revisão do corretor, nunca bloqueio nem impedimento.
        $this->assertFalse($avisos[0]['bloqueante']);
        $this->assertFalse($avisos[0]['critica']);
    }

    public function test_distancia_sem_local_associavel_gera_no_maximo_aviso_generico(): void
    {
        $imovel = $this->imovel();

        // "Tatuapé" sozinho é o bairro: não identifica a estação com segurança.
        $avisos = $this->entorno($imovel, 'O apartamento fica no Tatuapé, a 3,7 km do centro expandido.');
        $this->assertSame(['distancia_sem_local'], array_column($avisos, 'codigo'));
        $this->assertSame('Confira a distância de 3,7 km informada na descrição.', $avisos[0]['resumo']);
        $this->assertFalse($avisos[0]['bloqueante']);

        // Valor que existe na pesquisa, mesmo sem local claro: nada a apontar.
        $this->assertSame([], $this->entorno($imovel, 'Tudo fica a cerca de 2,5 km.'));
    }

    public function test_entorno_nunca_entra_nos_bloqueios(): void
    {
        $imovel = $this->imovel();
        $texto = 'Apartamento para locação no Tatuapé. O Shopping Anália Franco fica a 4 km, perto da Avenida Paulista e da Estação Carrão.';

        $violacoes = app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto);
        $entorno = array_filter($violacoes, fn (array $v) => $v['camada'] === ValidadorDescricaoService::CAMADA_ENTORNO);

        $this->assertEqualsCanonicalizing(['distancia_divergente', 'local_inexistente', 'localizacao_inventada'], array_column($entorno, 'codigo'));
        $this->assertSame([], array_column(array_filter($entorno, fn (array $v) => $v['bloqueante'] || $v['critica']), 'codigo'));
    }
}
