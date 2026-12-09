<?php

namespace App\Support;

use GdImage;

/**
 * Operações de imagem feitas no próprio servidor (GD), sem IA: formato real
 * pelo conteúdo, dimensões na orientação em que a foto aparece (EXIF),
 * assinatura visual (dHash) e gravação de recortes.
 */
class ImagemLocal
{
    public const FORMATO_JPG = 'jpg';

    public const FORMATO_PNG = 'png';

    /** Formato real pelos primeiros bytes: "jpg", "png" ou outro rótulo curto. */
    public static function formatoReal(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::FORMATO_JPG,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::FORMATO_PNG,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            str_starts_with($bytes, 'GIF8') => 'gif',
            substr($bytes, 4, 4) === 'ftyp' => 'heic',
            $bytes === '' => null,
            default => 'outro',
        };
    }

    /**
     * Largura/altura como a foto aparece na tela (EXIF 5–8 giram 90°).
     *
     * @return array{largura: int, altura: int}|null
     */
    public static function dimensoes(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info[0] ?? 0) <= 0) {
            return null;
        }

        [$largura, $altura] = [(int) $info[0], (int) $info[1]];

        if (in_array(self::orientacaoExif($bytes), [5, 6, 7, 8], true)) {
            [$largura, $altura] = [$altura, $largura];
        }

        return ['largura' => $largura, 'altura' => $altura];
    }

    /** Decodifica e já aplica a orientação EXIF (o navegador também aplica). */
    public static function carregar(string $bytes): ?GdImage
    {
        $imagem = @imagecreatefromstring($bytes);
        if (! $imagem instanceof GdImage) {
            return null;
        }

        $orientacao = self::orientacaoExif($bytes);

        if (in_array($orientacao, [2, 4, 5, 7], true)) {
            imageflip($imagem, IMG_FLIP_HORIZONTAL);
        }

        $graus = match ($orientacao) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($graus !== 0) {
            $girada = imagerotate($imagem, $graus, 0);
            if ($girada instanceof GdImage) {
                $imagem = $girada;
            }
        }

        return $imagem;
    }

    /**
     * dHash de 64 bits (16 hex): compara o brilho de vizinhos numa miniatura
     * 9×8 em tons de cinza. Cópias redimensionadas ou recomprimidas ficam a
     * poucos bits de distância; fotos diferentes, a dezenas.
     */
    public static function hashVisual(GdImage $imagem): string
    {
        $mini = imagecreatetruecolor(9, 8);
        imagecopyresampled($mini, $imagem, 0, 0, 0, 0, 9, 8, imagesx($imagem), imagesy($imagem));

        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            $anterior = self::luminancia($mini, 0, $y);
            for ($x = 1; $x < 9; $x++) {
                $atual = self::luminancia($mini, $x, $y);
                $bits .= $anterior > $atual ? '1' : '0';
                $anterior = $atual;
            }
        }

        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex(bindec($nibble));
        }

        return $hex;
    }

    public static function distanciaHash(string $a, string $b): int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16) {
            return 64;
        }

        $distancia = 0;
        for ($i = 0; $i < 16; $i++) {
            $distancia += substr_count(decbin(hexdec($a[$i]) ^ hexdec($b[$i])), '1');
        }

        return $distancia;
    }

    /** Recorta (em pixels da imagem já orientada) e devolve os bytes no formato pedido. */
    public static function recortar(GdImage $imagem, int $x, int $y, int $largura, int $altura, string $formato): string
    {
        $recorte = imagecreatetruecolor($largura, $altura);

        if ($formato === self::FORMATO_PNG) {
            imagealphablending($recorte, false);
            imagesavealpha($recorte, true);
        }

        imagecopy($recorte, $imagem, 0, 0, $x, $y, $largura, $altura);

        ob_start();
        $formato === self::FORMATO_PNG ? imagepng($recorte, null, 6) : imagejpeg($recorte, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * Encaixa a imagem inteira (sem cortar nada) numa tela de exatamente
     * $largura × $altura: redimensiona proporcionalmente e completa a sobra
     * com cinza claro neutro, centralizando a foto. Sem IA — só GD.
     */
    public static function encaixarEmTela(GdImage $imagem, int $largura, int $altura, string $formato): string
    {
        $origemLargura = imagesx($imagem);
        $origemAltura = imagesy($imagem);
        $escala = min($largura / $origemLargura, $altura / $origemAltura);
        $novaLargura = max(1, min($largura, (int) round($origemLargura * $escala)));
        $novaAltura = max(1, min($altura, (int) round($origemAltura * $escala)));

        $tela = imagecreatetruecolor($largura, $altura);
        imagefill($tela, 0, 0, imagecolorallocate($tela, 240, 240, 240));
        imagealphablending($tela, true);
        imagecopyresampled(
            $tela, $imagem,
            intdiv($largura - $novaLargura, 2), intdiv($altura - $novaAltura, 2), 0, 0,
            $novaLargura, $novaAltura, $origemLargura, $origemAltura
        );

        ob_start();
        $formato === self::FORMATO_PNG ? imagepng($tela, null, 6) : imagejpeg($tela, null, 92);

        return (string) ob_get_clean();
    }

    /**
     * Mapa de detalhe (magnitude do gradiente) numa versão reduzida da
     * imagem: usado para escolher um enquadramento com conteúdo, não parede lisa.
     *
     * @return array{mapa: array<int, array<int, float>>, largura: int, altura: int}
     */
    public static function mapaDetalhe(GdImage $imagem, int $larguraMapa = 96): array
    {
        $escala = $larguraMapa / max(1, imagesx($imagem));
        $alturaMapa = max(2, (int) round(imagesy($imagem) * $escala));
        $mini = imagecreatetruecolor($larguraMapa, $alturaMapa);
        imagecopyresampled($mini, $imagem, 0, 0, 0, 0, $larguraMapa, $alturaMapa, imagesx($imagem), imagesy($imagem));

        $lum = [];
        for ($y = 0; $y < $alturaMapa; $y++) {
            for ($x = 0; $x < $larguraMapa; $x++) {
                $lum[$y][$x] = self::luminancia($mini, $x, $y);
            }
        }

        $mapa = [];
        for ($y = 0; $y < $alturaMapa; $y++) {
            for ($x = 0; $x < $larguraMapa; $x++) {
                $dx = $lum[$y][min($x + 1, $larguraMapa - 1)] - $lum[$y][max($x - 1, 0)];
                $dy = $lum[min($y + 1, $alturaMapa - 1)][$x] - $lum[max($y - 1, 0)][$x];
                $mapa[$y][$x] = sqrt($dx * $dx + $dy * $dy);
            }
        }

        return ['mapa' => $mapa, 'largura' => $larguraMapa, 'altura' => $alturaMapa];
    }

    private static function luminancia(GdImage $imagem, int $x, int $y): float
    {
        $cor = imagecolorat($imagem, $x, $y);

        return 0.299 * (($cor >> 16) & 0xFF) + 0.587 * (($cor >> 8) & 0xFF) + 0.114 * ($cor & 0xFF);
    }

    /** Orientação EXIF (1 quando não há EXIF, a extensão não existe ou não é JPEG). */
    private static function orientacaoExif(string $bytes): int
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 1;
        }

        $fluxo = fopen('php://memory', 'r+b');
        fwrite($fluxo, $bytes);
        rewind($fluxo);
        $exif = @exif_read_data($fluxo);
        fclose($fluxo);

        $orientacao = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientacao >= 1 && $orientacao <= 8 ? $orientacao : 1;
    }
}
