<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Models\User;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\FatosAutorizadosService;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\ValidadorDescricaoService;
use App\Services\ValidadorQualidadeAnuncioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolaFaixaDeTamanho;
use Tests\TestCase;

/**
 * Fluxo estruturado da descrição: fatos autorizados normalizados →
 * geração → UMA revisão interna → validação factual. No máximo 2
 * chamadas à IA. Dados reais do staging 21.
 */
class FluxoGeracaoRevisaoTest extends TestCase
{
    use RefreshDatabase, IsolaFaixaDeTamanho;

    private const OBSERVACOES_CORRETOR_21 = "Semi mobiliado (armários planejados e guarda-roupas). Área de serviço. Piscina adulto e piscina infantil. Brinquedoteca. Salão de festas. Espaço gourmet. Portaria 24hs. ATENÇÃO: 'academia', 'piscina infantil', 'brinquedoteca', 'salão de festas' e 'espaço gourmet' não mapeados na lista fechada de diferenciais do Prontos — verificar dropdown 'Outros' antes de publicar.";

    /** Valores reais do staging 21 (análise de fotos). */
    private const OUTROS_FOTOS_21 = [
        'sacada/varanda com vista para prédios da cidade',
        'cooktop embutido na bancada em granito',
        'forno elétrico embutido',
        'armários planejados superiores e inferiores na cozinha',
        'lustre/pendente na sala de jantar',
        'cooktop embutido na ilha da cozinha',
        'bancada em granito/pedra natural',
        'sacada com esquadria de vidro e vista para a cidade',
        'lustre pendente na sala de jantar',
        'trilho de spots no teto da cozinha',
        'claraboia/sanca com iluminação zenital na cozinha',
        'sacada/varanda com vista para a cidade',
        'cooktop embutido na bancada da cozinha americana',
        'lustre pendente na sala',
        'sacada/varanda com grades visível pela porta de correr',
        'vista para a cidade a partir do quarto e da sala',
        'vista para a cidade com prédios ao fundo, visível pela janela do quarto',
        'porta de vidro temperado no banheiro',
        'sacada/varanda no quarto',
        'vista para a cidade com vários edifícios ao fundo',
        'ar condicionado no quarto',
        'sacada/varanda visível através da janela do quarto',
        'sacada/varanda gourmet fechada com vidro',
        'vista ampla para a cidade',
        'churrasqueira embutida com coifa preta na varanda',
        'bancada com pia e armários planejados na varanda',
        'sacada/varanda com fechamento em vidro',
        'vista panorâmica para a cidade',
        'churrasqueira na varanda',
        'bancada com cooktop na cozinha americana',
        'trilho de iluminação spot no teto',
    ];

