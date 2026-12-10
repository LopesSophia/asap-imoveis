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
 *  - Versão ativa já no padrão (JPG/PNG, pelo menos 800 × 600 px na
 *    horizontal ou 600 × 800 px na vertical): vai como está.
 *  - Versão ativa JPG/PNG abaixo do mínimo da sua orientação: o sistema gera,
 *    sem IA, uma cópia de exatamente 800 × 600 px (horizontal ou quadrada) ou
 *    600 × 800 px (vertical) no mesmo formato (foto inteira,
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

        $alvo = MetadadosFoto::minimoPara((int) $meta['largura'], (int) $meta['altura']);
        $destino = $this->caminhoAjustado($foto, $meta, $alvo);

        try {
            if (! $this->arquivoValido($destino, $meta['formato'], $alvo)) {
                $this->gerar($foto, $meta, $destino, $alvo);
            }
        } catch (Throwable $e) {
            Log::warning('EntregaFotoService: falha ao preparar a versão no tamanho mínimo.', ['foto_id' => $foto->id, 'erro' => $e->getMessage()]);
            ArmazenamentoFotos::apagar($destino);

            return $this->resultado(null, $meta, false, $this->falha((int) $meta['largura'], (int) $meta['altura'], $e->getMessage()));
        }

        $this->descartarAntigos($foto, $destino);

        return $this->resultado($destino, [
            'formato' => $meta['formato'],
            'largura' => $alvo['largura'],
            'altura' => $alvo['altura'],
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

    /** @param  array{largura: int, altura: int}  $alvo */
    private function caminhoAjustado(ImovelStagingFoto $foto, array $meta, array $alvo): string
    {
        return sprintf(
            '%s/%d/%d-%s-%dx%d.%s',
            self::DIRETORIO,
            $foto->imovel_staging_id,
            $foto->id,
            substr((string) $meta['hash_arquivo'], 0, 16),
            $alvo['largura'],
            $alvo['altura'],
            $meta['formato']
        );
    }

    /** @param  array{largura: int, altura: int}  $alvo */
    private function gerar(ImovelStagingFoto $foto, array $meta, string $destino, array $alvo): void
    {
        $bytes = ArmazenamentoFotos::ler($foto->caminhoAtivo());
        $imagem = $bytes ? ImagemLocal::carregar($bytes) : null;
        if ($imagem === null) {
            throw new \RuntimeException('não foi possível abrir a imagem');
        }

        $ajustada = ImagemLocal::encaixarEmTela($imagem, $alvo['largura'], $alvo['altura'], $meta['formato']);

        if (! ArmazenamentoFotos::gravar($destino, $ajustada)) {
            throw new \RuntimeException('não foi possível gravar o arquivo');
        }

        if (! $this->arquivoValido($destino, $meta['formato'], $alvo)) {
            throw new \RuntimeException("o arquivo gerado não ficou em {$alvo['largura']} × {$alvo['altura']} px");
        }
    }

    /**
     * Arquivo existe, é do formato esperado e tem exatamente o tamanho alvo.
     *
     * @param  array{largura: int, altura: int}  $alvo
     */
    private function arquivoValido(string $caminho, string $formato, array $alvo): bool
    {
        $bytes = ArmazenamentoFotos::existe($caminho) ? ArmazenamentoFotos::ler($caminho) : null;
        if (! $bytes) {
            return false;
        }

        $dimensoes = ImagemLocal::dimensoes($bytes);

        return ImagemLocal::formatoReal($bytes) === $formato
            && ($dimensoes['largura'] ?? null) === $alvo['largura']
            && ($dimensoes['altura'] ?? null) === $alvo['altura']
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

    private function falha(int $largura, int $altura, string $motivo): string
    {
        return "{$largura} × {$altura} px: abaixo do mínimo de ".MetadadosFoto::rotuloMinimo($largura, $altura)
            ." e o sistema não conseguiu preparar a versão ajustada ({$motivo}). Substitua por uma foto maior.";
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
