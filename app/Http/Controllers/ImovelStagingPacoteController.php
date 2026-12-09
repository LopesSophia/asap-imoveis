<?php

namespace App\Http\Controllers;

use App\Exceptions\PacoteProntosException;
use App\Models\ImovelStaging;
use App\Services\PacoteProntosService;
use App\Services\RevisaoFotosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ImovelStagingPacoteController extends Controller
{
    /**
     * Texto formatado (por seção + completo) usado pelos botões "copiar" da
     * tela de entrega — mesma fonte de dados usada dentro do ZIP.
     */
    public function dados(ImovelStaging $imovelStaging, PacoteProntosService $service, RevisaoFotosService $revisao): JsonResponse
    {
        $resumoFotos = $revisao->resumo($imovelStaging);

        return response()->json([
            'secoes' => $service->montarSecoes($imovelStaging),
            'texto_completo' => $service->montarTextoCompleto($imovelStaging),
            // Fotos prontas x mínimo e as que precisam de ajuste, com
            // download individual da versão ativa de cada foto pronta.
            'fotos' => [
                ...collect($resumoFotos)->except('duplicidades')->all(),
                'itens' => $imovelStaging->fotos()->with(['edicaoAtiva', 'imovelStaging'])->get()->values()
                    ->map(fn ($foto, $i) => [
                        'id' => $foto->id,
                        'numero' => $i + 1,
                        'url' => $foto->url,
                        'url_download' => url("/api/imoveis-staging/{$imovelStaging->id}/fotos/{$foto->id}/download"),
                        'problema' => $foto->entrega()['problema'],
                        // Menor que 800 × 600: baixa a cópia 800 × 600 gerada pelo sistema.
                        'ajustada' => $foto->entrega()['ajustada'],
                        'versao' => $foto->edicaoAtiva?->tipo,
                    ])->all(),
            ],
        ]);
    }

    /**
     * Gera o ZIP SOB DEMANDA (nunca persistido, nunca altera os originais)
     * e devolve como download. O arquivo temporário é apagado logo após
     * ser enviado.
     */
    public function zip(ImovelStaging $imovelStaging, PacoteProntosService $service): BinaryFileResponse|JsonResponse
    {
        try {
            $caminhoZip = $service->gerarZip($imovelStaging);
        } catch (PacoteProntosException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('PacoteProntosService: erro inesperado ao gerar o ZIP.', [
                'imovel_staging_id' => $imovelStaging->id,
                'mensagem' => $e->getMessage(),
                'exception' => $e,
            ]);

            return response()->json(['message' => 'Erro inesperado ao gerar o pacote para o Prontos.'], 500);
        }

        $nomeArquivo = "cadastro-prontos-imovel-{$imovelStaging->id}.zip";

        return response()->download($caminhoZip, $nomeArquivo, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }
}
