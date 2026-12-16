<?php

/*
| Login único vindo do Portal do Corretor (PortalSsoService).
|
| O Portal confirma quem é a pessoa; a conta vinculada, o navegador aprovado
| e as permissões continuam sendo decididos aqui. Sem o segredo, o login
| único fica desligado e só o login com e-mail e senha funciona.
*/

return [
    'url' => rtrim((string) env('PORTAL_SSO_URL', 'https://portaldocorretor.lopespremier.com.br'), '/'),

    // Mesmo valor de SSO_ASAP_SEGREDO no Portal (32+ caracteres aleatórios).
    'segredo' => (string) env('PORTAL_SSO_SEGREDO', ''),

    // Prazo entre sair para o Portal e voltar (inclui entrar no Portal, se preciso).
    'ida_e_volta_minutos' => 5,

    // Validade da autorização do cadastro para o primeiro navegador. Depois
    // dela, o navegador passa pela aprovação normal.
    'primeiro_navegador_dias' => 30,
];
