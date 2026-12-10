<?php

namespace App\Http\Controllers;

use App\Exceptions\PacoteProntosException;
use App\Models\ImovelStaging;
use App\Services\PacoteProntosService;
use App\Services\RelatorioProntosService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ImovelStagingPacoteController extends Controller
{
    /**
     * Relatório final na ordem do formulário do Prontos (estrutura para a
     * tela) e o MESMO conteúdo em texto (o cadastro-prontos.txt do ZIP).
     * Sempre recalculado: voltar à revisão e salvar algo atualiza tudo.
     */
    public function dados(Request $request, ImovelStaging $imovelStaging, PacoteProntosService $service, RelatorioProntosService $relatorio): JsonResponse
    {
        $dados = $relatorio->montar($imovelStaging);
        $admin = (bool) $request->user()?->ehAdministrador();

        return response()->json([
            'relatorio' => ['etapas' => $dados['etapas']],
            'texto_completo' => $relatorio->texto($dados),
            'fotos' => $dados['fotos'],
            'url_zip' => url("/api/imoveis-staging/{$imovelStaging->id}/pacote-prontos.zip"),
            // Só o administrador altera vídeos/tour (o servidor também confere).
            'url_gerenciar_links' => $admin ? route('admin.imoveis.links.index', $imovelStaging) : null,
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