    private const OBSERVACOES_VISUAIS_21 = [
        'cozinha integrada à sala com ilha central em granito e cooktop a gás',
        'armários planejados em cinza com detalhes em madeira escura, com portas de vidro e nichos abertos',
        'bancada em granito claro com cuba embutida e torneira tipo bridge',
        'forno elétrico embutido sob a bancada',
        'piso estilo madeira (porcelanato) em tom claro em toda a área social e cozinha',
        'sala de estar/jantar ampla com acesso a varanda por porta de correr',
        'varanda com guarda-corpo em gradil e vista para conjunto residencial urbano',
        'parede da sala em tom cinza contrastando com teto branco',
        'lustre pendente sobre a área de jantar',
        'área de serviço visível ao fundo da cozinha com porta de acesso',
        'cozinha integrada à sala com ilha central contendo cooktop',
        'armários planejados em cinza com acabamento amadeirado',
        'piso em porcelanato formato retangular em tom claro, estilo madeira',
        'sala ampla com acesso à sacada por porta de vidro',
        'porta de entrada com design ripado em branco',
        'paredes em tom cinza claro e branco',
        'ambiente sem mobília na sala, transmitindo amplitude',
        'vista para prédios da cidade visível pela sacada',
        'área de serviço com tanque, armário aéreo e ponto de gás, bem iluminada por janela com vista para outros edifícios',
        'área de serviço com porta de vidro temperado',
        'cozinha americana integrada à sala, com bancada em granito claro e cooktop de 5 bocas embutido',
        'sala integrada à varanda por porta de correr com vidro, ampla e bem iluminada',
        'piso em porcelanato claro na área de serviço e na sala',
        'paredes em tom cinza na sala/cozinha',
        'Cozinha com armários planejados em cinza e madeira, combinando módulos altos e baixos',
        'Bancada em granito claro com cooktop embutido e pia inox',
        'Abertura estilo cozinha americana com balcão em granito e barra de madeira integrada à área social',
        'Piso em porcelanato com efeito de madeira em toda a área',
        'Parede em cimento queimado na divisória entre cozinha e corredor',
        'Corredor amplo com iluminação embutida levando aos quartos',
        'Acabamento com rodapé branco e paredes em tom neutro',
        'corredor amplo com piso em porcelanato que imita madeira em tom claro',
        'parede com acabamento em concreto aparente/cimento queimado no corredor',
        'quarto vazio com boa entrada de luz natural e vista para a cidade',
        'sala com iluminação por trilho de spots e lustre pendente',
        'porta de correr ampla na sala com acesso à varanda',
        'piso da sala em porcelanato claro',
        'paredes em tom cinza nas áreas sociais',
        'imóvel aparenta estar vazio, sem mobília',
        'quartos sem móveis, em estado neutro e prontos para uso',
        'piso em porcelanato com textura que imita madeira em tom claro',
        'paredes em tom cinza/bege com rodapé branco',
        'janela com persiana de rolo no quarto com vista para a cidade',
        'boa iluminação natural no quarto com janela voltada para a cidade',
        'foto id=562 apresenta superexposição em parte da parede direita, dificultando a visualização',
        'quarto vazio com piso que imita madeira em tom claro',
        'janela com vista para prédios da cidade',
        'corredor de distribuição com iluminação embutida no teto',
        'porta de madeira escura (provavelmente armário embutido) visível no corredor',
        'banheiro com porta de vidro fumê e revestimento cinza',
        'sala/quarto com acesso à varanda por porta de correr e boa entrada de luz natural',
        'piso porcelanato em padrão claro em todos os ambientes visíveis',
        'rodapé branco em todos os ambientes',
        'quarto com porta de vidro deslizante dando acesso à varanda',
        'armário embutido com portas espelhadas no quarto',
        'piso tipo madeira (porcelanato) em tom claro nos quartos',
        'quarto secundário vazio com janela de correr e múltiplas tomadas',
        'banheiro com revestimento marmorizado no piso e box',
        'banheiro com gabinete planejado, cuba de apoio retangular e espelho amplo',
        'box de vidro temperado com perfil preto no banheiro',
        'parede do banheiro com textura cimento queimado aparente',
        'iluminação embutida no teto do banheiro com luminárias quadradas',
        'banheiro com acabamento em porcelanato marmorizado no piso e box',
        'cuba de apoio retangular com bancada em granito e gabinete planejado',
        'box de vidro temperado com perfil preto',
        'paredes do banheiro com revestimento em cimento queimado',
        'nicho embutido na parede do box',
        'porta interna com detalhes em friso horizontal e maçaneta preta',
        'quarto com armário embutido de portas deslizantes com espelho fumê e gavetas internas',
        'piso do quarto em porcelanato que imita madeira',
        'armário com iluminação interna de LED',
        'varanda ampla fechada com cortina de vidro',
        'revestimento em subway tile cinza na parede da área gourmet',
        'bancada em granito claro com pia redonda inox',
        'armários planejados em cinza com detalhe em madeira na varanda',
        'piso em porcelanato claro na varanda',
        'parede em tom escuro (grafite) em um dos ângulos da varanda',
        'cozinha americana integrada à sala com balcão em granito claro e extensão em madeira',
        'armários superiores da cozinha em tom azul acinzentado com detalhes em madeira',
        'piso estilo madeira (porcelanato ou similar) na sala/cozinha',
        'varanda ampla com piso em porcelanato branco e fechamento em vidro retrátil',
        'bancada com pia e cooktop embutido na varanda',
        'vista urbana ampla com vários prédios visível da varanda',
        'paredes em tom cinza nas áreas internas',
    ];

