<?php

namespace App\Http\Controllers;

use App\Exceptions\RecorteFotoException;
use App\Http\Requests\StoreImovelStagingFotoRequest;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Services\RecorteFotoService;
use App\Services\RevisaoFotosService;
use App\Services\EntregaFotoService;
use App\Services\PacoteProntosService;
use App\Support\ArmazenamentoFotos;
use App\Support\ImagemLocal;
use App\Support\MetadadosFoto;
use App\Support\RegraFotosImovel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Revisão das fotos para a entrega: contagem de prontas x mínimo, fotos
 * fora do padrão, possíveis duplicadas (recomendação, nunca bloqueio),
 * recorte local, substituição e download da versão ativa.
 */
class ImovelStagingFotoRevisaoController extends Controller
{
    public function __construct(
        private readonly RevisaoFotosService $revisao,
        private readonly RecorteFotoService $recortes,
    ) {}

    public function show(ImovelStaging $imovelStaging): JsonResponse
    {
        return response()->json($this->revisao->resumo($imovelStaging));
    }

    /** Estado do recorte da foto (para reajustar): base, dimensões e área atual. */
    public function recorte(ImovelStaging $imovelStaging, ImovelStagingFoto $foto): JsonResponse
    {
        $this->garantirPertencimento($imovelStaging, $foto);

        return response()->json($this->dadosRecorte($foto));
    }

