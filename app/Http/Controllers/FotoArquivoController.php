<?php

namespace App\Http\Controllers;

use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Models\ImovelStagingFotoEdicao;
use App\Support\ArmazenamentoFotos;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Entrega dos arquivos de foto.
 *
 * Rotas de rascunho (api, atrás de acesso.autorizado + dono.rascunho): só o
 * corretor dono ou o administrador recebem o arquivo.
 * Rota de anúncio (pública): só fotos de anúncio publicado; 404 para o resto.
 */
class FotoArquivoController extends Controller
{
    public function ativa(ImovelStaging $imovelStaging, ImovelStagingFoto $foto): BinaryFileResponse
    {
        abort_if($foto->imovel_staging_id !== $imovelStaging->id, 404);

        return $this->entregar($foto->caminhoAtivo(), publico: false);
    }

    public function original(ImovelStaging $imovelStaging, ImovelStagingFoto $foto): BinaryFileResponse
    {
        abort_if($foto->imovel_staging_id !== $imovelStaging->id, 404);

        return $this->entregar($foto->caminho, publico: false);
    }

    public function edicao(ImovelStaging $imovelStaging, ImovelStagingFoto $foto, ImovelStagingFotoEdicao $edicao): BinaryFileResponse
    {
        abort_if($foto->imovel_staging_id !== $imovelStaging->id, 404);
        abort_if($edicao->imovel_staging_foto_id !== $foto->id, 404);
        abort_if($edicao->caminho_arquivo_editado === null, 404);

        return $this->entregar($edicao->caminho_arquivo_editado, publico: false);
    }

    /** Foto (versão ativa) de anúncio publicado — sem login. */
    public function anuncio(ImovelStagingFoto $foto): BinaryFileResponse
    {
        abort_unless($foto->anuncioPublicado(), 404);

        return $this->entregar($foto->caminhoAtivo(), publico: true);
    }

    private function entregar(string $caminho, bool $publico): BinaryFileResponse
    {
        $absoluto = ArmazenamentoFotos::caminhoAbsoluto($caminho);
        abort_if($absoluto === null, 404);

        // Content-Type explícito: não depende da extensão fileinfo (ausente no
        // PHP do app real). Arquivo de rascunho nunca fica em cache compartilhado.
        $resposta = new BinaryFileResponse($absoluto, 200, [
            'Content-Type' => ArmazenamentoFotos::contentType($caminho, $absoluto),
            'X-Content-Type-Options' => 'nosniff',
        ], $publico);

        if ($publico) {
            $resposta->setMaxAge(86400);
        } else {
            $resposta->headers->addCacheControlDirective('no-store');
        }

        return $resposta;
    }
}
