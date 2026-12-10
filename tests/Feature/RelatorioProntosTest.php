<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\User;
use App\Services\PacoteProntosService;
use App\Services\RelatorioProntosService;
use App\Support\ImagemLocal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\CriaFotosDeEntrega;
use Tests\TestCase;

/**
 * Relatório final na ordem do formulário do Prontos: tela e
 * cadastro-prontos.txt vêm da mesma estrutura; fotos da galeria, do
 * download e do ZIP são o mesmo arquivo final.
 */
class RelatorioProntosTest extends TestCase
{
    use CriaFotosDeEntrega;
    use RefreshDatabase;

    /** Ordem esperada dos campos (de cima para baixo; em cada linha, da esquerda para a direita). */
    private const ORDEM_VENDA_E_LOCACAO = [
        // 1. Captação
        'CEP', 'Tipo de imóvel', 'Utilização', 'Condomínio',
        'Estado', 'Cidade', 'Bairro', 'Zona de Valor', 'Zona valor para site', 'Logradouro', 'Número', 'Sem número',
        'Torre Única?', 'Torre', 'Andar', 'Unidade', 'Complemento',
        'Área útil', 'Área total',
        'Dormitórios', 'Suítes', 'Banheiros', 'Vagas', 'Salas',
        'Vender', 'Valor', 'Possui Renda', 'Aceita Permuta', 'Aceita Valor Diferenciado', 'Aceita Parcelamento',
        'Valor da Renda', 'Detalhes', 'Comissão (%)', 'Alugar', 'Valor da locação',
        'Condomínio', 'IPTU Mensal', 'Isenção IPTU', 'Chaves', 'Ano de Construção',
        'Nome', 'E-mail', 'Telefone',
        // 2. Características
        'Imóvel foi Reformado?', 'Imóvel está Mobiliado?', 'Armário embutido', 'Portaria', 'Lavabo', 'Serviços', 'Demais opções do imóvel',
        'Detalhes do Condomínio', 'Tags', 'Texto interno',
        // 3. Sites
        'Descrição do Imóvel para exibição no site', 'Título para exibição no site/portal', 'Site Exclusivo Alto padrão',
        'Não publicar este imóvel nos Portais', 'Não publicar este imóvel no Site Empresa', 'Não publicar o imóvel para outra loja',
        'Fotos', 'Foto 01', 'Fale sobre essa foto', 'Categoria', 'Vídeos', 'Tour Virtual',
        'Autorização de Venda/Locação', 'Administração de locação', 'Matrícula', 'Outros',
        // 4 e 5: sem campos, só o aviso "Preenchimento pelo corretor no Prontos".
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
    }

    private function imovel(array $atributos = []): ImovelStaging
    {
        return ImovelStaging::create(array_merge([
            'corretor_id' => User::factory()->create()->id,
            'tipo_imovel' => 'apartamento',
            'utilizacao' => 'residencial',
            'negociacao' => 'venda_e_locacao',
            'cep' => '03310-000',
            'estado' => 'sp',
            'cidade' => 'São Paulo',
            'bairro' => 'Tatuapé',
            'logradouro' => 'Rua Tuiuti',
            'numero' => '1200',
            'complemento' => 'apto 52, torre B',
            'andar' => 5,
            'em_condominio' => true,
            'nome_edificio' => 'Edifício Exemplo',
            'metragem' => 82.5,
            'area_total' => 120,
            'quartos' => 3,
            'suites' => 1,
            'banheiros' => 2,
            'vagas' => 1,
            'salas' => 1,
            'valor' => 950000,
            'valor_locacao' => 4800,
            'condominio' => 1100,
            'iptu' => 2400,
            'iptu_periodicidade' => 'anual',
            'chaves' => 'Na portaria',
            'ano_construcao' => 2015,
            'reformado' => true,
            'condicao_mobilia' => 'semimobiliado',
            'diferenciais' => ['armario_embutido', 'lavabo', 'portaria', 'servicos'],
            'titulo_site' => 'Apartamento 82 m² com 3 dormitórios no Tatuapé',
            'descricao_gerada' => 'Apartamento amplo e iluminado no Tatuapé.',
            'observacoes_corretor' => 'Nota interna do corretor que nunca sai do ASAP.',
            'status_propagacao' => 'rascunho',
        ], $atributos));
    }

