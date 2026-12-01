<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\ValidadorDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Fluxo de custo mínimo: UMA chamada à Anthropic por geração; o primeiro
 * texto utilizável é salvo; o validador roda depois, de graça, e a tela
 * mostra "Descrição gerada. Revise os pontos abaixo antes de concluir." com
 * mensagens simples. A edição manual refaz a validação sem IA. Anthropic
 * sempre falsa: nenhuma chamada paga.
 */
class RevisaoCorretorDescricaoTest extends TestCase
{
    use RefreshDatabase;

    private const ANTERIOR = "Descrição anterior, já salva.\n\nO IMÓVEL\nTexto anterior.";

    private const MENSAGEM = 'Descrição gerada. Revise os pontos abaixo antes de concluir.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'chave-anthropic-de-teste']);
    }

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
            'estado' => 'SP',
            'metragem' => 82,
            'quartos' => 3,
            'suites' => 1,
            'banheiros' => 2,
            'vagas' => 2,
            'em_condominio' => true,
            'observacoes_corretor' => 'Piscina e academia no condomínio. Portaria 24 horas.',
            'localizacao' => [
                'lat' => -23.54, 'lng' => -46.57,
                'vias_acesso' => ['Av. Reg. Feijó'],
                'metro' => ['nome' => 'Tatuapé', 'distancia_km' => 0.4],
                'shoppings' => [['nome' => 'Shopping Anália Franco', 'distancia_km' => 2.5]],
                'lazer' => [['nome' => 'Parque Tatuapé', 'distancia_km' => 1.4]],
                'educacao' => [], 'comercios' => [],
            ],
        ], $sobrescrever));
    }

    private function descricao(array $trocas = []): string
    {
        return strtr(
            'Apartamento de 82 m² para locação no Tatuapé, com 3 dormitórios, sendo 1 suíte, e 2 vagas de garagem. '
            .'A cozinha integrada favorece a convivência e o condomínio tem piscina, academia e portaria 24 horas.'
            ."\n\nO IMÓVEL\nA planta é bem distribuída, com sala integrada à cozinha e dormitórios confortáveis."
            ."\n\nVIAS DE ACESSO\nO endereço fica perto da Avenida Regente Feijó e a 400 m do Metrô Tatuapé."
            ."\n\nSHOPPINGS PRÓXIMOS\nO Shopping Anália Franco fica a 2,5 km, e o Parque Tatuapé, a 1,4 km."
            ."\n\nAgende uma visita e conheça o apartamento.",
            $trocas
        );
    }

    /** @param  string[]  $respostas */
    private function fakeIa(array $respostas, ?array &$enviados): void
    {
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados, $respostas) {
            $enviados[] = $request->data();

            return Http::response(['content' => [['type' => 'tool_use', 'input' => ['descricao' => $respostas[min(count($enviados), count($respostas)) - 1]]]]], 200);
        });
    }

    private function revisao(ImovelStaging $imovel): ?array
    {
        return $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->assertOk()->json('revisao_descricao');
    }

    public function test_descricao_com_distancia_divergente_e_salva_com_uma_chamada_e_o_aviso_aparece(): void
    {
        $imovel = $this->imovel();
        $divergente = $this->descricao(['O Shopping Anália Franco fica a 2,5 km' => 'O Shopping Anália Franco fica a 4 km']);
        $this->fakeIa([$divergente, $this->descricao()], $enviados);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        // Apenas uma chamada à Anthropic, sem revisão automática.
        $this->assertCount(1, $enviados);
        $this->assertSame(1, GeracaoTituloDescricaoService::MAX_CHAMADAS_IA);
        $this->assertSame('gerar_descricao_imovel', $enviados[0]['tool_choice']['name']);

        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        $this->assertSame($divergente, $fresh->descricao_gerada);
        $this->assertNotNull($fresh->titulo_site);

        $revisao = $this->revisao($imovel);
        $this->assertSame(self::MENSAGEM, $revisao['mensagem']);
        $this->assertContains('Confira a distância informada para o Shopping Anália Franco.', $revisao['pontos']);
        // O que impede concluir aqui é só o tamanho (texto de teste curto),
        // listado primeiro; a distância é apenas ponto de revisão.
        $this->assertSame('A descrição ficou abaixo de 1.800 caracteres.', $revisao['pontos'][0]);
        $distancia = collect(app(ValidadorDescricaoService::class)->validar($fresh, $divergente))->firstWhere('codigo', 'distancia_divergente');
        $this->assertFalse($distancia['critica']);
    }

    public function test_avisos_aparecem_tambem_na_restauracao_e_a_tela_tem_o_bloco_de_revisao(): void
    {
        $imovel = $this->imovel(['descricao_gerada' => $this->descricao(['Avenida Regente Feijó' => 'Avenida Paulista']), 'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA]);

        $show = $this->getJson("/api/imoveis-staging/{$imovel->id}")->assertOk()->json('revisao_descricao');
        $this->assertSame(self::MENSAGEM, $show['mensagem']);
        $this->assertContains('Confira o nome da via Avenida Paulista.', $show['pontos']);

        $html = $this->get('/asap')->assertOk()->getContent();
        $this->assertStringContainsString('id="revisao-descricao"', $html);
        $this->assertStringContainsString('renderizarRevisaoDescricao', $html);
    }

    public function test_edicao_manual_remove_o_aviso_sem_chamar_a_ia(): void
    {
        $imovel = $this->imovel();
        $comVagaErrada = $this->descricao(['e 2 vagas de garagem' => 'e 1 vaga de garagem']);
        $this->fakeIa([$comVagaErrada], $enviados);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertContains('A quantidade de vagas está diferente do cadastro.', $this->revisao($imovel)['pontos']);

        // O corretor corrige à mão (autosave PUT): validação refeita, sem IA.
        $resposta = $this->putJson("/api/imoveis-staging/{$imovel->id}", [
            'corretor_id' => $imovel->corretor_id,
            'tipo_imovel' => 'apartamento',
            'descricao_gerada' => $this->descricao(),
        ])->assertOk();

        $this->assertNotContains('A quantidade de vagas está diferente do cadastro.', $resposta->json('revisao_descricao.pontos'));
        $this->assertNotContains('A quantidade de vagas está diferente do cadastro.', $this->revisao($imovel)['pontos']);
        $this->assertCount(1, $enviados, 'a edição manual nunca chama a IA');
    }

    public function test_erro_tecnico_preserva_a_descricao_anterior(): void
    {
        $imovel = $this->imovel(['descricao_gerada' => self::ANTERIOR, 'titulo_site' => 'Título anterior']);
        $chamadas = 0;
        Http::fake(function () use (&$chamadas) {
            $chamadas++;

            return Http::response(['type' => 'error', 'error' => ['message' => 'Internal error']], 500);
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao?regenerar=1")->assertOk();

        $this->assertSame(1, $chamadas);
        $fresh = $imovel->fresh();
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $fresh->descricao_geracao_status);
        $this->assertSame(self::ANTERIOR, $fresh->descricao_gerada);
        $this->assertSame('Título anterior', $fresh->titulo_site);
        $this->assertNotEmpty($fresh->descricao_geracao_erro);
    }

    public function test_contradicao_em_dado_essencial_e_salva_e_so_impede_concluir(): void
    {
        $imovel = $this->imovel();
        $comErro = $this->descricao(['com 3 dormitórios' => 'com 4 dormitórios']);
        $this->fakeIa([$comErro], $enviados);

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame($comErro, $imovel->fresh()->descricao_gerada);
        $revisao = $this->revisao($imovel);
        $this->assertTrue($revisao['impede_concluir']);
        $this->assertSame('A quantidade de dormitórios está diferente do cadastro.', $revisao['pontos'][0]);
    }

    public function test_nenhum_aviso_editorial_impede_salvar_a_geracao(): void
    {
        $imovel = $this->imovel();
        // Seções fora de ordem, "quarto", chamada final longa, frase
        // repetida, linguagem comercial e via fora da pesquisa.
        $comAvisos = $this->descricao([
            "\n\nO IMÓVEL\nA planta é bem distribuída, com sala integrada à cozinha e dormitórios confortáveis." => '',
            'Agende uma visita e conheça o apartamento.' => "O IMÓVEL\nUm quarto pode virar escritório. Um quarto pode virar escritório. Imóvel de alto padrão.\n\n"
                .str_repeat('Agende uma visita e conheça com calma cada ambiente deste apartamento. ', 4),
            'Avenida Regente Feijó' => 'Avenida Paulista',
        ]);
        $avisos = ValidadorDescricaoService::avisos(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $comAvisos));
        $this->assertGreaterThanOrEqual(4, count($avisos));

        $this->fakeIa([$comAvisos], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $enviados);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        $this->assertSame(trim($comAvisos), $imovel->fresh()->descricao_gerada);
        $this->assertNotEmpty($this->revisao($imovel)['pontos']);
    }

    public function test_sem_pontos_a_revisar_nao_ha_mensagem(): void
    {
        $imovel = $this->imovel(['descricao_gerada' => null]);
        $this->assertNull($this->revisao($imovel));
    }
}
