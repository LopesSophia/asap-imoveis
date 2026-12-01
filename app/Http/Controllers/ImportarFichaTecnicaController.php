<?php

namespace App\Http\Controllers;

use App\Exceptions\FichaTecnicaIlegivelException;
use App\Http\Requests\ImportarFichaTecnicaRequest;
use App\Services\ImportacaoFichaTecnicaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Importa a ficha técnica em PDF e devolve os dados para PREENCHER o
 * formulário de revisão — nada é gravado (o rascunho só é criado quando o
 * corretor revisa e clica em Continuar), nada vai para IA ou Google, e o
 * arquivo não é guardado. Dados pessoais do proprietário nunca são
 * importados, e nem o conteúdo do PDF nem os dados extraídos entram em log.
 */
class ImportarFichaTecnicaController extends Controller
{
    public const MENSAGEM_SUCESSO = 'Ficha importada. Revise os dados antes de continuar; campos em destaque não constam na ficha.';

    public function __invoke(ImportarFichaTecnicaRequest $request, ImportacaoFichaTecnicaService $service): JsonResponse
    {
        $arquivo = $request->file('ficha');
        $conteudo = (string) file_get_contents($arquivo->getRealPath());

        if (! str_contains(substr($conteudo, 0, 1024), '%PDF-')) {
            return response()->json([
                'message' => ImportarFichaTecnicaRequest::MENSAGEM_NAO_PDF,
                'errors' => ['ficha' => [ImportarFichaTecnicaRequest::MENSAGEM_NAO_PDF]],
            ], 422);
        }

        try {
            $resultado = $service->importar($conteudo);
        } catch (FichaTecnicaIlegivelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            // Só o tipo do erro: nunca o conteúdo do PDF nem dados extraídos.
            Log::warning('ImportarFichaTecnicaController: falha ao ler a ficha técnica.', ['erro' => $e::class]);

            return response()->json(['message' => ImportacaoFichaTecnicaService::MENSAGEM_ILEGIVEL], 422);
        } finally {
            unset($conteudo);
        }

        return response()->json([
            'message' => self::MENSAGEM_SUCESSO,
            'dados' => $resultado['dados'],
            'campos_ausentes' => $resultado['campos_ausentes'],
        ], 200);
    }
}