    private function enviar(ImovelStaging $imovel, string $nome, string $bytes): ImovelStagingFoto
    {
        $id = $this->postJson("/api/imoveis-staging/{$imovel->id}/fotos", [
            'fotos' => [UploadedFile::fake()->createWithContent($nome, $bytes)],
        ])->assertCreated()->json('fotos.0.id') ?? $imovel->fotos()->orderByDesc('id')->value('id');

        return ImovelStagingFoto::findOrFail($id);
    }

    /** @return array<int, string> rótulos do TXT, na ordem */
    private function rotulosDoTexto(string $texto): array
    {
        preg_match_all('/^([^:\n\[]+?):(?: |$)/mu', $texto, $m);

        return array_values(array_filter($m[1], fn ($r) => ! str_starts_with($r, 'CADASTRO PARA O PRONTOS')));
    }

    /** @return array<int, string> rótulos da estrutura da tela, na ordem */
    private function rotulosDaTela(array $relatorio): array
    {
        $rotulos = [];
        foreach ($relatorio['etapas'] as $etapa) {
            foreach ($etapa['blocos'] as $bloco) {
                foreach ($bloco['linhas'] as $linha) {
                    foreach ($linha as $campo) {
                        $rotulos[] = $campo['rotulo'];
                    }
                }
            }
        }

        return $rotulos;
    }

    private function campo(array $relatorio, string $etapa, string $bloco, string $rotulo): array
    {
        foreach ($relatorio['etapas'] as $e) {
            foreach ($e['blocos'] as $b) {
                if ($e['titulo'] === $etapa && $b['titulo'] === $bloco) {
                    foreach ($b['linhas'] as $linha) {
                        foreach ($linha as $campo) {
                            if ($campo['rotulo'] === $rotulo) {
                                return $campo;
                            }
                        }
                    }
                }
            }
        }
        $this->fail("Campo {$etapa} › {$bloco} › {$rotulo} não encontrado.");
    }

    // ------------------------------------------------------------------ ordem

