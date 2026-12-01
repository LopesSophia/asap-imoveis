<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Fotos dentro do padrao de entrega do Prontos (JPG de 800 x 600 px) e
 * fotos com conteudo proprio (para nao virarem duplicatas umas das outras).
 */
trait CriaFotosDeEntrega
{
    protected function fotoDeEntrega(string $nome = 'foto.jpg', int $largura = 800, int $altura = 600): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, $this->bytesJpg($largura, $altura, crc32($nome)));
    }

    /** Grava direto no disco privado um JPG valido no caminho informado. */
    protected function gravarFotoDeEntrega(string $caminho, int $largura = 800, int $altura = 600): void
    {
        Storage::disk('local')->put($caminho, $this->bytesJpg($largura, $altura, crc32($caminho)));
    }

    /** JPG com padrao de blocos derivado da semente (fotos diferentes entre si). */
    protected function bytesJpg(int $largura, int $altura, int $semente = 1, string $formato = 'jpg'): string
    {
        mt_srand($semente);
        $imagem = imagecreatetruecolor($largura, $altura);
        $bloco = max(8, intdiv(min($largura, $altura), 6));
        for ($y = 0; $y < $altura; $y += $bloco) {
            for ($x = 0; $x < $largura; $x += $bloco) {
                $cor = imagecolorallocate($imagem, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
                imagefilledrectangle($imagem, $x, $y, $x + $bloco - 1, $y + $bloco - 1, $cor);
            }
        }

        ob_start();
        $formato === 'png' ? imagepng($imagem) : imagejpeg($imagem, null, 90);

        return (string) ob_get_clean();
    }
}
