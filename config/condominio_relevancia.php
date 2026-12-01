<?php

/*
 * Critérios da análise de relevância do Edifício/Condomínio (processo
 * interno — nada disto aparece no anúncio). Todos os limites numéricos
 * ficam aqui, configuráveis por .env, e são lidos só pelo
 * RelevanciaCondominioService.
 *
 * Relevante somente quando:
 *  1. a identidade está confirmada pelo endereço; e
 *  2. há pelo menos `min_fontes_independentes` domínios independentes
 *     (portais imobiliários não contam); e
 *  3. existe um sinal significativo: `min_avaliacoes` avaliações públicas,
 *     presença em `min_fontes_recorrentes` fontes independentes, ou volume
 *     real de buscas >= `min_volume_buscas` informado por provedor
 *     autorizado.
 */
return [
    'min_fontes_independentes' => (int) env('CONDOMINIO_RELEVANCIA_MIN_FONTES', 2),
    'min_avaliacoes' => (int) env('CONDOMINIO_RELEVANCIA_MIN_AVALIACOES', 50),
    'min_fontes_recorrentes' => (int) env('CONDOMINIO_RELEVANCIA_MIN_FONTES_RECORRENTES', 4),
    'min_volume_buscas' => (int) env('CONDOMINIO_RELEVANCIA_MIN_VOLUME_BUSCAS', 1000),

    // Anúncios em portais imobiliários (inclusive repetidos) nunca contam
    // como fonte independente de relevância.
    'dominios_portais_imobiliarios' => [
        'zapimoveis.com.br', 'vivareal.com.br', 'imovelweb.com.br', 'quintoandar.com.br',
        'olx.com.br', 'chavesnamao.com.br', 'loft.com.br', 'lopes.com.br', 'imoveis.estadao.com.br',
        'netimoveis.com', 'wimoveis.com.br', 'casamineira.com.br', 'mercadolivre.com.br',
        'agenteimovel.com.br', 'apartamento.com.br', 'imovelguide.com.br', 'emcasa.com',
        'dfimoveis.com.br', 'trovit.com.br', 'mitula.com.br', 'nuroa.com.br', 'properati.com.br',
        'imoveis.trovit.com.br', 'portalimoveis.com.br', 'lugarcerto.com.br', 'creci.org.br',
    ],

    'provedores' => [
        // Google Places (Text Search): identidade pelo endereço, nota e
        // quantidade de avaliações. Usa a mesma chave do Google Maps.
        'google_places' => [
            'habilitado' => (bool) env('CONDOMINIO_RELEVANCIA_GOOGLE_PLACES', true),
            'timeout' => 20,
        ],
        // Busca web da Anthropic: fontes independentes com URL. Só URLs
        // efetivamente devolvidas pela busca são aceitas como evidência.
        'anthropic_web_search' => [
            'habilitado' => (bool) env('CONDOMINIO_RELEVANCIA_WEB_SEARCH', true),
            'max_buscas' => (int) env('CONDOMINIO_RELEVANCIA_MAX_BUSCAS', 5),
            'timeout' => 120,
            'max_continuacoes' => 2,
        ],
    ],
];
