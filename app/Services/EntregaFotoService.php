<?php

namespace App\Services;

use App\Models\ImovelStagingFoto;
use App\Support\ArmazenamentoFotos;
use App\Support\ImagemLocal;
use App\Support\MetadadosFoto;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Arquivo que vai para o Prontos (ZIP e download individual) de cada foto.
 *
 *  - Versão ativa já no padrão (JPG/PNG, pelo menos 800 × 600 px): vai como está.
 *  - Versão ativa JPG/PNG menor que 800 × 600 px: o sistema gera, sem IA,
 *    uma cópia de exatamente 800 × 600 px no mesmo formato (foto inteira,
 *    ampliada proporcionalmente, sobra preenchida com cinza neutro). A
 *    fonte é a versão ATIVA (original, recorte ou remoção aprovada); o
 *    original e as edições nunca são alterados.
 *  - O arquivo gerado é conferido (formato real e 800 × 600 px) antes de
 *    contar como pronto; se algo falhar, a foto fica "precisa de ajuste"
 *    com o motivo.
 *
 * A cópia fica em entrega-ajustada/{imóvel}/{foto}-{assinatura da fonte}.{ext}:
 * ZIP e download servem o MESMO arquivo, e qualquer nova edição da foto
 * (assinatura diferente) gera outra cópia e descarta a anterior.
 */
class EntregaFotoService
{
    public const DIRETORIO = 'entrega-ajustada';

    /**
     * @return array{caminho: ?string, formato: ?string, largura: ?int, altura: ?int, ajustada: bool, problema: ?string}
     */
    public function preparar(ImovelStagingFoto $foto): array
    {
        $meta = $foto->metadadosAtivos();
        $problema = MetadadosFoto::problemaEntrega($meta);

        if ($problema === null) {
            return $this->resultado($foto->caminhoAtivo(), $meta, false, null);
        }

        if (! $this->podeAjustar($meta)) {
            return $this->resultado(null, $meta, false, $problema);
        }

        $destino = $this->caminhoAjustado($foto, $meta);

        try {
            if (! $this->arquivoValido($destino, $meta['formato'])) {
                $this->gerar($foto, $meta, $destino);
            }
        } catch (Throwable $e) {
            Log::warning('EntregaFotoService: falha ao preparar a versão 800 × 600.', ['foto_id' => $foto->id, 'erro' => $e->getMessage()]);
            ArmazenamentoFotos::apagar($destino);

            return $this->resultado(null, $meta, false, $this->falha("{$meta['largura']} × {$meta['altura']} px", $e->getMessage()));
        }

        $this->descartarAntigos($foto, $destino);

        return $this->resultado($destino, [
            'formato' => $meta['formato'],
            'largura' => MetadadosFoto::LARGURA_MINIMA,
            'altura' => MetadadosFoto::ALTURA_MINIMA,
        ], true, null);
    }

    /** Remove as cópias ajustadas de uma foto (ao apagar ou substituir a foto). */
    public function apagarAjustes(ImovelStagingFoto $foto): void
    {
        $this->descartarAntigos($foto, null);
    }

    /** Só JPG/PNG legíveis e abaixo do mínimo em alguma das medidas. */
    private function podeAjustar(?array $meta): bool
    {
        return $meta !== null
            && in_array($meta['formato'] ?? null, MetadadosFoto::FORMATOS_ENTREGA, true)
            && (int) ($meta['largura'] ?? 0) > 0
            && (int) ($meta['altura'] ?? 0) > 0;
    }

    private function caminhoAjustado(ImovelStagingFoto $foto, array $meta): string
    {
        return sprintf(
            '%s/%d/%d-%s-%dx%d.%s',
            self::DIRETORIO,
            $foto->imovel_staging_id,
            $foto->id,
            substr((string) $meta['hash_arquivo'], 0, 16),
            MetadadosFoto::LARGURA_MINIMA,
            MetadadosFoto::ALTURA_MINIMA,
            $meta['formato']
        );
    }

    private function gerar(ImovelStagingFoto $foto, array $meta, string $destino): void
    {
        $bytes = ArmazenamentoFotos::ler($foto->caminhoAtivo());
        $imagem = $bytes ? ImagemLocal::carregar($bytes) : null;
        if ($imagem === null) {
            throw new \RuntimeException('não foi possível abrir a imagem');
        }

        $ajustada = ImagemLocal::encaixarEmTela($imagem, MetadadosFoto::LARGURA_MINIMA, MetadadosFoto::ALTURA_MINIMA, $meta['formato']);

        if (! ArmazenamentoFotos::gravar($destino, $ajustada)) {
            throw new \RuntimeException('não foi possível gravar o arquivo');
        }

        if (! $this->arquivoValido($destino, $meta['formato'])) {
            throw new \RuntimeException('o arquivo gerado não ficou em '.MetadadosFoto::LARGURA_MINIMA.' × '.MetadadosFoto::ALTURA_MINIMA.' px');
        }
    }

    /** Arquivo existe, é do formato esperado e tem exatamente 800 × 600 px. */
    private function arquivoValido(string $caminho, string $formato): bool
    {
        $bytes = ArmazenamentoFotos::existe($caminho) ? ArmazenamentoFotos::ler($caminho) : null;
        if (! $bytes) {
            return false;
        }

        $dimensoes = ImagemLocal::dimensoes($bytes);

        return ImagemLocal::formatoReal($bytes) === $formato
            && ($dimensoes['largura'] ?? null) === MetadadosFoto::LARGURA_MINIMA
            && ($dimensoes['altura'] ?? null) === MetadadosFoto::ALTURA_MINIMA
            && ImagemLocal::carregar($bytes) !== null;
    }

    private function descartarAntigos(ImovelStagingFoto $foto, ?string $manter): void
    {
        $prefixo = self::DIRETORIO."/{$foto->imovel_staging_id}/{$foto->id}-";

        foreach (ArmazenamentoFotos::listarPrivados(self::DIRETORIO."/{$foto->imovel_staging_id}") as $arquivo) {
            if (str_starts_with($arquivo, $prefixo) && $arquivo !== $manter) {
                ArmazenamentoFotos::apagar($arquivo);
            }
        }
    }

    private function falha(string $dimensoes, string $motivo): string
    {
        return "{$dimensoes}: abaixo do mínimo de ".MetadadosFoto::LARGURA_MINIMA.' × '.MetadadosFoto::ALTURA_MINIMA
            ." px e o sistema não conseguiu preparar a versão ajustada ({$motivo}). Substitua por uma foto maior.";
    }

    /**
     * @return array{caminho: ?string, formato: ?string, largura: ?int, altura: ?int, ajustada: bool, problema: ?string}
     */
    private function resultado(?string $caminho, ?array $meta, bool $ajustada, ?string $problema): array
    {
        return [
            'caminho' => $caminho,
            'formato' => $meta['formato'] ?? null,
            'largura' => isset($meta['largura']) ? (int) $meta['largura'] : null,
            'altura' => isset($meta['altura']) ? (int) $meta['altura'] : null,
            'ajustada' => $ajustada,
            'problema' => $problema,
        ];
    }
}
