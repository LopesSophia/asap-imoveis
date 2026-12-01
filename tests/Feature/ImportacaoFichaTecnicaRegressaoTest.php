<?php

namespace Tests\Feature;

use App\Models\ImovelStaging;
use App\Services\Pdf\LeitorPdf;
use App\Services\Pdf\LeitorPdfSmalot;
use App\Services\Pdf\LeitorTextoPdf;
use App\Services\Pdf\LeituraPdfException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use ReflectionProperty;
use Symfony\Component\Mime\MimeTypes;
use Tests\Concerns\GeraFichaTecnicaPdf;
use Tests\TestCase;

/**
 * Regressão do teste real na tela: a importação da ficha da Lopes falhou
 * com "Não foi possível ler esta ficha automaticamente".
 *
 * Causa: o servidor em uso (php artisan serve com o PHP 8.3.33 do Laragon)
 * não carrega a extensão php_fileinfo. As regras "mimes"/"mimetypes" da
 * validação do upload adivinham o tipo do arquivo com ela e lançavam
 * LogicException ("Unable to guess the MIME type...") → HTTP 500 antes de
 * o PDF ser lido; a tela mostrava qualquer falha como "ficha ilegível".
 * Os testes não pegavam porque UploadedFile::fake() informa o MIME sem
 * consultar o fileinfo.
 *
 * Aqui: (1) upload REAL num ambiente sem nenhum detector de MIME; (2) PDF
 * com a mesma estrutura do arquivo real (palavras soltas, acentos partidos,
 * TrueType WinAnsi sem /ToUnicode, marcadores Type0) lido pelo
 * smalot/pdfparser. Proprietário fictício; nenhuma chamada externa.
 */
class ImportacaoFichaTecnicaRegressaoTest extends TestCase
{
    use GeraFichaTecnicaPdf;
    use RefreshDatabase;

    private const URL = '/api/importar-ficha-tecnica';

    /** @var array<int, string> */
    private array $logs = [];

