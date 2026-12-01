<?php

namespace App\Support;

/**
 * Leitura determinística (sem IA, sem rede) de um endereço brasileiro
 * digitado em texto livre, ex.:
 *   "Rua Vergueiro, 1000, apto 52, Vila Mariana, São Paulo - SP, CEP 04101-000"
 *
 * Só copia trechos que estão literalmente no texto; na dúvida, deixa o
 * campo vazio (null) — nunca inventa. Serve de rede de segurança quando a
 * extração por IA falha e para completar campos que a IA devolveu vazios.
 */
class EnderecoTexto
{
    private const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    private const TIPOS_LOGRADOURO = '(?:rua|r\.|avenida|av\.?|alameda|al\.|travessa|tv\.|estrada|estr\.|rodovia|rod\.|pra[çc]a|p[çc]a\.?|largo|viela|via|passagem|ladeira|servid[ãa]o)';

    private const COMPLEMENTO = '/^(?:apto?\.?|apartamento|ap\.?|bloco|bl\.?|conj(?:unto)?\.?|cj\.?|sala|sl\.?|casa|andar|lote|quadra|qd\.?|unidade|torre|fundos|frente|cobertura|loja)\b/iu';

    /**
     * @return array{logradouro: ?string, numero: ?string, sem_numero: bool, complemento: ?string, bairro: ?string, cidade: ?string, estado: ?string, cep: ?string}
     */
    public static function interpretar(?string $texto): array
    {
        $resultado = [
            'logradouro' => null, 'numero' => null, 'sem_numero' => false, 'complemento' => null,
            'bairro' => null, 'cidade' => null, 'estado' => null, 'cep' => null,
        ];

        $texto = trim(preg_replace('/\s+/u', ' ', (string) $texto));
        if ($texto === '') {
            return $resultado;
        }

        // CEP (com ou sem rótulo / hífen / ponto).
        if (preg_match('/(?:\bCEP\b[:\s]*)?\b(\d{2})\.?(\d{3})-?(\d{3})\b/iu', $texto, $m, PREG_OFFSET_CAPTURE)) {
            $resultado['cep'] = $m[1][0].$m[2][0].'-'.$m[3][0];
            $texto = substr_replace($texto, ' ', $m[0][1], strlen($m[0][0]));
        }

        // Segmentos separados por vírgula, ponto e vírgula ou " - ".
        $segmentos = array_values(array_filter(
            array_map(fn ($s) => trim($s, " \t.-"), preg_split('/\s*[,;]\s*|\s+[-–]\s+|\s*\/\s*(?=[A-Za-z]{2}\b)/u', $texto)),
            fn ($s) => $s !== ''
        ));

        // UF: segmento que é exatamente uma sigla válida (ex.: "SP").
        $indiceUf = null;
        foreach ($segmentos as $i => $s) {
            if (preg_match('/^(?:estado\s+de\s+)?([A-Za-z]{2})$/u', $s, $m) && in_array(strtoupper($m[1]), self::UFS, true)) {
                $resultado['estado'] = strtoupper($m[1]);
                $indiceUf = $i;
            }
        }
        if ($indiceUf !== null) {
            array_splice($segmentos, $indiceUf, 1);
        }

        $restantes = [];
        foreach ($segmentos as $i => $s) {
            if ($resultado['logradouro'] === null && $i === 0 && preg_match('/\p{L}/u', $s)) {
                // "Rua Vergueiro 1000" → logradouro + número.
                if (preg_match('/^(.*\p{L}.*?)\s+(?:n[º°o.]?\s*)?(\d+[A-Za-z]?)$/u', $s, $m)) {
                    $resultado['logradouro'] = trim($m[1]);
                    $resultado['numero'] = $m[2];
                } else {
                    $resultado['logradouro'] = $s;
                }

                continue;
            }

            if ($resultado['numero'] === null && ! $resultado['sem_numero'] && $resultado['logradouro'] !== null) {
                if (preg_match('/^(?:n[º°o.]?\s*|número\s*)?(\d+[A-Za-z]?)$/iu', $s, $m)) {
                    $resultado['numero'] = $m[1];

                    continue;
                }
                if (preg_match('/^(?:s\/?n[º°o]?|sem\s+n[úu]mero)$/iu', $s)) {
                    $resultado['sem_numero'] = true;

                    continue;
                }
            }

            if (preg_match(self::COMPLEMENTO, $s)) {
                $resultado['complemento'] = $resultado['complemento'] === null ? $s : $resultado['complemento'].', '.$s;

                continue;
            }

            $restantes[] = $s;
        }

        // O que sobra, na ordem: "... bairro, cidade". Com UF identificada, o
        // último pedaço é a cidade (vinha como "Cidade - UF"); sem UF e com um
        // único pedaço, é tratado como bairro (mais comum num endereço digitado).
        if (count($restantes) >= 2) {
            $resultado['cidade'] = array_pop($restantes);
            $resultado['bairro'] = array_pop($restantes);
        } elseif (count($restantes) === 1) {
            $resultado[$indiceUf !== null ? 'cidade' : 'bairro'] = $restantes[0];
        }

        // Primeiro segmento sem tipo de logradouro e sem número depois dele
        // é ambíguo: mantém, mas só porque veio primeiro (é o formato pedido
        // no campo). Tipo conhecido no início reforça a leitura.
        if ($resultado['logradouro'] !== null && ! preg_match('/^'.self::TIPOS_LOGRADOURO.'\s/iu', $resultado['logradouro']) && $resultado['numero'] === null && ! $resultado['sem_numero']) {
            $resultado['bairro'] ??= $resultado['logradouro'];
            $resultado['logradouro'] = null;
        }

        return $resultado;
    }
}
