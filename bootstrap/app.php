<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // As APIs do ASAP são chamadas pela própria página /asap (mesma origem):
        // usam a mesma sessão/cookie do login e a mesma proteção CSRF da web.
        $middleware->api(prepend: [
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        ]);

        $middleware->alias([
            'acesso.autorizado' => \App\Http\Middleware\GarantirAcessoAutorizado::class,
            'portal.servidor' => \App\Http\Middleware\ExigirServidorPortal::class,
            'admin' => \App\Http\Middleware\ExigirAdministrador::class,
            'dono.rascunho' => \App\Http\Middleware\GarantirDonoRascunho::class,
        ]);

        // A porta de acesso roda antes do route model binding: sem login/dispositivo
        // aprovado, nenhuma consulta a imóveis/fotos acontece.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\GarantirAcessoAutorizado::class,
        );

        // Proxies confiáveis: config/trustedproxy.php (TRUSTED_PROXIES no .env).
        // O TrustProxies do framework lê essa configuração; $request->ip() já
        // devolve o IP real do cliente apenas quando o proxy é confiável.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
