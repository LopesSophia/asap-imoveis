<?php

namespace Tests\Feature;

use App\Jobs\GerarDescricaoImovelJob;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\User;
use App\Services\GeracaoTituloDescricaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Regressão dos dois bugs da tela do ASAP:
 *  1. "Gerando descrição..." preso mesmo com o backend já em "concluida";
 *  2. F5 apagando visualmente um cadastro que continuava salvo.
 *
 * A parte de comportamento da TELA (polling, não sobrescrever texto
 * humano, plano de restauração) está em tests/js/asap-rascunho.test.js —
 * aqui fica o contrato do backend que a tela usa para reidratar.
 */
class RestauracaoRascunhoTest extends TestCase
{
    use RefreshDatabase;

    private const DESCRICAO_IA = 'Descrição gerada pela IA para o imóvel.';

    private function criarStagingCompleto(array $atributos = []): ImovelStaging
    {
        $staging = ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'tipo_imovel' => 'apartamento',
            'negociacao' => 'locacao',
            'utilizacao' => 'residencial',
            'logradouro' => 'Rua Isidro Tinoco',
            'numero' => '61',
            'complemento' => 'Apto 808',
            'bairro' => 'Tatuapé',
            'cidade' => 'São Paulo',
            'estado' => 'SP',
            'cep' => '03316-010',
            'metragem' => 36,
            'quartos' => 1,
            'suites' => 1,
            'valor' => 3000,
            'condominio' => 462,
            'iptu' => 41,
            'em_condominio' => true,
            'reformado' => true,
            'estado_conservacao' => 'novo',
            'diferenciais' => ['armario_embutido', 'lavabo'],
            'diferenciais_fotos' => ['piscina', 'armario_embutido'],
            'observacoes_visuais' => ['sala integrada'],
            'observacoes_corretor' => 'Primeira locação.',
            'titulo_site' => 'Apartamento 36 m², 1 quarto, locação Tatuapé',
            'descricao_gerada' => self::DESCRICAO_IA,
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
            'fotos_analisadas_em' => now(),
            'status_propagacao' => 'rascunho',
        ], $atributos));

        // Criadas fora de ordem de propósito: a resposta precisa vir por "ordem".
        $terceira = $staging->fotos()->create(['caminho' => "imoveis/{$staging->id}/c.jpg", 'ordem' => 3]);
        $primeira = $staging->fotos()->create(['caminho' => "imoveis/{$staging->id}/a.jpg", 'ordem' => 1]);
        $segunda = $staging->fotos()->create(['caminho' => "imoveis/{$staging->id}/b.jpg", 'ordem' => 2]);

        $staging->update([
            'foto_capa_id' => $segunda->id,
            'foto_capa_sugerida_id' => $primeira->id,
            'foto_capa_motivo' => 'sala bem iluminada',
            'alertas_fotos' => [['foto_id' => $terceira->id, 'mensagem' => 'Foto escura.']],
        ]);

        return $staging->fresh();
    }

    public function test_get_do_staging_devolve_tudo_que_a_tela_precisa_para_reidratar(): void
    {
        $staging = $this->criarStagingCompleto();
        $fotos = ImovelStagingFoto::where('imovel_staging_id', $staging->id)->orderBy('ordem')->get();

        $resposta = $this->getJson("/api/imoveis-staging/{$staging->id}")->assertOk();

        $resposta->assertJson([
            'id' => $staging->id,
            'tipo_imovel' => 'apartamento',
            'logradouro' => 'Rua Isidro Tinoco',
            'numero' => '61',
            'bairro' => 'Tatuapé',
            'cep' => '03316-010',
            'observacoes_corretor' => 'Primeira locação.',
            'titulo_site' => 'Apartamento 36 m², 1 quarto, locação Tatuapé',
            'descricao_gerada' => self::DESCRICAO_IA,
            'descricao_geracao_status' => 'concluida',
            'diferenciais' => ['armario_embutido', 'lavabo'],
            'diferenciais_uniao' => ['armario_embutido', 'lavabo', 'piscina'],
            'foto_capa_id' => $fotos[1]->id,
            'foto_capa_sugerida_id' => $fotos[0]->id,
            'foto_capa_motivo' => 'sala bem iluminada',
            'alertas_fotos_normalizados' => [['foto_id' => $fotos[2]->id, 'mensagem' => 'Foto escura.']],
            'total_fotos' => 3,
            'status_propagacao' => 'rascunho',
        ]);

        $this->assertNotNull($resposta->json('fotos_analisadas_em'));
        $this->assertSame($fotos->pluck('id')->all(), array_column($resposta->json('fotos'), 'id'), 'Fotos devem vir na ordem definida.');
        $this->assertArrayHasKey('url', $resposta->json('fotos.0'));
        $this->assertArrayHasKey('url_original', $resposta->json('fotos.0'));
        $this->assertArrayHasKey('itens_removiveis_sugeridos', $resposta->json('fotos.0'));
    }

    public function test_restauracao_e_somente_leitura_e_nunca_dispara_novo_job_nem_ia(): void
    {
        Queue::fake();
        Http::fake();

        // Descrição ainda em geração por um job JÁ existente.
        $staging = $this->criarStagingCompleto([
            'descricao_gerada' => null,
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_PROCESSANDO,
        ]);
        $antes = $staging->fresh()->getAttributes();
        $totalStagings = ImovelStaging::count();

        $this->travelTo(now()->addMinute());

        $this->getJson("/api/imoveis-staging/{$staging->id}")->assertOk()
            ->assertJsonPath('descricao_geracao_status', 'processando');
        $this->getJson("/api/imoveis-staging/{$staging->id}/status-descricao")->assertOk();

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame($totalStagings, ImovelStaging::count(), 'Restauração nunca cria staging duplicado.');
        $this->assertSame($antes, $staging->fresh()->getAttributes(), 'Restauração nunca altera o staging.');
    }

    public function test_staging_18_pode_ser_reaberto_pela_api_e_pelo_link_da_tela(): void
    {
        $usuario = User::factory()->create();
        $staging = new ImovelStaging([
            'corretor_id' => $usuario->id,
            'tipo_imovel' => 'apartamento',
            'bairro' => 'Tatuapé',
            'titulo_site' => 'Apartamento 36 m², 1 quarto, locação Tatuapé',
            'descricao_gerada' => self::DESCRICAO_IA,
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
            'status_propagacao' => 'rascunho',
        ]);
        $staging->id = 18;
        $staging->save();

        $this->getJson('/api/imoveis-staging/18')->assertOk()
            ->assertJsonPath('id', 18)
            ->assertJsonPath('descricao_gerada', self::DESCRICAO_IA)
            ->assertJsonPath('descricao_geracao_status', 'concluida');

        $html = $this->get('/asap?staging=18')->assertOk()->getContent();
        $this->assertStringContainsString('js/asap-rascunho.js', $html);
        $this->assertStringContainsString('restaurarRascunho()', $html);
    }

    public function test_staging_inexistente_ou_id_invalido_devolve_404(): void
    {
        $this->getJson('/api/imoveis-staging/999999')->assertNotFound();
        // Não numérico nunca casa com a rota de leitura (whereNumber) — o
        // Laravel responde 405 porque a mesma URL existe para PUT.
        $this->assertContains($this->getJson('/api/imoveis-staging/abc')->status(), [404, 405]);
    }

    /**
     * Cenário real do bug 1: o job conclui enquanto a tela faz polling. O
     * status consultado pela tela precisa trazer o texto final, e uma nova
     * chamada de geração não pode despachar outro job nem sobrescrever.
     */
    public function test_status_concluido_traz_o_texto_final_e_nao_redispara_geracao(): void
    {
        Queue::fake();

        $staging = $this->criarStagingCompleto([
            'titulo_site' => null,
            'descricao_gerada' => null,
            'descricao_geracao_status' => null,
        ]);

        $this->postJson("/api/imoveis-staging/{$staging->id}/gerar-titulo-descricao")->assertOk()
            ->assertJsonPath('descricao_geracao_status', 'pendente');
        Queue::assertPushed(GerarDescricaoImovelJob::class, 1);

        $this->getJson("/api/imoveis-staging/{$staging->id}/status-descricao")
            ->assertJsonPath('descricao_geracao_status', 'pendente')
            ->assertJsonPath('descricao_gerada', null);

        // O job terminou (como no staging 18 real).
        $staging->fresh()->update([
            'descricao_gerada' => self::DESCRICAO_IA,
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
        ]);

        $this->getJson("/api/imoveis-staging/{$staging->id}/status-descricao")
            ->assertJsonPath('descricao_geracao_status', 'concluida')
            ->assertJsonPath('descricao_gerada', self::DESCRICAO_IA);

        $this->postJson("/api/imoveis-staging/{$staging->id}/gerar-titulo-descricao")->assertOk()
            ->assertJsonPath('descricao_gerada', self::DESCRICAO_IA);
        Queue::assertPushed(GerarDescricaoImovelJob::class, 1);
    }

    /**
     * A tela só manda título/descrição no PUT quando o corretor os editou.
     * Um salvamento (autosave/troca de etapa) feito antes de o polling
     * trazer o texto da IA não pode apagá-lo.
     */
    public function test_salvamento_sem_titulo_e_descricao_preserva_o_texto_gerado(): void
    {
        $staging = $this->criarStagingCompleto();

        $this->putJson("/api/imoveis-staging/{$staging->id}", [
            'corretor_id' => $staging->corretor_id,
            'tipo_imovel' => 'apartamento',
            'observacoes_corretor' => 'Obs. atualizada.',
        ])->assertOk();

        $fresh = $staging->fresh();
        $this->assertSame(self::DESCRICAO_IA, $fresh->descricao_gerada);
        $this->assertSame('Apartamento 36 m², 1 quarto, locação Tatuapé', $fresh->titulo_site);
        $this->assertSame('Obs. atualizada.', $fresh->observacoes_corretor);
    }

    public function test_descricao_humana_salva_nao_e_sobrescrita_por_geracao_posterior(): void
    {
        Queue::fake();

        $staging = $this->criarStagingCompleto([
            'descricao_gerada' => null,
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_PENDENTE,
        ]);

        // Corretor digitou durante a geração — o autosave persiste.
        $this->putJson("/api/imoveis-staging/{$staging->id}", [
            'corretor_id' => $staging->corretor_id,
            'tipo_imovel' => 'apartamento',
            'descricao_gerada' => 'Texto escrito pelo corretor.',
        ])->assertOk();

        // Job (que estava na fila) roda depois: nunca sobrescreve.
        (new GerarDescricaoImovelJob($staging->id))->handle(app(GeracaoTituloDescricaoService::class));

        $this->postJson("/api/imoveis-staging/{$staging->id}/gerar-titulo-descricao")->assertOk();

        $fresh = $staging->fresh();
        $this->assertSame('Texto escrito pelo corretor.', $fresh->descricao_gerada);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $fresh->descricao_geracao_status);
        Queue::assertNothingPushed();

        $this->getJson("/api/imoveis-staging/{$staging->id}")
            ->assertJsonPath('descricao_gerada', 'Texto escrito pelo corretor.');
    }

    /**
     * Guarda estática: o trecho de restauração da tela (entre os
     * marcadores) só pode LER o staging — nunca chamar geração, análise
     * ou qualquer escrita.
     */
    public function test_codigo_de_restauracao_da_tela_nao_chama_geracao_nem_escrita(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $inicio = strpos($html, '[inicio-restauracao]');
        $fim = strpos($html, '[fim-restauracao]');
        $this->assertNotFalse($inicio);
        $this->assertNotFalse($fim);

        $trecho = substr($html, $inicio, $fim - $inicio);

        foreach (['gerar-titulo-descricao', 'analisar-fotos', 'enriquecer-localizacao', 'salvarRascunho(', "method: 'POST'", "method: 'PUT'", 'tentarNovamenteDescricao('] as $proibido) {
            $this->assertStringNotContainsString($proibido, $trecho, "Restauração não pode usar {$proibido}");
        }
        $this->assertStringContainsString('pollingDescricao.iniciar', $trecho);
    }
}
