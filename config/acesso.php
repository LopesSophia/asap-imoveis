<?php

/*
| Acesso do corretor por navegador aprovado.
|
| Depois da senha correta, o navegador é reconhecido por um token aleatório
| guardado num cookie persistente (HttpOnly, SameSite, Secure em produção).
| O servidor guarda só o hash SHA-256 do token.
*/

return [
    'cookie_navegador' => env('ACESSO_COOKIE_NAVEGADOR', 'asap_navegador'),

    // Persistência do cookie. O Chrome limita cookies a 400 dias.
    'cookie_dias' => (int) env('ACESSO_COOKIE_DIAS', 400),

    // null = Secure somente em produção (APP_ENV=production).
    'cookie_secure' => env('ACESSO_COOKIE_SECURE') === null ? null : (bool) env('ACESSO_COOKIE_SECURE'),

    'cookie_same_site' => env('ACESSO_COOKIE_SAME_SITE', 'lax'),

    // Prazo para clicar em "Solicitar liberação deste navegador" depois da senha.
    'login_pendente_minutos' => (int) env('ACESSO_LOGIN_PENDENTE_MINUTOS', 10),
];