    public function test_tela_e_txt_seguem_a_mesma_ordem_do_formulario_do_prontos(): void
    {
        $imovel = $this->imovel();
        $this->enviar($imovel, 'sala.jpg', $this->bytesJpg(1000, 750, 1));

        $api = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->assertOk()->json();
        $txt = app(PacoteProntosService::class)->montarTextoCompleto($imovel->fresh());

        $this->assertSame(self::ORDEM_VENDA_E_LOCACAO, $this->rotulosDaTela($api['relatorio']));
        $this->assertSame(self::ORDEM_VENDA_E_LOCACAO, $this->rotulosDoTexto($txt));
        // O texto da tela ("Copiar todos os dados") é o mesmo do ZIP.
        $this->assertSame($txt, $api['texto_completo']);
        $this->assertSame(['Captação', 'Características', 'Sites', 'Profissionais', 'Outras Informações'], array_column($api['relatorio']['etapas'], 'titulo'));
        $this->assertSame(
            ['Identificação', 'Localização', 'Medidas', 'Características', 'Tipo de Negócio', 'Informações Adicionais', 'Proprietário'],
            array_column($api['relatorio']['etapas'][0]['blocos'], 'titulo')
        );
        $this->assertSame(['Textos e publicação', 'Fotos', 'Vídeos', 'Tour Virtual', 'Anexos'], array_column($api['relatorio']['etapas'][2]['blocos'], 'titulo'));

        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive;
            $zip->open($this->get("/api/imoveis-staging/{$imovel->id}/pacote-prontos.zip")->assertOk()->getFile()->getPathname());
            $this->assertSame($txt, $zip->getFromName('cadastro-prontos.txt'));
        }
    }

    public function test_copiar_valor_so_onde_ha_valor_real_e_acao_nos_campos_sem_dado(): void
    {
        $imovel = $this->imovel(['area_total' => null, 'chaves' => null]);
        $relatorio = app(RelatorioProntosService::class)->montar($imovel);

        foreach ($relatorio['etapas'] as $etapa) {
            foreach ($etapa['blocos'] as $bloco) {
                foreach ($bloco['linhas'] as $linha) {
                    foreach ($linha as $campo) {
                        if ($campo['copiar'] !== null) {
                            $this->assertNotSame('', trim($campo['copiar']), $campo['rotulo']);
                            $this->assertNotNull($campo['valor'], $campo['rotulo']);
                        }
                        if ($campo['valor'] === null) {
                            $this->assertNotNull($campo['acao'], "{$campo['rotulo']} sem valor precisa dizer o que fazer");
                            $this->assertNull($campo['copiar'], $campo['rotulo']);
                        }
                    }
                }
            }
        }

        $this->assertSame(['valor' => '03310-000', 'copiar' => '03310-000'], array_intersect_key($this->campo($relatorio, 'Captação', 'Identificação', 'CEP'), array_flip(['valor', 'copiar'])));
        $this->assertSame('Preencher no Prontos', $this->campo($relatorio, 'Captação', 'Medidas', 'Área total')['acao']);
        $this->assertNull($this->campo($relatorio, 'Captação', 'Medidas', 'Área total')['copiar']);
        $this->assertSame('82,5', $this->campo($relatorio, 'Captação', 'Medidas', 'Área útil')['copiar']);
        $this->assertSame('Selecione esta opção', $this->campo($relatorio, 'Captação', 'Identificação', 'Tipo de imóvel')['acao']);
        $this->assertSame('Apartamento', $this->campo($relatorio, 'Captação', 'Identificação', 'Tipo de imóvel')['valor']);
        $this->assertSame('SP', $this->campo($relatorio, 'Captação', 'Localização', 'Estado')['valor']);
        $this->assertSame('Deixe desmarcado', $this->campo($relatorio, 'Captação', 'Localização', 'Sem número')['acao']);
        // Unidade tirada do complemento: aviso "Confira" e copia só o número da unidade.
        $unidade = $this->campo($relatorio, 'Captação', 'Localização', 'Unidade');
        $this->assertSame(['valor' => '52', 'copiar' => '52'], array_intersect_key($unidade, array_flip(['valor', 'copiar'])));
        $this->assertStringStartsWith('Confira', $unidade['acao']);
        $this->assertSame('apto 52, torre B', $this->campo($relatorio, 'Captação', 'Localização', 'Complemento')['copiar']);
        // IPTU anual convertido para o campo mensal (2.400 ÷ 12).
        $iptu = $this->campo($relatorio, 'Captação', 'Informações Adicionais', 'IPTU Mensal');
        $this->assertSame('200,00', $iptu['copiar']);
        $this->assertStringContainsString('÷ 12', $iptu['acao']);
        $this->assertSame('Deixe desmarcado', $this->campo($relatorio, 'Captação', 'Informações Adicionais', 'Isenção IPTU')['acao']);
    }

    public function test_iptu_so_e_dividido_por_12_quando_a_origem_e_anual(): void
    {
        $iptu = fn (array $attrs) => $this->campo(app(RelatorioProntosService::class)->montar($this->imovel($attrs)), 'Captação', 'Informações Adicionais', 'IPTU Mensal');

        $anual = $iptu(['iptu' => 2400, 'iptu_periodicidade' => 'anual']);
        $this->assertSame('200,00', $anual['copiar']);
        $this->assertStringContainsString('÷ 12', $anual['acao']);

        $mensal = $iptu(['iptu' => 180, 'iptu_periodicidade' => 'mensal']);
        $this->assertSame('180,00', $mensal['copiar']);
        $this->assertNull($mensal['acao']);

        // Sem periodicidade: não divide; vai como está, pedindo conferência.
        $semPeriodo = $iptu(['iptu' => 2400, 'iptu_periodicidade' => null]);
        $this->assertSame('2.400,00', $semPeriodo['copiar']);
        $this->assertStringContainsString('confira se este valor é mensal', $semPeriodo['acao']);
        $this->assertStringNotContainsString('÷ 12', $semPeriodo['acao']);

        $this->assertSame('Deixe em branco (isento)', $iptu(['iptu' => 2400, 'iptu_isento' => true])['acao']);
    }

    public function test_unidade_sem_padrao_no_complemento_pede_preencher(): void
    {
        $relatorio = app(RelatorioProntosService::class)->montar($this->imovel(['complemento' => 'fundos']));
        $unidade = $this->campo($relatorio, 'Captação', 'Localização', 'Unidade');
        $this->assertSame('Preencher no Prontos', $unidade['acao']);
        $this->assertNull($unidade['copiar']);
    }

    public function test_cada_foto_tem_fale_sobre_essa_foto_e_categoria_na_ordem_do_prontos(): void
    {
        $imovel = $this->imovel();
        $this->enviar($imovel, 'sala.jpg', $this->bytesJpg(1000, 750, 1));
        $this->enviar($imovel, 'quarto.jpg', $this->bytesJpg(600, 900, 2));

        $relatorio = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->assertOk()->json('relatorio');
        $fotos = collect($relatorio['etapas'][2]['blocos'])->firstWhere('titulo', 'Fotos');
        $linhasFotos = array_values(array_filter($fotos['linhas'], fn ($l) => preg_match('/^Foto \d{2}$/', $l[0]['rotulo'])));

        $this->assertCount(2, $linhasFotos);
        foreach ($linhasFotos as $n => $linha) {
            $this->assertSame([sprintf('Foto %02d', $n + 1), 'Fale sobre essa foto', 'Categoria'], array_column($linha, 'rotulo'));
            // O ASAP não guarda legenda nem categoria: nada a copiar.
            $this->assertSame('Preencher no Prontos', $linha[1]['acao']);
            $this->assertNull($linha[1]['copiar']);
            $this->assertSame('Preencher no Prontos', $linha[2]['acao']);
            $this->assertNull($linha[2]['copiar']);
        }

        $txt = app(PacoteProntosService::class)->montarTextoCompleto($imovel->fresh());
        $this->assertMatchesRegularExpression('/Foto 01: 01-CAPA\.jpg · \d+ × \d+ px · capa \(Envie este arquivo nesta posição\)\nFale sobre essa foto: Preencher no Prontos\nCategoria: Preencher no Prontos\n/u', $txt);
    }

    public function test_venda_e_locacao_mostram_cada_valor_no_seu_bloco(): void
    {
        $ambos = app(RelatorioProntosService::class)->montar($this->imovel());
        $this->assertSame('Ative', $this->campo($ambos, 'Captação', 'Tipo de Negócio', 'Vender')['acao']);
        $this->assertSame('950.000,00', $this->campo($ambos, 'Captação', 'Tipo de Negócio', 'Valor')['copiar']);
        $this->assertSame('Ative', $this->campo($ambos, 'Captação', 'Tipo de Negócio', 'Alugar')['acao']);
        $this->assertSame('4.800,00', $this->campo($ambos, 'Captação', 'Tipo de Negócio', 'Valor da locação')['copiar']);

        // Só locação: o valor único do cadastro aparece só no bloco Alugar.
        $locacao = app(RelatorioProntosService::class)->montar($this->imovel(['negociacao' => 'locacao', 'valor' => 3500, 'valor_locacao' => null]));
        $rotulos = $this->rotulosDaTela($locacao);
        $this->assertNotContains('Valor', $rotulos);
        $this->assertNotContains('Comissão (%)', $rotulos);
        $this->assertSame('Deixe desativado', $this->campo($locacao, 'Captação', 'Tipo de Negócio', 'Vender')['acao']);
        $this->assertSame('3.500,00', $this->campo($locacao, 'Captação', 'Tipo de Negócio', 'Valor da locação')['copiar']);

        // Só venda: sem valor de locação (locação não habilitada).
        $venda = app(RelatorioProntosService::class)->montar($this->imovel(['negociacao' => 'venda', 'valor_locacao' => null]));
        $this->assertNotContains('Valor da locação', $this->rotulosDaTela($venda));
        $this->assertSame('Deixe desativado', $this->campo($venda, 'Captação', 'Tipo de Negócio', 'Alugar')['acao']);
        $this->assertSame('Não se aplica (imóvel não está para locação)', $this->campo($venda, 'Sites', 'Anexos', 'Administração de locação')['acao']);
    }

    public function test_valor_da_locacao_e_salvo_pelo_formulario(): void
    {
        $imovel = $this->imovel(['valor_locacao' => null]);
        $this->putJson("/api/imoveis-staging/{$imovel->id}", ['tipo_imovel' => 'apartamento', 'negociacao' => 'venda_e_locacao', 'valor' => 900000, 'valor_locacao' => 5200])
            ->assertOk()->assertJsonPath('valor_locacao', '5200.00');
        $this->putJson("/api/imoveis-staging/{$imovel->id}", ['tipo_imovel' => 'apartamento', 'valor_locacao' => -1])->assertStatus(422)->assertJsonValidationErrors('valor_locacao');
    }

    public function test_proprietario_e_campos_sem_dado_pedem_preencher_no_prontos(): void
    {
        $relatorio = app(RelatorioProntosService::class)->montar($this->imovel());
        foreach (['Nome', 'E-mail', 'Telefone'] as $rotulo) {
            $campo = $this->campo($relatorio, 'Captação', 'Proprietário', $rotulo);
            $this->assertSame('Preencher no Prontos', $campo['acao']);
            $this->assertNull($campo['copiar']);
        }
        foreach (['Zona de Valor', 'Zona valor para site', 'Torre Única?', 'Torre'] as $rotulo) {
            $this->assertSame('Preencher no Prontos', $this->campo($relatorio, 'Captação', 'Localização', $rotulo)['acao']);
        }
        foreach ([3 => 'Profissionais', 4 => 'Outras Informações'] as $indice => $titulo) {
            $etapa = $relatorio['etapas'][$indice];
            $this->assertSame([$indice + 1, $titulo, 'Preenchimento pelo corretor no Prontos', []], [$etapa['numero'], $etapa['titulo'], $etapa['aviso'], $etapa['blocos']]);
        }
        $texto = app(RelatorioProntosService::class)->texto($relatorio);
        $this->assertStringEndsWith("\n4. PROFISSIONAIS\nPreenchimento pelo corretor no Prontos\n\n5. OUTRAS INFORMAÇÕES\nPreenchimento pelo corretor no Prontos\n", $texto);
        $this->assertSame('Tags', $this->campo($relatorio, 'Características', 'Características', 'Tags')['rotulo']);
    }

    public function test_caracteristicas_do_imovel_e_do_condominio_ficam_separadas_e_texto_interno_nao_recebe_notas(): void
    {
        $imovel = $this->imovel();
        $relatorio = app(RelatorioProntosService::class)->montar($imovel);

        $this->assertSame('Marque Sim', $this->campo($relatorio, 'Características', 'Características', 'Imóvel foi Reformado?')['acao']);
        $this->assertSame('Marque Não (Semimobiliado)', $this->campo($relatorio, 'Características', 'Características', 'Imóvel está Mobiliado?')['acao']);
        $this->assertSame('Marque', $this->campo($relatorio, 'Características', 'Características', 'Armário embutido')['acao']);
        $this->assertSame('Marque', $this->campo($relatorio, 'Características', 'Características', 'Lavabo')['acao']);
        // Serviços é opção do imóvel. Portaria só com a caixa marcada (sem dizer de
        // quem é): Confira, em um só lugar, sem replicar em Detalhes do Condomínio.
        $this->assertSame('Marque', $this->campo($relatorio, 'Características', 'Características', 'Serviços')['acao']);
        $this->assertStringStartsWith('Confira no Prontos', $this->campo($relatorio, 'Características', 'Características', 'Portaria')['acao']);
        $this->assertSame('Preencher no Prontos', $this->campo($relatorio, 'Características', 'Características', 'Detalhes do Condomínio')['acao']);
        $this->assertNotContains('Detalhes do Condomínio › Portaria', $this->rotulosDaTela($relatorio));

        $interno = $this->campo($relatorio, 'Características', 'Características', 'Texto interno');
        $this->assertNull($interno['valor']);
        $texto = app(PacoteProntosService::class)->montarTextoCompleto($imovel);
        $this->assertStringNotContainsString('Nota interna do corretor', $texto);
        $this->assertStringNotContainsStringIgnoringCase('área de serviço', $texto);
    }

    /** @return array<string, string|null> rótulo => ação, só do bloco Características */
    private function caracteristicas(array $atributos): array
    {
        $relatorio = app(RelatorioProntosService::class)->montar($this->imovel($atributos));
        $bloco = collect($relatorio['etapas'][1]['blocos'])->firstWhere('titulo', 'Características');

        return collect($bloco['linhas'])->flatten(1)->mapWithKeys(fn ($c) => [$c['rotulo'] => $c['acao']])->all();
    }

    public function test_portaria_e_churrasqueira_sao_marcadas_so_no_bloco_do_dado_confirmado(): void
    {
        // Do condomínio (informado como área comum): só em Detalhes do Condomínio.
        $c = $this->caracteristicas(['diferenciais' => [], 'diferenciais_outros' => ['Portaria 24 horas', 'Churrasqueira do condomínio']]);
        $this->assertSame('Marque', $c['Detalhes do Condomínio › Portaria']);
        $this->assertSame('Marque', $c['Detalhes do Condomínio › Churrasqueira']);
        $this->assertArrayNotHasKey('Portaria', $c);
        $this->assertArrayNotHasKey('Churrasqueira', $c);

        // Do imóvel (churrasqueira na varanda): só nas opções do imóvel.
        $c = $this->caracteristicas(['diferenciais' => [], 'diferenciais_outros' => ['Churrasqueira na varanda']]);
        $this->assertSame('Marque', $c['Churrasqueira']);
        $this->assertArrayNotHasKey('Detalhes do Condomínio › Churrasqueira', $c);

        // Casa fora de condomínio: a caixa marcada é do imóvel.
        $c = $this->caracteristicas(['tipo_imovel' => 'casa', 'em_condominio' => false, 'diferenciais' => ['churrasqueira', 'portaria']]);
        $this->assertSame('Marque', $c['Churrasqueira']);
        $this->assertSame('Marque', $c['Portaria']);
        $this->assertSame('Deixe em branco (não está em condomínio)', $c['Detalhes do Condomínio']);

        // Só a caixa, em condomínio: Confira, uma vez, sem marcar nos dois.
        $c = $this->caracteristicas(['diferenciais' => ['churrasqueira']]);
        $this->assertStringStartsWith('Confira no Prontos', $c['Churrasqueira']);
        $this->assertArrayNotHasKey('Detalhes do Condomínio › Churrasqueira', $c);
    }

    public function test_piscina_adulto_descoberta_vai_em_detalhes_do_condominio_e_so_piscina_pede_confira(): void
    {
        $c = $this->caracteristicas(['diferenciais' => [], 'diferenciais_outros' => ['Piscina adulto descoberta']]);
        $this->assertSame('Marque', $c['Detalhes do Condomínio › Piscina adulto descoberta']);
        $this->assertArrayNotHasKey('Piscina', $c);

        $c = $this->caracteristicas(['diferenciais' => ['piscina']]);
        $this->assertStringStartsWith('Confira no Prontos', $c['Detalhes do Condomínio › Piscina']);
        $this->assertStringContainsString('confirme o tipo', $c['Detalhes do Condomínio › Piscina']);
        $this->assertArrayNotHasKey('Detalhes do Condomínio › Piscina adulto descoberta', $c);
        $this->assertArrayNotHasKey('Piscina', $c);

        $imovel = $this->imovel(['diferenciais' => ['piscina']]);
        $texto = app(PacoteProntosService::class)->montarTextoCompleto($imovel);
        $this->assertStringContainsString('Detalhes do Condomínio › Piscina: Confira no Prontos: o cadastro só diz "Piscina"', $texto);
    }

    // ------------------------------------------------------------------ fotos

    public function test_galeria_download_e_zip_entregam_o_mesmo_arquivo_na_mesma_ordem_com_a_capa_primeiro(): void
    {
        $imovel = $this->imovel();
        $horizontal = $this->enviar($imovel, 'horizontal.jpg', $this->bytesJpg(1000, 750, 1));
        $vertical = $this->enviar($imovel, 'vertical.jpg', $this->bytesJpg(600, 900, 2));
        $pequenaH = $this->enviar($imovel, 'pequena-h.jpg', $this->bytesJpg(640, 480, 3));
        $pequenaV = $this->enviar($imovel, 'pequena-v.png', $this->bytesJpg(300, 500, 4, 'png'));
        $grande = $this->enviar($imovel, 'grande.jpg', $this->bytesJpg(2400, 1800, 5));

        // Recorte vertical da foto grande; capa = foto 3.
        $this->postJson("/api/imoveis-staging/{$imovel->id}/fotos/{$grande->id}/recorte", ['x' => 600, 'y' => 0, 'largura' => 1200, 'altura' => 1600])->assertOk();
        $this->putJson("/api/imoveis-staging/{$imovel->id}/foto-capa", ['foto_id' => $pequenaH->id])->assertOk();

        $fotos = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->assertOk()->json('fotos');
        $this->assertSame([$pequenaH->id, $horizontal->id, $vertical->id, $pequenaV->id, $grande->id], array_column($fotos['itens'], 'id'));
        $this->assertSame(['01-CAPA.jpg', '02-foto.jpg', '03-foto.jpg', '04-foto.png', '05-foto.jpg'], array_column($fotos['itens'], 'arquivo'));
        $this->assertSame([3, 1, 2, 4, 5], array_column($fotos['itens'], 'numero_revisao'));

        $esperado = [
            $pequenaH->id => [800, 600, true],    // horizontal pequena: ampliada 800 × 600
            $horizontal->id => [1000, 750, false],
            $vertical->id => [600, 900, false],    // vertical no padrão: como está
            $pequenaV->id => [600, 800, true],     // vertical pequena: ampliada 600 × 800
            $grande->id => [1200, 1600, false],    // recortada na vertical
        ];

        $zip = null;
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive;
            $zip->open($this->get("/api/imoveis-staging/{$imovel->id}/pacote-prontos.zip")->assertOk()->getFile()->getPathname());
        }
        $lista = collect(app(PacoteProntosService::class)->montarListaDeArquivos($imovel->fresh()))->pluck('origem', 'destino');

        foreach ($fotos['itens'] as $item) {
            [$largura, $altura, $ajustada] = $esperado[$item['id']];
            $this->assertSame([$largura, $altura, $ajustada], [$item['largura'], $item['altura'], $item['ajustada']], $item['arquivo']);

            $download = $this->get($item['url_download'])->assertOk();
            $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));
            $this->assertStringContainsString("imovel-{$imovel->id}-{$item['arquivo']}", $download->headers->get('Content-Disposition'));
            $bytes = file_get_contents($download->baseResponse->getFile()->getPathname());

            $galeria = $this->get($item['url'])->assertOk();
            $this->assertStringStartsWith('inline', $galeria->headers->get('Content-Disposition'));
            $this->assertSame($bytes, file_get_contents($galeria->baseResponse->getFile()->getPathname()), 'galeria = download');

            $this->assertSame(['largura' => $largura, 'altura' => $altura], ImagemLocal::dimensoes($bytes));
            $this->assertContains(ImagemLocal::formatoReal($bytes), ['jpg', 'png']);
            $this->assertSame($bytes, Storage::disk('local')->get($lista['fotos-para-prontos/'.$item['arquivo']]), 'ZIP = download');
            if ($zip) {
                $this->assertSame($bytes, $zip->getFromName('fotos-para-prontos/'.$item['arquivo']), 'ZIP real = download');
            }
        }

        // Originais preservados.
        $this->assertSame([640, 480], [$pequenaH->fresh()->largura, $pequenaH->fresh()->altura]);
        $this->assertSame([2400, 1800], [$grande->fresh()->largura, $grande->fresh()->altura]);
    }

    public function test_voltar_a_revisao_e_salvar_atualiza_relatorio_e_zip(): void
    {
        $imovel = $this->imovel();
        $a = $this->enviar($imovel, 'a.jpg', $this->bytesJpg(2400, 1800, 7));
        $b = $this->enviar($imovel, 'b.jpg', $this->bytesJpg(1000, 750, 8));
        $url = "/api/imoveis-staging/{$imovel->id}/fotos/{$a->id}/recorte";
        $this->postJson($url, ['x' => 0, 'y' => 0, 'largura' => 1600, 'altura' => 1200])->assertOk();

        $antes = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->json();
        $this->assertSame([1600, 1200], [$antes['fotos']['itens'][0]['largura'], $antes['fotos']['itens'][0]['altura']]);
        $this->assertStringContainsString('Foto 01: 01-CAPA.jpg · 1600 × 1200 px', $antes['texto_completo']);

        // De volta à revisão: desfaz o recorte e troca a capa.
        $this->deleteJson($url)->assertOk();
        $this->putJson("/api/imoveis-staging/{$imovel->id}/foto-capa", ['foto_id' => $b->id])->assertOk();

        $depois = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->json();
        $this->assertSame([$b->id, $a->id], array_column($depois['fotos']['itens'], 'id'));
        $this->assertSame([2400, 1800], [$depois['fotos']['itens'][1]['largura'], $depois['fotos']['itens'][1]['altura']]);
        $this->assertStringContainsString('Foto 02: 02-foto.jpg · 2400 × 1800 px', $depois['texto_completo']);

        $lista = collect(app(PacoteProntosService::class)->montarListaDeArquivos($imovel->fresh()))->pluck('origem', 'destino');
        $this->assertSame($b->caminho, $lista['fotos-para-prontos/01-CAPA.jpg']);
        $this->assertSame($a->caminho, $lista['fotos-para-prontos/02-foto.jpg']);
    }

    public function test_foto_que_nao_pode_ser_preparada_aparece_com_o_motivo(): void
    {
        $imovel = $this->imovel();
        $this->enviar($imovel, 'boa.jpg', $this->bytesJpg(800, 600, 1));
        $caminho = "imoveis-staging/{$imovel->id}/estranha.gif";
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        Storage::disk('local')->put($caminho, $gif);
        $imovel->fotos()->create(['caminho' => $caminho, 'ordem' => 2]);

        $dados = $this->getJson("/api/imoveis-staging/{$imovel->id}/pacote-prontos")->json();
        $this->assertCount(1, $dados['fotos']['itens']);
        $this->assertSame(2, $dados['fotos']['pendentes'][0]['numero']);
        $this->assertStringContainsString('JPG ou PNG', $dados['fotos']['pendentes'][0]['motivo']);
        $this->assertStringContainsString('Foto 2 da revisão: Precisa de ajuste: Formato GIF', $dados['texto_completo']);
    }

    // ------------------------------------------------------------------ tela

    public function test_revisar_fotos_vem_antes_de_gerar_relatorio_final(): void
    {
        $html = $this->get('/asap')->assertOk()->getContent();

        $revisaoFinal = strpos($html, 'id="screen-revisao-final"');
        $revisarFotos = strpos($html, 'id="screen-revisar-fotos"');
        $relatorio = strpos($html, 'id="screen-sucesso"');
        $this->assertTrue($revisaoFinal < $revisarFotos && $revisarFotos < $relatorio);

        $telaRevisaoFinal = substr($html, $revisaoFinal, $revisarFotos - $revisaoFinal);
        $this->assertStringContainsString('id="btn-ir-revisar-fotos">Revisar fotos</button>', $telaRevisaoFinal);
        $this->assertStringNotContainsString('id="btn-concluir"', $telaRevisaoFinal);

        $telaRevisarFotos = substr($html, $revisarFotos, $relatorio - $revisarFotos);
        $this->assertStringContainsString('id="btn-concluir">Gerar relatório final</button>', $telaRevisarFotos);
        $this->assertStringContainsString('800 × 600 px na horizontal ou 600 × 800 px na vertical', $telaRevisarFotos);
        $this->assertStringContainsString('id="btn-voltar-revisar-fotos"', $html);
    }
}
