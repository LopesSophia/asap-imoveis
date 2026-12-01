<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regra global: "banheiros" é o TOTAL de banheiros do imóvel e já inclui
 * o(s) da(s) suíte(s). Nunca somar suites + banheiros. Banheiro social,
 * adicional ou segundo banheiro só quando banheiros > suites — ou, sem
 * total cadastrado, com citação explícita do corretor.
 */
class InterpretacaoBanheirosSuitesTest extends TestCase
{
    use RefreshDatabase;

    private function imovel(?int $quartos, ?int $suites, ?int $banheiros, string $observacoes = 'Semimobiliado. Piscina no condomínio.'): ImovelStaging
    {
        return ImovelStaging::create([
            'corretor_id' => User::factory()->create()->id,
            'status_propagacao' => 'rascunho',
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'logradouro' => 'Rua Itapura',
            'numero' => '1000',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'metragem' => 82,
            'quartos' => $quartos,
            'suites' => $suites,
            'banheiros' => $banheiros,
            'vagas' => 1,
            'em_condominio' => true,
            'condicao_mobilia' => 'semimobiliado',
            'observacoes_corretor' => $observacoes,
        ]);
    }

    private function descricao(int $quartos, int $suites, string $extra = ''): string
    {
        $config = "{$quartos} dormitórios".($suites > 0 ? ", sendo {$suites} ".($suites > 1 ? 'suítes' : 'suíte') : '');

        return "Apartamento semimobiliado de 82 m² para locação no Tatuapé, com {$config} e 1 vaga. O condomínio tem piscina.\n\n"
            ."O IMÓVEL\nSão {$config}, sala e cozinha{$extra}. Dispõe de 1 vaga.\n\n"
            ."CONDOMÍNIO\nPiscina.\n\nACEITA PET\nMediante consulta ao proprietário.\n\nAgende uma visita e conheça o imóvel.";
    }

