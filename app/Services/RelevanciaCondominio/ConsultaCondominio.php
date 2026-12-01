<?php

namespace App\Services\RelevanciaCondominio;

use App\Models\ImovelStaging;

/**
 * Nome do edifício/condomínio SEMPRE combinado com o endereço, para nunca
 * confundir homônimos (o mesmo nome em outra rua ou outra cidade).
 */
final class ConsultaCondominio
{
    private const TIPOS_LOGRADOURO = '/^(rua|r|avenida|av|alameda|al|travessa|tv|praca|pc|pca|estrada|est|rodovia|rod|largo|lgo|viela|vila|via|passagem|ladeira|parque)\b\.?\s*/u';

    private const PALAVRAS_GENERICAS_NOME = ['edificio', 'condominio', 'residencial', 'conjunto', 'torre', 'bloco', 'predio', 'the', 'de', 'do', 'da', 'dos', 'das', 'e'];

    public function __construct(
        public readonly string $nome,
        public readonly ?string $logradouro,
        public readonly ?string $numero,
        public readonly ?string $bairro,
        public readonly ?string $cidade,
        public readonly ?string $estado,
    ) {}

    public static function doImovel(ImovelStaging $imovel): ?self
    {
        $nome = trim((string) $imovel->nome_edificio);
        if ($nome === '') {
            return null;
        }

        return new self(
            $nome,
            self::textoOuNull($imovel->logradouro),
            self::textoOuNull($imovel->numero),
            self::textoOuNull($imovel->bairro),
            self::textoOuNull($imovel->cidade),
            self::textoOuNull($imovel->estado),
        );
    }

    public function endereco(): string
    {
        $rua = trim(implode(', ', array_filter([$this->logradouro, $this->numero])));

        return implode(' - ', array_filter([$rua, $this->bairro, trim(implode(' - ', array_filter([$this->cidade, $this->estado])))]));
    }

    /** Texto de busca: nome + endereço + bairro + cidade (desambiguação). */
    public function textoDeBusca(): string
    {
        return trim($this->nome.', '.$this->endereco());
    }

    /**
     * O endereço encontrado bate com o do cadastro: todas as palavras do
     * logradouro (sem o tipo: rua, avenida...) e, quando informado, o
     * número. Sem logradouro no cadastro não há como confirmar.
     */
    public function enderecoConfere(?string $enderecoEncontrado): bool
    {
        $encontrado = self::normalizar((string) $enderecoEncontrado);
        $logradouro = trim((string) preg_replace(self::TIPOS_LOGRADOURO, '', self::normalizar((string) $this->logradouro)));
        if ($encontrado === '' || $logradouro === '') {
            return false;
        }
        foreach (preg_split('/\s+/u', $logradouro) ?: [] as $palavra) {
            if (mb_strlen($palavra) >= 2 && ! preg_match('/\b'.preg_quote($palavra, '/').'\b/u', $encontrado)) {
                return false;
            }
        }
        $numero = preg_replace('/\D+/', '', (string) $this->numero);

        return $numero === '' || (bool) preg_match('/(?<!\d)'.$numero.'(?!\d)/', $encontrado);
    }

    /** O nome encontrado compartilha alguma palavra significativa com o nome do cadastro. */
    public function nomeCorresponde(?string $nomeEncontrado): bool
    {
        $significativas = fn (string $texto) => array_values(array_filter(
            preg_split('/\s+/u', self::normalizar($texto)) ?: [],
            fn (string $p) => mb_strlen($p) >= 3 && ! in_array($p, self::PALAVRAS_GENERICAS_NOME, true)
        ));

        return array_intersect($significativas($this->nome), $significativas((string) $nomeEncontrado)) !== [];
    }

    public static function normalizar(string $texto): string
    {
        $texto = mb_strtolower($texto);
        $texto = strtr($texto, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texto)));
    }

    private static function textoOuNull(mixed $valor): ?string
    {
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
