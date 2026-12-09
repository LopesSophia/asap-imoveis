<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreImovelStagingFotoRequest;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Services\RevisaoFotosService;
use App\Services\EntregaFotoService;
use App\Support\ArmazenamentoFotos;
use App\Support\MetadadosFoto;
use Illuminate\Http\JsonResponse;

class ImovelStagingFotoController extends Controller
{
    public function store(StoreImovelStagingFotoRequest $request, ImovelStaging $imovelStaging, RevisaoFotosService $revisao): JsonResponse
    {
        $proximaOrdem = ($imovelStaging->fotos()->max('ordem') ?? 0) + 1;

        $fotosSalvas = [];

        foreach ($request->file('fotos') as $arquivo) {
            $caminho = ArmazenamentoFotos::salvarUpload($arquivo, "imoveis/{$imovelStaging->id}");

            // Assinaturas (duplicadas) e dimensões (entrega) calculadas
            // localmente já no envio. Sem limite de quantidade de fotos.
            $fotosSalvas[] = $imovelStaging->fotos()->create([
                'caminho' => $caminho,
                'ordem' => $proximaOrdem,
                ...MetadadosFoto::calcularDeBytes((string) file_get_contents($arquivo->getRealPath())),
            ]);

            $proximaOrdem++;
        }

        $imovelStaging->invalidarAnaliseFotografica();

        return response()->json([
            'fotos' => $fotosSalvas,
            'total_fotos' => $imovelStaging->fotos()->count(),
            'revisao' => $revisao->resumo($imovelStaging),
        ], 201);
    }

    public function destroy(ImovelStaging $imovelStaging, ImovelStagingFoto $foto, RevisaoFotosService $revisao): JsonResponse
    {
        abort_if($foto->imovel_staging_id !== $imovelStaging->id, 404);

        $versoes = $foto->edicoes()->whereNotNull('caminho_arquivo_editado')->pluck('caminho_arquivo_editado')->all();

        ArmazenamentoFotos::apagar($foto->caminho);
        $foto->delete();

        foreach ($versoes as $versao) {
            ArmazenamentoFotos::apagar($versao);
        }
        app(EntregaFotoService::class)->apagarAjustes($foto);

        // foto_capa_id (FK, nullOnDelete) cuida sozinho de se limpar quando a
        // foto removida era a capa ATIVA — nunca tocamos nele aqui, pra
        // preservar a escolha manual do corretor quando a foto removida for
        // outra qualquer.
        $imovelStaging->invalidarAnaliseFotografica();

        return response()->json([
            'message' => 'Foto removida.',
            'total_fotos' => $imovelStaging->fotos()->count(),
            'revisao' => $revisao->resumo($imovelStaging),
        ], 200);
    }
}