    /** Texto aprovado do staging 21 (todos os fatos obrigatórios na abertura). */
    private const APROVADA_21 = "Apartamento semimobiliado de 82 m², reformado, com três dormitórios — sendo uma suíte — e uma vaga coberta, disponível para locação no Tatuapé. A cozinha americana com armários planejados se integra à sala, enquanto a sacada com vista para a cidade proporciona amplitude e iluminação natural. Uma opção que combina conforto e praticidade no dia a dia.\n\n"
        ."O IMÓVEL\nSão três dormitórios, sendo uma suíte. O imóvel conta com armários planejados e guarda-roupas, além de ar-condicionado no dormitório principal. A cozinha possui armários superiores e inferiores e integração com a sala. Há também área de serviço e uma vaga coberta.\n\n"
        ."CONDOMÍNIO\nO condomínio oferece portaria 24 horas, piscinas adulto e infantil, brinquedoteca, salão de festas e espaço gourmet.\n\n"
        ."ACEITA PET\nMediante consulta ao proprietário.\n\n"
        .'Agende sua visita e conheça este apartamento no Tatuapé.';

    protected function setUp(): void
    {
        parent::setUp();

        // Assunto destes testes não é o tamanho (ver FaixaTamanhoDescricaoTest).
        $this->isolarFaixaDeTamanho();

        $this->partialMock(GeracaoTituloDescricaoService::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('aguardar')->andReturnNull();
        });
    }

    private function staging21(array $sobrescrever = []): ImovelStaging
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
            'banheiros' => 1,
            'salas' => 1,
            'vagas' => 1,
            'vagas_cobertura' => 'coberta',
            'em_condominio' => true,
            'estado_conservacao' => 'reformado',
            'condicao_mobilia' => 'semimobiliado',
            'diferenciais' => ['armario_embutido', 'cozinha_mobiliada', 'portaria', 'churrasqueira', 'cozinha_americana', 'piscina'],
            'diferenciais_fotos' => ['cozinha_americana', 'cozinha_mobiliada', 'armario_embutido', 'churrasqueira'],
            'diferenciais_outros_fotos' => self::OUTROS_FOTOS_21,
            'observacoes_visuais' => self::OBSERVACOES_VISUAIS_21,
            'observacoes_corretor' => self::OBSERVACOES_CORRETOR_21,
        ], $sobrescrever));
    }

    /** @return array<string, mixed> */
    private function montar(ImovelStaging $imovel): array
    {
        $fatos = app(ConsolidacaoFatosImovelService::class)->consolidar($imovel->fresh());

        return app(FatosAutorizadosService::class)->montar($imovel->fresh(), $fatos);
    }

    /** @return array<string, mixed>|null */
    private function fato(array $autorizados, string $texto): ?array
    {
        return collect($autorizados)->firstWhere('fato', $texto);
    }

    private function resposta(string $descricao): array
    {
        return ['content' => [['type' => 'tool_use', 'name' => 'gerar_descricao_imovel', 'input' => ['descricao' => $descricao]]], 'stop_reason' => 'tool_use'];
    }

    /** @param  string[]  $respostas */
    private function fakeIa(array $respostas, ?array &$enviados): void
    {
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados, $respostas) {
            $enviados[] = $request->data();

            return Http::response($this->resposta($respostas[min(count($enviados), count($respostas)) - 1]), 200);
        });
    }

    /** @return string[] */
    private function bloqueantes(ImovelStaging $imovel, string $texto): array
    {
        return array_column(ValidadorDescricaoService::bloqueantes(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto)), 'codigo');
    }

    // ==================================================================
    // 1. Fatos com localização ou abrangência não informada
    // ==================================================================

    public function test_armarios_e_guarda_roupas_do_staging_21_tem_localizacao_e_abrangencia_nao_informadas(): void
    {
        $autorizados = $this->montar($this->staging21())['fatos_autorizados'];

        $armarios = $this->fato($autorizados, 'armários planejados e guarda-roupas');
        $this->assertNotNull($armarios);
        $this->assertSame(['corretor'], $armarios['origem']);
        $this->assertSame('imovel', $armarios['escopo']);
        $this->assertNull($armarios['ambiente']);
        $this->assertSame('nao_informada', $armarios['abrangencia']);

        // Cômodo informado na fonte: um ambiente, sem o trecho de local no fato.
        $ar = $this->fato($autorizados, 'ar-condicionado');
        $this->assertSame(['dormitório', 'um_ambiente', ['fotos']], [$ar['ambiente'], $ar['abrangencia'], $ar['origem']]);
        $cozinha = $this->fato($autorizados, 'armários planejados superiores e inferiores');
        $this->assertSame(['cozinha', 'um_ambiente'], [$cozinha['ambiente'], $cozinha['abrangencia']]);
        $this->assertSame(['corretor', 'fotos'], $cozinha['origem']);

        // Apoio das fotos: nunca na abertura.
        $luz = collect($autorizados)->first(fn ($f) => $f['origem'] === ['fotos (apoio)']);
        $this->assertFalse($luz['abertura']);

        // Escopos: lazer e portaria no condomínio; churrasqueira sem confirmação fica fora.
        $this->assertSame('condominio', $this->fato($autorizados, 'portaria 24 horas')['escopo']);
        $this->assertSame('condominio', $this->fato($autorizados, 'piscina adulto e piscina infantil')['escopo']);
        $this->assertDoesNotMatchRegularExpression('/churrasqueira|aten[cç][aã]o|verificar|dropdown|academia/iu', json_encode($autorizados, JSON_UNESCAPED_UNICODE));

        foreach ($autorizados as $f) {
            $this->assertContains($f['abrangencia'], FatosAutorizadosService::ABRANGENCIAS);
            $this->assertContains($f['escopo'], ['imovel', 'condominio', 'localizacao']);
        }
    }

    public static function abrangencias(): array
    {
        return [
            'um cômodo' => ['Ar-condicionado no quarto.', 'ar-condicionado', 'dormitório', 'um_ambiente'],
            'todos' => ['Armários em todos os quartos.', 'armários', 'dormitório', 'todos'],
            'alguns' => ['Armários em alguns quartos.', 'armários', 'dormitório', 'alguns_ambientes'],
            'plural sem quantificador' => ['Armários nos quartos.', 'armários', 'dormitório', 'nao_informada'],
            'sem cômodo' => ['Armários planejados.', 'armários planejados', null, 'nao_informada'],
        ];
    }

    #[DataProvider('abrangencias')]
    public function test_abrangencia_vem_so_do_que_a_fonte_informa(string $observacao, string $fato, ?string $ambiente, string $abrangencia): void
    {
        $imovel = $this->staging21(['observacoes_corretor' => $observacao, 'diferenciais' => [], 'diferenciais_fotos' => [], 'diferenciais_outros_fotos' => [], 'observacoes_visuais' => []]);
        $f = $this->fato($this->montar($imovel)['fatos_autorizados'], $fato);

        $this->assertNotNull($f, $observacao);
        $this->assertSame([$ambiente, $abrangencia], [$f['ambiente'], $f['abrangencia']], $observacao);
    }

    public function test_ia_recebe_fatos_normalizados_e_nunca_as_frases_brutas(): void
    {
        $imovel = $this->staging21();
        $this->fakeIa([self::APROVADA_21], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $contexto = json_decode($enviados[0]['messages'][0]['content'], true);
        foreach (['observacoes_corretor', 'observacoes_fotograficas_auxiliares', 'diferenciais', 'diferenciais_outros', 'localizacao_corretor'] as $bruto) {
            $this->assertArrayNotHasKey($bruto, $contexto, $bruto);
        }
        $json = json_encode($contexto, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Semi mobiliado (', $json);
        $this->assertStringNotContainsString('ar condicionado no quarto', $json);
        $this->assertStringNotContainsString('ATENÇÃO', $json);
        $armarios = $this->fato($contexto['fatos_autorizados'], 'armários planejados e guarda-roupas');
        $this->assertSame(['fato', 'origem', 'escopo', 'ambiente', 'abrangencia', 'abertura'], array_keys($armarios));
        $this->assertNull($armarios['ambiente']);
        $this->assertSame('nao_informada', $armarios['abrangencia']);
    }

    // ==================================================================
    // 2. Obrigatoriedade dos dados no primeiro parágrafo
    // ==================================================================

    public function test_fatos_obrigatorios_da_abertura_do_staging_21_sao_enviados_separadamente(): void
    {
        $imovel = $this->staging21();
        $this->assertSame(
            ['apartamento', '82 m²', 'reformado', 'semimobiliado', 'locação', 'Tatuapé', '3 dormitórios', '1 suíte', '1 vaga coberta'],
            array_column($this->montar($imovel)['abertura_obrigatoria'], 'fato')
        );

        $this->fakeIa([self::APROVADA_21], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();
        $this->assertSame(
            ['apartamento', '82 m²', 'reformado', 'semimobiliado', 'locação', 'Tatuapé', '3 dormitórios', '1 suíte', '1 vaga coberta'],
            json_decode($enviados[0]['messages'][0]['content'], true)['abertura_obrigatoria']
        );
    }

    public static function fatosRetiradosDaAbertura(): array
    {
        return [
            'tipo' => ['Apartamento semimobiliado', 'Imóvel semimobiliado', 'apartamento'],
            'área' => ['de 82 m², reformado', 'reformado', '82 m²'],
            'estado' => [' reformado,', '', 'reformado'],
            'mobília' => ['Apartamento semimobiliado de', 'Apartamento de', 'semimobiliado'],
            'finalidade' => [', disponível para locação no Tatuapé', ', no Tatuapé', 'locação'],
            'bairro' => ['locação no Tatuapé. A cozinha', 'locação. A cozinha', 'Tatuapé'],
            'dormitórios' => ['com três dormitórios — sendo uma suíte — e', 'com uma suíte e', '3 dormitórios'],
            'suíte' => ['três dormitórios — sendo uma suíte — e', 'três dormitórios e', '1 suíte'],
            'vaga' => [' e uma vaga coberta, disponível', ', disponível', '1 vaga coberta'],
            'cobertura da vaga' => ['uma vaga coberta, disponível', 'uma vaga, disponível', '1 vaga coberta'],
        ];
    }

    #[DataProvider('fatosRetiradosDaAbertura')]
    public function test_cada_fato_obrigatorio_ausente_da_abertura_gera_so_aviso(string $de, string $para, string $fatoFaltante): void
    {
        $imovel = $this->staging21();
        $this->assertSame([], $this->bloqueantes($imovel, self::APROVADA_21));

        [$abertura, $resto] = explode("\n\nO IMÓVEL", self::APROVADA_21, 2);
        $texto = str_replace($de, $para, $abertura)."\n\nO IMÓVEL".$resto;
        $this->assertNotSame(self::APROVADA_21, $texto);

        // Abertura sem todos os atributos do cadastro: aviso, nunca bloqueio.
        $violacao = collect(app(ValidadorDescricaoService::class)->validar($imovel->fresh(), $texto))->firstWhere('codigo', 'abertura_incompleta');
        $this->assertNotNull($violacao);
        $this->assertFalse($violacao['bloqueante']);
        $this->assertStringContainsString($fatoFaltante, $violacao['mensagem']);
        $this->assertSame([], $this->bloqueantes($imovel, $texto));
    }

    public function test_fato_obrigatorio_so_no_corpo_e_salvo_sem_revisao(): void
    {
        $imovel = $this->staging21();
        // "reformado" só em O IMÓVEL: aviso, e o texto factual é salvo.
        $rascunho = str_replace(['de 82 m², reformado, com', 'Há também área de serviço'], ['de 82 m², com', 'O imóvel foi reformado e há também área de serviço'], self::APROVADA_21);
        $this->assertSame([], $this->bloqueantes($imovel, $rascunho));

        $this->fakeIa([$rascunho, self::APROVADA_21], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $enviados);
        $this->assertSame($rascunho, $imovel->fresh()->descricao_gerada);
    }

    // ==================================================================
    // 3. DIFERENCIAIS opcional; repetição moderada nunca bloqueia
    // ==================================================================

    public function test_diferenciais_que_repete_abertura_nao_bloqueia(): void
    {
        $imovel = $this->staging21();
        // Reprodução da 2ª geração real: repete reformado, semimobiliado e armários.
        $repetitiva = str_replace("\n\nACEITA PET", "\n\nDIFERENCIAIS\nReformado e semimobiliado — com armários planejados e guarda-roupas —, o apartamento dispensa obras ou adaptações.\n\nACEITA PET", self::APROVADA_21);

        $this->assertSame([], $this->bloqueantes($imovel, $repetitiva));
    }

    public function test_diferenciais_e_opcional_e_aceito_com_fato_ainda_nao_mencionado(): void
    {
        $imovel = $this->staging21();
        // Sem a seção: válido.
        $this->assertNotContains('diferenciais_repetidos', $this->bloqueantes($imovel, self::APROVADA_21));
        $this->assertStringNotContainsString('DIFERENCIAIS', self::APROVADA_21);

        // Com fato autorizado ainda não dito (área de serviço sai de O IMÓVEL).
        $comNovo = str_replace(
            ['Há também área de serviço e uma vaga coberta.', "\n\nACEITA PET"],
            ['Há também uma vaga coberta.', "\n\nDIFERENCIAIS\nA área de serviço separada facilita a rotina da casa.\n\nACEITA PET"],
            self::APROVADA_21
        );
        $this->assertNotContains('diferenciais_repetidos', $this->bloqueantes($imovel, $comNovo));
    }

    // ==================================================================
    // 4. Revisão não introduz fatos
    // ==================================================================

    public function test_fatos_introduzidos_detecta_fato_numero_e_conceito_novos(): void
    {
        $autorizados = $this->montar($this->staging21())['fatos_autorizados'];
        $rascunho = str_replace(' Há também área de serviço e uma vaga coberta.', ' Há também uma vaga coberta.', self::APROVADA_21);

        $this->assertSame([], FatosAutorizadosService::fatosIntroduzidos($rascunho, $rascunho, $autorizados));
        $this->assertSame(['área de serviço'], FatosAutorizadosService::fatosIntroduzidos($rascunho, self::APROVADA_21, $autorizados));
        $this->assertContains('número 2', FatosAutorizadosService::fatosIntroduzidos($rascunho, str_replace('uma vaga coberta.', 'uma vaga coberta para 2 carros.', $rascunho), $autorizados));
        $this->assertContains('fechadura eletrônica', FatosAutorizadosService::fatosIntroduzidos($rascunho, str_replace('Há também', 'Há fechadura eletrônica e também', $rascunho), $autorizados));

        // Reescrever sem fato novo (ordem, sinônimos, cortes) não é introduzir.
        $reescrita = str_replace('Uma opção que combina conforto e praticidade no dia a dia.', 'Conforto e praticidade para a rotina.', $rascunho);
        $this->assertSame([], FatosAutorizadosService::fatosIntroduzidos($rascunho, $reescrita, $autorizados));

        // Completar a abertura obrigatória com dado do cadastro é permitido.
        $semLocacao = str_replace(', disponível para locação no Tatuapé', ', no Tatuapé', $rascunho);
        $this->assertSame([], FatosAutorizadosService::fatosIntroduzidos($semLocacao, $rascunho, $autorizados));
    }

    // ==================================================================
    // 5. Uma única chamada; nada é descartado por divergência
    // ==================================================================

    public function test_texto_com_erro_objetivo_e_salvo_em_uma_chamada_e_o_ponto_aparece(): void
    {
        $imovel = $this->staging21();
        $comErro = str_replace('São três dormitórios', 'São quatro dormitórios', self::APROVADA_21);
        $this->assertContains('contradicao_quantidade', $this->bloqueantes($imovel, $comErro));

        $this->fakeIa([$comErro, self::APROVADA_21], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame(1, GeracaoTituloDescricaoService::MAX_CHAMADAS_IA);
        $this->assertCount(1, $enviados);
        $this->assertSame('gerar_descricao_imovel', $enviados[0]['tool_choice']['name']);
        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        $this->assertSame($comErro, $imovel->fresh()->descricao_gerada);

        $revisao = $this->getJson("/api/imoveis-staging/{$imovel->id}/status-descricao")->json('revisao_descricao');
        $this->assertContains('A quantidade de dormitórios está diferente do cadastro.', $revisao['pontos']);
        $this->assertTrue($revisao['impede_concluir']);
    }

    public function test_falha_de_transporte_marca_erro_sem_segunda_chamada(): void
    {
        $imovel = $this->staging21();
        $enviados = [];
        Http::fake(function (Request $request) use (&$enviados) {
            $enviados[] = $request->data();
            throw new ConnectionException('timeout');
        });

        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertCount(1, $enviados);
        $this->assertSame(ImovelStaging::DESCRICAO_ERRO, $imovel->fresh()->descricao_geracao_status);
        $this->assertNull($imovel->fresh()->descricao_gerada);
    }

    // ==================================================================
    // 6. Aprovação não usa a pontuação de qualidade; regras factuais intactas
    // ==================================================================

    public function test_aprovacao_da_descricao_nao_depende_da_pontuacao_de_qualidade(): void
    {
        // Cadastro com pendências (condomínio/IPTU/visita não definidos):
        // a pontuação geral cai, mas não decide a descrição.
        $imovel = $this->staging21();
        $this->assertNotSame([], app(ValidadorQualidadeAnuncioService::class)->validar($imovel->fresh())['bloqueios']);
        $this->mock(ValidadorQualidadeAnuncioService::class, fn ($mock) => $mock->shouldNotReceive('validar'));

        $this->fakeIa([self::APROVADA_21], $enviados);
        $this->postJson("/api/imoveis-staging/{$imovel->id}/gerar-titulo-descricao")->assertOk();

        $this->assertSame(ImovelStaging::DESCRICAO_CONCLUIDA, $imovel->fresh()->descricao_geracao_status);
        $this->assertSame(self::APROVADA_21, $imovel->fresh()->descricao_gerada);
    }

    public function test_regras_factuais_atuais_continuam_bloqueando_no_texto_revisado(): void
    {
        $imovel = $this->staging21();
        foreach ([
            'mobiliado' => ['Apartamento semimobiliado de', 'Apartamento mobiliado de'],
            'banheiro além da suíte' => ['São três dormitórios, sendo uma suíte.', 'São três dormitórios, sendo uma suíte, e banheiro social.'],
            'lazer completo' => ['O condomínio oferece portaria', 'O condomínio oferece lazer completo, com portaria'],
            'cozinha equipada' => ['A cozinha possui armários', 'A cozinha equipada possui armários'],
            'quantidade divergente' => ['São três dormitórios', 'São quatro dormitórios'],
            'churrasqueira sem confirmação' => ['salão de festas e espaço gourmet.', 'salão de festas, churrasqueira e espaço gourmet.'],
        ] as $regra => [$de, $para]) {
            $texto = str_replace($de, $para, self::APROVADA_21);
            $this->assertNotSame(self::APROVADA_21, $texto, $regra);
            $this->assertNotSame([], $this->bloqueantes($imovel, $texto), $regra);
        }
        $this->assertSame([], $this->bloqueantes($imovel, self::APROVADA_21));
    }
}
