<?php

use App\Http\Controllers\Admin\DispositivoCorretorController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\FotoArquivoController;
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
// Foto de anúncio publicado: pública (404 para foto de rascunho).
Route::get('/anuncios/fotos/{foto}', [FotoArquivoController::class, 'anuncio'])->whereNumber('foto')->name('anuncios.foto');
Route::get('/acesso-pendente', [LoginController::class, 'pendente'])->name('acesso.pendente');
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

// Protegidas: conta ativa e, para corretor, sessão aberta no navegador aprovado (com o cookie dele).
Route::middleware('acesso.autorizado')->group(function () {
    Route::get('/asap', function () {
        return view('asap');
    });

    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/acessos', [DispositivoCorretorController::class, 'index'])->name('acessos.index');
        Route::get('/acessos/pendentes', [DispositivoCorretorController::class, 'pendentes'])->name('acessos.pendentes');
        Route::get('/usuarios/novo', [UsuarioController::class, 'create'])->name('usuarios.create');
        Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
        Route::post('/dispositivos/{dispositivo}/aprovar', [DispositivoCorretorController::class, 'aprovar'])->whereNumber('dispositivo')->name('dispositivos.aprovar');
        Route::post('/dispositivos/{dispositivo}/recusar', [DispositivoCorretorController::class, 'recusar'])->whereNumber('dispositivo')->name('dispositivos.recusar');
        Route::post('/dispositivos/{dispositivo}/revogar', [DispositivoCorretorController::class, 'revogar'])->whereNumber('dispositivo')->name('dispositivos.revogar');
    });
});