    /** @return string[] */
    private function codigos(ImovelStaging $imovel, string $descricao): array
    {
        return array_column(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $descricao), 'codigo');
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: bool}> */
    public static function configuracoes(): array
    {
        // [quartos, suites, banheiros (total), pode citar banheiro além das suítes]
        return [
            'staging 21: 3 dorm, 1 suíte, 1 banheiro' => [3, 1, 1, false],
            '1 dorm, 1 suíte, 1 banheiro' => [1, 1, 1, false],
            '2 dorm, 1 suíte, 2 banheiros' => [2, 1, 2, true],
            '3 dorm, 2 suítes, 2 banheiros' => [3, 2, 2, false],
            '3 dorm, 2 suítes, 3 banheiros' => [3, 2, 3, true],
            '4 dorm, 3 suítes, 3 banheiros' => [4, 3, 3, false],
            '4 dorm, 3 suítes, 5 banheiros' => [4, 3, 5, true],
            '2 dorm, sem suíte, 1 banheiro' => [2, 0, 1, true],
        ];
    }

    #[DataProvider('configuracoes')]
    public function test_banheiros_e_o_total_e_inclui_os_das_suites(int $quartos, int $suites, int $banheiros, bool $podeCitar): void
    {
        $imovel = $this->imovel($quartos, $suites, $banheiros);
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        // O total chega à IA como cadastrado — nunca somado às suítes.
        $this->assertSame($banheiros, $fatos['imovel']['banheiros']);
        $this->assertSame($suites, $fatos['imovel']['suites']);
        $this->assertSame($podeCitar, $fatos['permissoes']['mencionar_banheiro_alem_suites']);

        // Sem citação do corretor não há conflito: nada vai para "omitir".
        $this->assertSame([], array_values(array_filter($fatos['omitir'], fn (string $o) => str_contains($o, 'banheiro'))));

        foreach ([', além de banheiro social', ' e banheiro adicional', ' e um segundo banheiro'] as $extra) {
            $codigos = $this->codigos($imovel, $this->descricao($quartos, $suites, $extra));
            $this->assertSame(! $podeCitar, in_array('banheiro_sem_confirmacao', $codigos, true), $extra);
        }
    }

    #[DataProvider('configuracoes')]
    public function test_descricao_sem_quantidade_de_banheiros_e_aceita(int $quartos, int $suites, int $banheiros): void
    {
        $imovel = $this->imovel($quartos, $suites, $banheiros);
        $codigos = $this->codigos($imovel, $this->descricao($quartos, $suites));

        // Citar banheiros não é obrigatório: nada sobre banheiro é cobrado.
        $this->assertNotContains('banheiro_sem_confirmacao', $codigos);
        $this->assertNotContains('contradicao_quantidade', $codigos);
        $this->assertSame([], array_filter($codigos, fn (string $c) => str_contains($c, 'banheiro')));
    }

    public function test_quantidade_igual_ao_total_cadastrado_e_aceita_e_divergente_bloqueia(): void
    {
        // 2 suítes e 2 banheiros: "2 banheiros" é verdadeiro (os das suítes).
        $duasSuites = $this->imovel(3, 2, 2);
        $this->assertNotContains('banheiro_sem_confirmacao', $this->codigos($duasSuites, $this->descricao(3, 2, ' e 2 banheiros')));

        // Staging 21 (1 suíte, 1 banheiro): "2 banheiros" soma suíte + banheiro.
        $staging21 = $this->imovel(3, 1, 1);
        $codigos = $this->codigos($staging21, $this->descricao(3, 1, ' e 2 banheiros'));
        $this->assertContains('banheiro_sem_confirmacao', $codigos);
        $this->assertContains('contradicao_quantidade', $codigos);
    }

    public function test_corretor_nao_contraria_o_total_cadastrado(): void
    {
        $imovel = $this->imovel(3, 1, 1, 'Semimobiliado. Banheiro social reformado. Piscina no condomínio.');
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        $this->assertFalse($fatos['permissoes']['mencionar_banheiro_alem_suites']);
        $contradicao = collect($fatos['contradicoes'])->firstWhere('codigo', 'banheiro_alem_suites_observacao');
        $this->assertNotNull($contradicao);
        $this->assertFalse($contradicao['bloqueante']);
        $this->assertSame('banheiros', $contradicao['campo']);
        $this->assertStringContainsString('o total de banheiros (1) já inclui', implode("\n", $fatos['omitir']));

        $this->assertContains('banheiro_sem_confirmacao', $this->codigos($imovel, $this->descricao(3, 1, ' e banheiro social')));
    }

    public function test_sem_total_cadastrado_so_a_citacao_explicita_do_corretor_permite(): void
    {
        $semCitacao = $this->imovel(3, 1, null);
        $this->assertContains('banheiro_sem_confirmacao', $this->codigos($semCitacao, $this->descricao(3, 1, ' e banheiro social')));
        $this->assertContains('banheiro_sem_confirmacao', $this->codigos($semCitacao, $this->descricao(3, 1, ' e 2 banheiros')));

        $comCitacao = $this->imovel(3, 1, null, 'Semimobiliado. Banheiro social com box. Piscina no condomínio.');
        $this->assertNotContains('banheiro_sem_confirmacao', $this->codigos($comCitacao, $this->descricao(3, 1, ' e banheiro social')));

        $negado = $this->imovel(3, 1, null, 'Semimobiliado. Não possui banheiro social. Piscina no condomínio.');
        $this->assertContains('banheiro_sem_confirmacao', $this->codigos($negado, $this->descricao(3, 1, ' e banheiro social')));
    }

    public function test_adaptador_define_banheiros_como_total(): void
    {
        $adaptador = (string) preg_replace('/\s+/u', ' ', file_get_contents(resource_path('prompts/geracao_titulo_descricao.md')));

        $this->assertStringContainsString('"imovel.banheiros" é o TOTAL do imóvel', $adaptador);
        $this->assertStringContainsString('nunca some suítes e banheiros', $adaptador);
        $this->assertStringContainsString('permissoes.mencionar_banheiro_alem_suites', $adaptador);
        $this->assertStringContainsString('Citar a quantidade de banheiros não é obrigatório', $adaptador);
    }
}
