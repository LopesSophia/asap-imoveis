<?php

use App\Http\Controllers\Admin\DispositivoCorretorController;
use App\Http\Controllers\Admin\ImovelLinkController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\Admin\VinculoPortalController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PortalSsoController;
use App\Http\Controllers\FotoArquivoController;
use App\Http\Controllers\MinhaContaController;
use Illuminate\Support\Facades\Route;

// A raiz leva direto à tela de cadastro (a página padrão do Laravel depende
// de assets do Vite, que o ASAP não compila).
Route::redirect('/', '/asap');

// Públicas: login (senha + navegador aprovado), pedido de liberação e aviso de pendência.
Route::get('/login', [LoginController::class, 'create'])->name('login');
Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1,login')->name('login.store');
// Contadores separados (3º parâmetro): sem prefixo, o throttle usa só o IP como
// chave e somaria as telas do navegador ao limite de tentativas de senha.
Route::middleware('throttle:30,1,navegador')->group(function () {
    Route::get('/login/navegador', [LoginController::class, 'navegador'])->name('login.navegador');
    Route::post('/login/navegador/solicitar', [LoginController::class, 'solicitar'])->name('login.navegador.solicitar');
});
// Entrada pelo Portal do Corretor (login único).
Route::middleware('throttle:30,1,portal')->group(function () {
    Route::get('/sso/portal', [PortalSsoController::class, 'iniciar'])->name('portal.sso.iniciar');
    Route::get('/sso/portal/retorno', [PortalSsoController::class, 'retorno'])->name('portal.sso.retorno');
});
// Foto de anúncio publicado: pública (404 para foto de rascunho).
Route::get('/anuncios/fotos/{foto}', [FotoArquivoController::class, 'anuncio'])->whereNumber('foto')->name('anuncios.foto');
Route::get('/acesso-pendente', [LoginController::class, 'pendente'])->name('acesso.pendente');
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

// Protegidas: conta ativa e, para corretor, sessão aberta no navegador aprovado (com o cookie dele).
Route::middleware('acesso.autorizado')->group(function () {
    Route::get('/asap', function () {
        return view('asap');
    });

    // Minha conta: o usuário logado troca a PRÓPRIA senha (sem id na rota).
    // Também é a única tela liberada enquanto a senha é temporária.
    Route::get('/minha-conta/senha', [MinhaContaController::class, 'editarSenha'])->name('minha-conta.senha.edit');
    Route::post('/minha-conta/senha', [MinhaContaController::class, 'atualizarSenha'])->middleware('throttle:10,1,senha')->name('minha-conta.senha.update');

    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/acessos', [DispositivoCorretorController::class, 'index'])->name('acessos.index');
        Route::get('/acessos/pendentes', [DispositivoCorretorController::class, 'pendentes'])->name('acessos.pendentes');
        Route::get('/usuarios/novo', [UsuarioController::class, 'create'])->name('usuarios.create');
        Route::get('/usuarios', [UsuarioController::class, 'index'])->name('usuarios.index');
        Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
        Route::get('/usuarios/{usuario}/senha', [UsuarioController::class, 'editarSenha'])->whereNumber('usuario')->name('usuarios.senha.edit');
        Route::post('/usuarios/{usuario}/senha', [UsuarioController::class, 'redefinirSenha'])->whereNumber('usuario')->name('usuarios.senha.update');
        // Vínculo da conta com o usuário do Portal do Corretor (login único).
        Route::get('/usuarios/{usuario}/portal', [VinculoPortalController::class, 'edit'])->whereNumber('usuario')->name('usuarios.portal.edit');
        Route::post('/usuarios/{usuario}/portal', [VinculoPortalController::class, 'store'])->whereNumber('usuario')->name('usuarios.portal.store');
        Route::delete('/usuarios/{usuario}/portal', [VinculoPortalController::class, 'destroy'])->whereNumber('usuario')->name('usuarios.portal.destroy');
        // Vídeos e tour virtual por imóvel: cadastro, seleção para o relatório e ordem.
        Route::get('/imoveis', [ImovelLinkController::class, 'imoveis'])->name('imoveis.index');
        Route::get('/imoveis/{imovel}/links', [ImovelLinkController::class, 'index'])->whereNumber('imovel')->name('imoveis.links.index');
        Route::post('/imoveis/{imovel}/links', [ImovelLinkController::class, 'store'])->whereNumber('imovel')->name('imoveis.links.store');
        Route::put('/imoveis/{imovel}/links/{link}', [ImovelLinkController::class, 'update'])->whereNumber(['imovel', 'link'])->name('imoveis.links.update');
        Route::post('/imoveis/{imovel}/links/{link}/selecao', [ImovelLinkController::class, 'selecao'])->whereNumber(['imovel', 'link'])->name('imoveis.links.selecao');
        Route::post('/imoveis/{imovel}/links/{link}/mover', [ImovelLinkController::class, 'mover'])->whereNumber(['imovel', 'link'])->name('imoveis.links.mover');
        Route::delete('/imoveis/{imovel}/links/{link}', [ImovelLinkController::class, 'destroy'])->whereNumber(['imovel', 'link'])->name('imoveis.links.destroy');
        Route::post('/dispositivos/{dispositivo}/aprovar', [DispositivoCorretorController::class, 'aprovar'])->whereNumber('dispositivo')->name('dispositivos.aprovar');
        Route::post('/dispositivos/{dispositivo}/recusar', [DispositivoCorretorController::class, 'recusar'])->whereNumber('dispositivo')->name('dispositivos.recusar');
        Route::post('/dispositivos/{dispositivo}/revogar', [DispositivoCorretorController::class, 'revogar'])->whereNumber('dispositivo')->name('dispositivos.revogar');
    });
});
