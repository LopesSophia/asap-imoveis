<?php

/*
|--------------------------------------------------------------------------
| Proxies confiáveis
|--------------------------------------------------------------------------
|
| Lido pelo middleware TrustProxies do Laravel (config('trustedproxy.proxies')).
| Só quando a conexão chega de um destes endereços os cabeçalhos
| X-Forwarded-* são aceitos para determinar o IP do cliente — registrado
| apenas para auditoria (o acesso do corretor depende do dispositivo).
|
| Vazio (padrão): nenhum proxy é confiável; vale o REMOTE_ADDR da conexão.
| Lista separada por vírgula: IPs/CIDRs do proxy reverso ou balanceador.
| "*": confia em quem estiver conectando (use só se o servidor NÃO for
| acessível diretamente pela internet, apenas pelo proxy).
|
*/

$proxies = trim((string) env('TRUSTED_PROXIES', ''));

return [
    'proxies' => $proxies === '' ? null : $proxies,
];