    /**
     * "Cortar": sem corpo, aplica o melhor recorte sugerido; com
     * sugestao=N, a N-ésima sugestão; com x/y/largura/altura, o ajuste
     * manual. Em todos os casos o resultado já fica ativo.
     */
    public function cortar(Request $request, ImovelStaging $imovelStaging, ImovelStagingFoto $foto): JsonResponse
    {
        $this->garantirPertencimento($imovelStaging, $foto);

        $dados = $request->validate([
            'sugestao' => ['nullable', 'integer', 'min:0', 'max:100'],
            'par_foto_id' => ['nullable', 'integer'],
            'x' => ['nullable', 'required_with:largura', 'numeric', 'min:0'],
            'y' => ['nullable', 'required_with:largura', 'numeric', 'min:0'],
            'largura' => ['nullable', 'numeric', 'min:1'],
            'altura' => ['nullable', 'required_with:largura', 'numeric', 'min:1'],
        ]);

        $manual = isset($dados['largura'])
            ? ['x' => $dados['x'], 'y' => $dados['y'], 'largura' => $dados['largura'], 'altura' => $dados['altura']]
            : null;

        try {
            $this->recortes->aplicar($foto, $manual, (int) ($dados['sugestao'] ?? 0), $this->areaDoPar($imovelStaging, $dados['par_foto_id'] ?? null));
        } catch (RecorteFotoException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'sem_recorte_adequado' => $e->semRecorteAdequado,
                'sugestao_substituicao' => RegraFotosImovel::sugestaoSubstituicao($imovelStaging),
            ], 422);
        }

        $foto->refresh();

        return response()->json([
            ...$this->dadosRecorte($foto),
            'revisao' => $this->revisao->resumo($imovelStaging),
        ]);
    }

    public function desfazerRecorte(ImovelStaging $imovelStaging, ImovelStagingFoto $foto): JsonResponse
    {
        $this->garantirPertencimento($imovelStaging, $foto);

        try {
            $this->recortes->desfazer($foto);
        } catch (RecorteFotoException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $foto->refresh();

        return response()->json([
            'foto' => $foto,
            'revisao' => $this->revisao->resumo($imovelStaging),
        ]);
    }

    /** "São fotos diferentes": o par deixa de ser sinalizado. */
    public function ignorarDuplicidade(Request $request, ImovelStaging $imovelStaging): JsonResponse
    {
        $dados = $request->validate([
            'fotos' => ['required', 'array', 'size:2'],
            'fotos.*' => ['integer'],
        ]);

        $ids = $imovelStaging->fotos()->whereIn('id', $dados['fotos'])->pluck('id')->all();
        abort_if(count($ids) !== 2, 404);

        $chave = RevisaoFotosService::chavePar($ids[0], $ids[1]);
        $ignoradas = $imovelStaging->duplicidades_ignoradas ?? [];
        if (! in_array($chave, $ignoradas, true)) {
            $ignoradas[] = $chave;
            $imovelStaging->update(['duplicidades_ignoradas' => $ignoradas]);
        }

        return response()->json($this->revisao->resumo($imovelStaging));
    }

    /**
     * "Substituir foto": a nova foto entra na mesma posição (e como capa,
     * se a antiga era a capa); a antiga sai com suas versões.
     */
    public function substituir(StoreImovelStagingFotoRequest $request, ImovelStaging $imovelStaging, ImovelStagingFoto $foto): JsonResponse
    {
        $this->garantirPertencimento($imovelStaging, $foto);

        $arquivos = $request->file('fotos');
        abort_if(count($arquivos) !== 1, 422, 'Envie uma única foto para substituir.');

        $arquivo = $arquivos[0];
        $caminho = ArmazenamentoFotos::salvarUpload($arquivo, "imoveis/{$imovelStaging->id}");
        $meta = MetadadosFoto::calcularDeBytes((string) file_get_contents($arquivo->getRealPath()));

        $caminhosAntigos = array_filter([$foto->caminho, ...$foto->edicoes()->pluck('caminho_arquivo_editado')->all()]);

        $nova = DB::transaction(function () use ($imovelStaging, $foto, $caminho, $meta) {
            $eraCapa = (int) $imovelStaging->foto_capa_id === $foto->id;

            $nova = $imovelStaging->fotos()->create([
                'caminho' => $caminho,
                'ordem' => $foto->ordem,
                ...$meta,
            ]);

            $foto->delete();

            if ($eraCapa) {
                $imovelStaging->update(['foto_capa_id' => $nova->id]);
            }

            return $nova;
        });

        foreach ($caminhosAntigos as $antigo) {
            ArmazenamentoFotos::apagar($antigo);
        }
        app(EntregaFotoService::class)->apagarAjustes($foto);

        $imovelStaging->refresh()->invalidarAnaliseFotografica();

        return response()->json([
            'foto' => $nova->fresh(),
            'substituida_id' => $foto->id,
            'total_fotos' => $imovelStaging->fotos()->count(),
            'revisao' => $this->revisao->resumo($imovelStaging),
        ], 201);
    }

    /**
     * Download individual da versão ATIVA (recorte ou remoção aprovada,
     * senão o original), já conferida: JPG/PNG real e pelo menos 800 × 600 px.
     * Se a versão ativa for menor, entrega a cópia 800 × 600 px gerada pelo
     * sistema — o mesmo arquivo que vai no ZIP.
     */
    public function download(Request $request, ImovelStaging $imovelStaging, ImovelStagingFoto $foto, PacoteProntosService $pacote): BinaryFileResponse|JsonResponse
    {
        $this->garantirPertencimento($imovelStaging, $foto);

        $entrega = $pacote->fotosDeEntrega($imovelStaging);
        $item = collect($entrega['prontas'])->first(fn (array $i) => (int) $i['foto']->id === (int) $foto->id);

        if ($item === null) {
            $pendente = collect($entrega['pendentes'])->first(fn (array $i) => (int) $i['foto']->id === (int) $foto->id);
            abort_if($pendente === null, 404);

            return response()->json(['message' => "Foto {$pendente['numero_revisao']} precisa de ajuste: {$pendente['problema']}"], 422);
        }

        $absoluto = ArmazenamentoFotos::caminhoAbsoluto($item['entrega']['caminho']);
        abort_if($absoluto === null, 404);

        $formato = $item['entrega']['formato'];
        // Mesmo nome do arquivo no ZIP (fotos-para-prontos/NN-...), com o imóvel na frente.
        $nome = sprintf('imovel-%d-%s', $imovelStaging->id, $item['nome']);

        $resposta = new BinaryFileResponse($absoluto, 200, [
            'Content-Type' => $formato === ImagemLocal::FORMATO_PNG ? 'image/png' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ], false);
        // ?visualizar=1: a galeria do relatório mostra exatamente este arquivo.
        $resposta->setContentDisposition($request->boolean('visualizar') ? 'inline' : 'attachment', $nome);
        $resposta->headers->addCacheControlDirective('no-store');

        return $resposta;
    }

    private function dadosRecorte(ImovelStagingFoto $foto): array
    {
        $foto->loadMissing('edicaoAtiva');
        $ativa = $foto->edicaoAtiva;
        $recortada = $ativa?->tipo === ImovelStagingFotoEdicao::TIPO_RECORTE;
        [$caminhoBase, $anteriorId] = $this->recortes->base($foto);

        $metaBase = MetadadosFoto::calcular($caminhoBase);

        return [
            'foto' => $foto,
            'recortada' => $recortada,
            'recorte' => $recortada ? $ativa->recorte : null,
            'url_base' => $anteriorId !== null
                ? route('fotos.edicao.arquivo', ['imovelStaging' => $foto->imovel_staging_id, 'foto' => $foto->id, 'edicao' => $anteriorId])
                : $foto->url_original,
            'base_largura' => $metaBase['largura'] ?? null,
            'base_altura' => $metaBase['altura'] ?? null,
            // Mínimo na orientação da base (o servidor também aceita a outra orientação).
            'minimo' => MetadadosFoto::minimoPara((int) ($metaBase['largura'] ?? 0), (int) ($metaBase['altura'] ?? 0)),
        ];
    }

    /**
     * Se a outra foto do par já está recortada, o novo recorte evita a mesma área.
     *
     * @return array{x: float, y: float, largura: float, altura: float}|null
     */
    private function areaDoPar(ImovelStaging $imovelStaging, ?int $parId): ?array
    {
        if ($parId === null) {
            return null;
        }

        $par = $imovelStaging->fotos()->with('edicaoAtiva')->find($parId);
        $recorte = $par?->edicaoAtiva?->tipo === ImovelStagingFotoEdicao::TIPO_RECORTE ? $par->edicaoAtiva->recorte : null;

        if (! is_array($recorte) || empty($recorte['base_largura']) || empty($recorte['base_altura'])) {
            return null;
        }

        return [
            'x' => $recorte['x'] / $recorte['base_largura'],
            'y' => $recorte['y'] / $recorte['base_altura'],
            'largura' => $recorte['largura'] / $recorte['base_largura'],
            'altura' => $recorte['altura'] / $recorte['base_altura'],
        ];
    }

    private function garantirPertencimento(ImovelStaging $imovelStaging, ImovelStagingFoto $foto): void
    {
        abort_if($foto->imovel_staging_id !== $imovelStaging->id, 404);
    }
}
