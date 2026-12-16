<?php

use App\Http\Controllers\ExtrairEnderecoController;
use App\Http\Controllers\ExtrairImovelController;
use App\Http\Controllers\FotoArquivoController;
use App\Http\Controllers\ImovelStagingController;
use App\Http\Controllers\ImovelStagingFotoController;
use App\Http\Controllers\ImovelStagingFotoEdicaoController;
use App\Http\Controllers\ImovelStagingFotoRevisaoController;
use App\Http\Controllers\ImovelStagingPacoteController;
use App\Http\Controllers\ImportarFichaTecnicaController;
use App\Http\Controllers\ProvisionamentoPortalController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

// Todas as APIs do ASAP passam pela mesma porta de acesso (login + dispositivo
// autorizado) e, nas rotas de um rascunho, pela checagem de dono.
Route::middleware(['acesso.autorizado', 'dono.rascunho'])->group(function () {
    Route::post('/imoveis-staging', [ImovelStagingController::class, 'store']);
    Route::get('/imoveis-staging/{imovelStaging}', [ImovelStagingController::class, 'show'])->whereNumber('imovelStaging');
    Route::put('/imoveis-staging/{imovelStaging}', [ImovelStagingController::class, 'update']);
    Route::post('/imoveis-staging/{imovelStaging}/analisar-fotos', [ImovelStagingController::class, 'analisarFotos']);
    Route::post('/imoveis-staging/{imovelStaging}/gerar-titulo-descricao', [ImovelStagingController::class, 'gerarTituloDescricao']);
    Route::get('/imoveis-staging/{imovelStaging}/status-descricao', [ImovelStagingController::class, 'statusDescricao']);
    Route::post('/imoveis-staging/{imovelStaging}/validar', [ImovelStagingController::class, 'validarQualidade']);
    Route::post('/imoveis-staging/{imovelStaging}/confirmar-pendencia', [ImovelStagingController::class, 'confirmarPendencia']);
    Route::post('/imoveis-staging/{imovelStaging}/finalizar', [ImovelStagingController::class, 'finalizar']);
    Route::post('/imoveis-staging/{imovelStaging}/enriquecer-localizacao', [ImovelStagingController::class, 'enriquecerLocalizacao']);
    Route::put('/imoveis-staging/{imovelStaging}/foto-capa', [ImovelStagingController::class, 'selecionarFotoCapa']);

    Route::post('/imoveis-staging/{imovelStaging}/fotos', [ImovelStagingFotoController::class, 'store']);
    Route::delete('/imoveis-staging/{imovelStaging}/fotos/{foto}', [ImovelStagingFotoController::class, 'destroy']);

    // Revisão para a entrega (mínimo por tipo, fora do padrão, duplicadas) e recorte local, sem IA.
    Route::get('/imoveis-staging/{imovelStaging}/fotos-revisao', [ImovelStagingFotoRevisaoController::class, 'show']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos-revisao/ignorar-duplicidade', [ImovelStagingFotoRevisaoController::class, 'ignorarDuplicidade']);
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/recorte', [ImovelStagingFotoRevisaoController::class, 'recorte']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos/{foto}/recorte', [ImovelStagingFotoRevisaoController::class, 'cortar']);
    Route::delete('/imoveis-staging/{imovelStaging}/fotos/{foto}/recorte', [ImovelStagingFotoRevisaoController::class, 'desfazerRecorte']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos/{foto}/substituir', [ImovelStagingFotoRevisaoController::class, 'substituir']);
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/download', [ImovelStagingFotoRevisaoController::class, 'download'])->whereNumber(['imovelStaging', 'foto']);

    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/itens-removiveis', [ImovelStagingFotoEdicaoController::class, 'itensRemoviveis']);
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes', [ImovelStagingFotoEdicaoController::class, 'index']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes', [ImovelStagingFotoEdicaoController::class, 'store']);
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes/{edicao}', [ImovelStagingFotoEdicaoController::class, 'show']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes/{edicao}/aprovar', [ImovelStagingFotoEdicaoController::class, 'aprovar']);
    Route::post('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes/{edicao}/rejeitar', [ImovelStagingFotoEdicaoController::class, 'rejeitar']);
    Route::delete('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicao-ativa', [ImovelStagingFotoEdicaoController::class, 'desativarEdicaoAtiva']);

    // Arquivos de imagem: mesmas permissões do rascunho.
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/arquivo', [FotoArquivoController::class, 'ativa'])->whereNumber(['imovelStaging', 'foto'])->name('fotos.arquivo');
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/arquivo/original', [FotoArquivoController::class, 'original'])->whereNumber(['imovelStaging', 'foto'])->name('fotos.arquivo.original');
    Route::get('/imoveis-staging/{imovelStaging}/fotos/{foto}/edicoes/{edicao}/arquivo', [FotoArquivoController::class, 'edicao'])->whereNumber(['imovelStaging', 'foto', 'edicao'])->name('fotos.edicao.arquivo');

    Route::get('/imoveis-staging/{imovelStaging}/pacote-prontos', [ImovelStagingPacoteController::class, 'dados']);
    Route::get('/imoveis-staging/{imovelStaging}/pacote-prontos.zip', [ImovelStagingPacoteController::class, 'zip']);

    Route::post('/extrair-imovel', ExtrairImovelController::class);
    Route::post('/extrair-endereco', ExtrairEnderecoController::class);
    Route::post('/importar-ficha-tecnica', ImportarFichaTecnicaController::class);
});

// Chamadas do servidor do Portal do Corretor: segredo compartilhado, sem sessão,
// cookie ou CSRF (não vêm de navegador).
Route::middleware(['portal.servidor', 'throttle:120,1,portal-servidor'])
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ValidateCsrfToken::class])
    ->prefix('portal/acessos')->group(function () {
        Route::post('/previa', [ProvisionamentoPortalController::class, 'previa']);
        Route::post('/liberar', [ProvisionamentoPortalController::class, 'liberar']);
    });
