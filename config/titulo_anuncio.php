<?php

/*
 * Preposição antes do bairro no título determinístico (script oficial §3:
 * "Apartamento 59 m², 2 quartos, 2 vagas, locação no Tatuapé").
 *
 * A escolha depende do nome do bairro ("no Tatuapé", "na Mooca", "em
 * Moema"). Bairro não listado usa "em", que é sempre gramatical. A
 * comparação ignora maiúsculas e acentos; `prefixos_*` vale para a
 * primeira palavra ("Vila Mariana" → "na", "Jardim Anália Franco" → "no").
 */
return [
    'preposicao_padrao' => 'em',

    'prefixos_na' => ['vila', 'chacara', 'cidade', 'granja', 'praia', 'agua', 'barra', 'freguesia', 'casa', 'bela', 'ponte', 'serra', 'lapa', 'penha', 'mooca', 'saude', 'liberdade', 'aclimacao', 'consolacao', 'pompeia', 'republica', 'se'],
    'prefixos_no' => ['jardim', 'parque', 'alto', 'conjunto', 'sitio', 'morro', 'campo', 'bairro', 'recanto', 'residencial', 'brooklin', 'morumbi', 'tatuape', 'butanta', 'ipiranga', 'belem', 'bras', 'cambuci', 'paraiso', 'sumare', 'pacaembu', 'itaim', 'centro', 'limao', 'carrao', 'jabaquara', 'tremembe', 'mandaqui', 'horto', 'socorro', 'grajau', 'rio', 'pari', 'bom', 'jaguare', 'jacana', 'tucuruvi', 'imirim', 'cangaiba', 'belenzinho', 'bixiga', 'paraisopolis', 'brooklin'],
    'prefixos_nos' => ['jardins'],
];
