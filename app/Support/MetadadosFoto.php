<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Assinaturas e dimensões de um arquivo de foto (original ou versão),
 * calculadas localmente e guardadas na própria linha. Fotos antigas, sem
 * esses campos, ganham os valores na primeira vez que alguém precisa deles.
 */
class MetadadosFoto
{
    public const LARGURA_MINIMA = 800;

    public const ALTURA_MINIMA = 600;

    public const FORMATOS_ENTREGA = [ImagemLocal::FORMATO_JPG, ImagemLocal::FORMATO_PNG];

    /**
     * Mínimo do Prontos pela orientação da foto: horizontal (ou quadrada)
     * 800 × 600 px; vertical 600 × 800 px.
     *
     * @return array{largura: int, altura: int}
     */
    public static function minimoPara(int $largura, int $altura): array
    {
        return $altura > $largura
            ? ['largura' => self::ALTURA_MINIMA, 'altura' => self::LARGURA_MINIMA]
            : ['largura' => self::LARGURA_MINIMA, 'altura' => self::ALTURA_MINIMA];
    }

    /** Atende o mínimo da própria orientação (800 × 600 horizontal ou 600 × 800 vertical). */
    public static function atendeMinimo(int $largura, int $altura): bool
    {
        $minimo = self::minimoPara($largura, $altura);

        return $largura >= $minimo['largura'] && $altura >= $minimo['altura'];
    }

    /** "800 × 600 px (horizontal)" ou "600 × 800 px (vertical)". */
    public static function rotuloMinimo(int $largura, int $altura): string
    {
        $minimo = self::minimoPara($largura, $altura);

        return "{$minimo['largura']} × {$minimo['altura']} px (".($altura > $largura ? 'vertical' : 'horizontal').')';
    }

    public const REGRA_TEXTO = 'JPG ou PNG com pelo menos 800 × 600 px na horizontal ou 600 × 800 px na vertical';

    /**
     * @return array{hash_arquivo: string, hash_visual: ?string, formato: ?string, largura: ?int, altura: ?int}|null
     */
    public static function calcular(string $caminho): ?array
    {
        $bytes = ArmazenamentoFotos::existe($caminho) ? ArmazenamentoFotos::ler($caminho) : null;

        return $bytes === null || $bytes === '' ? null : self::calcularDeBytes($bytes);
    }

    /**
     * @return array{hash_arquivo: string, hash_visual: ?string, formato: ?string, largura: ?int, altura: ?int}
     */
    public static function calcularDeBytes(string $bytes): array
    {
        $dimensoes = ImagemLocal::dimensoes($bytes);
        $imagem = ImagemLocal::carregar($bytes);

        return [
            'hash_arquivo' => hash('sha256', $bytes),
            'hash_visual' => $imagem ? ImagemLocal::hashVisual($imagem) : null,
            'formato' => ImagemLocal::formatoReal($bytes),
            'largura' => $dimensoes['largura'] ?? null,
            'altura' => $dimensoes['altura'] ?? null,
        ];
    }

    /**
     * Preenche (uma vez) as colunas de metadados de uma foto ou versão.
     * Devolve false quando o arquivo não existe/não pôde ser lido.
     */
    public static function garantir(Model $linha, ?string $caminho): bool
    {
        if ($linha->getAttribute('hash_arquivo') !== null) {
            return true;
        }

        $dados = $caminho ? self::calcular($caminho) : null;
        if ($dados === null) {
            return false;
        }

        $linha->forceFill($dados)->saveQuietly();

        return true;
    }

    /**
     * Motivo pelo qual a versão não pode ir para o Prontos, ou null se está pronta.
     *
     * @param  array{formato?: ?string, largura?: ?int, altura?: ?int}|null  $meta
     */
    public static function problemaEntrega(?array $meta): ?string
    {
        if ($meta === null) {
            return 'Arquivo da foto não encontrado. Envie a foto de novo.';
        }

        $formato = $meta['formato'] ?? null;
        if (! in_array($formato, self::FORMATOS_ENTREGA, true)) {
            $rotulo = $formato ? strtoupper($formato) : 'desconhecido';

            return "Formato {$rotulo}: o Prontos aceita JPG ou PNG. Substitua a foto.";
        }

        $largura = (int) ($meta['largura'] ?? 0);
        $altura = (int) ($meta['altura'] ?? 0);
        if (! self::atendeMinimo($largura, $altura)) {
            return "{$largura} × {$altura} px: abaixo do mínimo de ".self::rotuloMinimo($largura, $altura).'. Substitua por uma foto maior ou desfaça o recorte.';
        }

        return null;
    }
}