    /** @var array<int, string> */
    private array $temporarios = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $evento) {
            $this->logs[] = $evento->message.' '.json_encode($evento->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
    }

    protected function tearDown(): void
    {
        MimeTypes::setDefault(new MimeTypes);
        foreach ($this->temporarios as $arquivo) {
            @unlink($arquivo);
        }
        parent::tearDown();
    }

    /** Simula o PHP sem php_fileinfo: nenhum detector de MIME disponível. */
    private function semDetectorDeMime(): void
    {
        $semDetector = new MimeTypes;
        (new ReflectionProperty(MimeTypes::class, 'guessers'))->setValue($semDetector, []);
        MimeTypes::setDefault($semDetector);
    }

    /** Upload REAL (não fake): o tipo passa pelo detector de MIME do Symfony. */
    private function enviarArquivoReal(string $conteudo, string $nome): TestResponse
    {
        $caminho = tempnam(sys_get_temp_dir(), 'ficha');
        file_put_contents($caminho, $conteudo);
        $this->temporarios[] = $caminho;

        return $this->post(self::URL, ['ficha' => new UploadedFile($caminho, $nome, null, null, true)], ['Accept' => 'application/json']);
    }

    public function test_importa_sem_a_extensao_fileinfo_do_php(): void
    {
        $this->semDetectorDeMime();

        $resposta = $this->enviarArquivoReal($this->gerarPdfEstiloWord($this->linhasFichaEstiloWord()), 'FICHA TÉCNICA DE IMÓVEL - 6.pdf');

        $resposta->assertOk();
        $this->assertSame('Avenida Vereador José Diniz', $resposta->json('dados.logradouro'));
        $this->assertSame(2, $resposta->json('dados.banheiros'));

        // Rejeição de não-PDF continua valendo, também sem fileinfo.
        $this->enviarArquivoReal('apenas texto', 'ficha.txt')
            ->assertStatus(422)
            ->assertJsonPath('errors.ficha.0', 'Envie a ficha técnica em formato PDF.');
        $this->enviarArquivoReal('apenas texto', 'ficha.pdf')
            ->assertStatus(422)
            ->assertJsonPath('errors.ficha.0', 'Envie a ficha técnica em formato PDF.');

        $this->assertSame([], $this->logs, 'nenhum erro 500 nem log');
    }

    public function test_smalot_le_o_pdf_com_a_estrutura_do_word_sem_juntar_nem_partir_palavras(): void
    {
        $pdf = $this->gerarPdfEstiloWord($this->linhasFichaEstiloWord());
        $texto = fn (array $linhas) => array_map(fn (array $l) => implode(' | ', array_column($l, 'texto')), $linhas);

        $smalot = $texto((new LeitorPdfSmalot)->linhas($pdf));

        $this->assertContains('Obrigado por nos escolher para alugar ou vender seu imóvel!', $smalot);
        $this->assertContains('Transação | Finalidade | Tipo', $smalot);
        $this->assertContains('Locação | Residencial | Apartamento', $smalot);
        $this->assertContains('Área útil (m²) | Ano de construção', $smalot);
        $this->assertContains('Cozinha | Área de serviço | Dependência de serviço | Banheiro de serviço', $smalot);
        // Marcador (Type0 SymbolMT) colado ao texto, como no PDF real.
        $this->assertContains("\u{F0B7} avaliar o imóvel com precisão", $smalot);
        foreach ($smalot as $linha) {
            $this->assertStringNotContainsString('escolherpara', $linha);
            $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F] [a-z]/u', str_replace(["\u{F0B7} ", 'à '], '', $linha), "palavra partida: {$linha}");
        }

        // Mesmo resultado do leitor interno (reserva).
        $this->assertSame($smalot, $texto((new LeitorTextoPdf)->linhas($pdf)));
    }

    public function test_endpoint_importa_o_pdf_estilo_word_sem_dados_pessoais(): void
    {
        $resposta = $this->post(self::URL, [
            'ficha' => UploadedFile::fake()->createWithContent('ficha.pdf', $this->gerarPdfEstiloWord($this->linhasFichaEstiloWord())),
        ], ['Accept' => 'application/json'])->assertOk();

        $dados = $resposta->json('dados');
        $this->assertEquals(
            [
                'negociacao' => 'locacao', 'utilizacao' => 'residencial', 'tipo_imovel' => 'apartamento',
                'logradouro' => 'Avenida Vereador José Diniz', 'numero' => '2275', 'complemento' => 'Apto 32',
                'bairro' => 'Brooklin', 'cidade' => 'São Paulo', 'estado' => 'SP', 'cep' => '04603-001',
                'quartos' => 2, 'suites' => 1, 'banheiros' => 2, 'salas' => 1, 'vagas' => 1,
                'vagas_cobertura' => 'coberta', 'condicao_mobilia' => 'semimobiliado', 'ano_construcao' => 2022,
            ],
            array_intersect_key($dados, array_flip(['negociacao', 'utilizacao', 'tipo_imovel', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'estado', 'cep', 'quartos', 'suites', 'banheiros', 'salas', 'vagas', 'vagas_cobertura', 'condicao_mobilia', 'ano_construcao']))
        );
        $this->assertEquals([66, 5200, 1000, 370], [$dados['metragem'], $dados['valor'], $dados['condominio'], $dados['iptu']]);
        $this->assertStringContainsString('Amenidades do condomínio: academia, piscina, espaço gourmet, pet ground, portaria 24 horas, salão de festas.', $dados['observacoes_corretor']);
        $this->assertEqualsCanonicalizing(['nome_edificio', 'estado_conservacao'], $resposta->json('campos_ausentes'));

        foreach ([self::PROPRIETARIO_NOME, self::PROPRIETARIO_CPF, self::PROPRIETARIO_RG, self::PROPRIETARIO_EMAIL, self::PROPRIETARIO_CELULAR, '91234-5678'] as $pessoal) {
            $this->assertStringNotContainsString($pessoal, $resposta->getContent());
            $this->assertStringNotContainsString($pessoal, implode("\n", $this->logs));
        }
        $this->assertSame(0, ImovelStaging::count(), 'importar não cria staging');
        Http::assertNothingSent();
    }

    public function test_smalot_e_o_leitor_principal_e_o_interno_so_entra_se_ele_falhar(): void
    {
        $pdf = $this->gerarPdfEstiloWord($this->linhasFichaEstiloWord());

        $reservaNaoUsada = Mockery::mock(LeitorTextoPdf::class);
        $reservaNaoUsada->shouldNotReceive('linhas');
        $this->assertNotSame([], (new LeitorPdf(new LeitorPdfSmalot, $reservaNaoUsada))->linhas($pdf));

        $principalComFalha = Mockery::mock(LeitorPdfSmalot::class);
        $principalComFalha->shouldReceive('linhas')->once()->andThrow(new LeituraPdfException('falha simulada'));
        $linhas = (new LeitorPdf($principalComFalha, new LeitorTextoPdf))->linhas($pdf);
        $this->assertContains('Brooklin | São Paulo | SP | 04603-001', array_map(fn (array $l) => implode(' | ', array_column($l, 'texto')), $linhas));
    }
}
