<?php

namespace App\Services;

use App\Exceptions\PacoteProntosException;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Support\ArmazenamentoFotos;
use App\Support\MetadadosFoto;
use ZipArchive;

/**
 * Monta o pacote de entrega ao Prontos: o texto formatado (usado tanto
 * pelos botões "copiar" quanto dentro do ZIP) e o próprio arquivo ZIP.
 * Fonte única de verdade para os dois — nunca duplica a formatação.
 *
 * Não existe integração real com o Prontos nesta versão: isto só PREPARA
 * um pacote para o corretor copiar/baixar manualmente.
 */
class PacoteProntosService
{
    public const ROTULOS_CONDICAO_MOBILIA = [
        'mobiliado' => 'Mobiliado',
        'semimobiliado' => 'Semimobiliado',
        'sem_mobilia' => 'Sem mobília',
    ];

    /**
     * cadastro-prontos.txt: o mesmo relatório da tela final, na ordem do
     * formulário do Prontos (RelatorioProntosService é a fonte única).
     */
    public function montarTextoCompleto(ImovelStaging $imovelStaging): string
    {
        $relatorio = app(RelatorioProntosService::class);

        return $relatorio->texto($relatorio->montar($imovelStaging));
    }

    /**
     * Gera o ZIP em um arquivo temporário e devolve o caminho — nunca toca
     * nos arquivos originais, só LÊ e copia. Chamador é responsável por
     * apagar o arquivo temporário depois de servir o download.
     */
    public function gerarZip(ImovelStaging $imovelStaging): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new PacoteProntosException('A extensão PHP "zip" não está disponível neste servidor. Peça para o suporte habilitar a extensão "zip" no php.ini.');
        }

        $caminhoZip = tempnam(sys_get_temp_dir(), 'prontos_').'.zip';
        $zip = new ZipArchive;

        if ($zip->open($caminhoZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new PacoteProntosException('Não foi possível criar o arquivo ZIP.');
        }

        $zip->addFromString('cadastro-prontos.txt', $this->montarTextoCompleto($imovelStaging));

        $pendencias = $this->fotosQuePrecisamDeAjuste($imovelStaging);
        if ($pendencias !== []) {
            $zip->addFromString('AJUSTAR-ANTES-DE-ENVIAR.txt', implode("\n", [
                'Estas fotos NÃO estão em "fotos-para-prontos" porque precisam de ajuste',
                '(o Prontos aceita '.MetadadosFoto::REGRA_TEXTO.'; o sistema não conseguiu preparar estas).',
                'Elas estão na pasta "precisam-de-ajuste".',
                '',
                ...$pendencias,
            ]));
        }

        foreach ($this->montarListaDeArquivos($imovelStaging) as $arquivo) {
            $zip->addFile($this->caminhoAbsolutoSeguro($arquivo['origem']), $arquivo['destino']);
        }

        $zip->close();

        return $caminhoZip;
    }

    /**
     * Ordem de entrega das fotos — a MESMA na galeria do relatório, no
     * download individual e no ZIP: capa primeiro (nunca duplicada), depois
     * as demais prontas na ordem da galeria. Cada uma aponta para o arquivo
     * final (versão ativa ou a cópia ampliada no tamanho mínimo).
     *
     * @return array{prontas: array<int, array{foto: ImovelStagingFoto, numero_revisao: int, numero_entrega: int, nome: string, capa: bool, entrega: array}>, pendentes: array<int, array{foto: ImovelStagingFoto, numero_revisao: int, problema: string}>}
     */
    public function fotosDeEntrega(ImovelStaging $imovelStaging): array
    {
        $fotos = $imovelStaging->fotos()->with(['edicaoAtiva', 'imovelStaging'])->orderBy('ordem')->get()->values();

        $prontas = [];
        $pendentes = [];
        foreach ($fotos as $i => $foto) {
            $entrega = $foto->entrega();
            if ($entrega['problema'] === null) {
                $prontas[] = ['foto' => $foto, 'numero_revisao' => $i + 1, 'entrega' => $entrega];
            } else {
                $pendentes[] = ['foto' => $foto, 'numero_revisao' => $i + 1, 'problema' => $entrega['problema']];
            }
        }

        $indiceCapa = 0;
        foreach ($prontas as $i => $item) {
            if ((int) $item['foto']->id === (int) $imovelStaging->foto_capa_id) {
                $indiceCapa = $i;
                break;
            }
        }
        if ($prontas !== []) {
            $capa = array_splice($prontas, $indiceCapa, 1);
            array_unshift($prontas, $capa[0]);
        }

        foreach ($prontas as $i => &$item) {
            $item['numero_entrega'] = $i + 1;
            $item['capa'] = $i === 0;
            $item['nome'] = sprintf('%02d-%s.%s', $i + 1, $i === 0 ? 'CAPA' : 'foto', $item['entrega']['formato']);
        }
        unset($item);

        return ['prontas' => $prontas, 'pendentes' => $pendentes];
    }

    /**
     * Decide QUAIS arquivos entram no pacote e com que nome — sem tocar em
     * ZipArchive (testável sem a extensão "zip"):
     *  - fotos-para-prontos/NN-...: as prontas, na ordem de fotosDeEntrega();
     *  - precisam-de-ajuste/foto-NN: a versão ativa das que o sistema não
     *    conseguiu preparar (NN = número da foto na revisão);
     *  - originais/: TODOS os originais, sempre, para rastreabilidade.
     *
     * @return array<int, array{origem: string, destino: string}>
     */
    public function montarListaDeArquivos(ImovelStaging $imovelStaging): array
    {
        $entrega = $this->fotosDeEntrega($imovelStaging);
        $arquivos = [];

        foreach ($entrega['prontas'] as $item) {
            $arquivos[] = ['origem' => $item['entrega']['caminho'], 'destino' => 'fotos-para-prontos/'.$item['nome']];
        }

        foreach ($entrega['pendentes'] as $item) {
            if (! ArmazenamentoFotos::existe($item['foto']->caminhoAtivo())) {
                continue;
            }

            $arquivos[] = [
                'origem' => $item['foto']->caminhoAtivo(),
                'destino' => sprintf('precisam-de-ajuste/foto-%02d%s', $item['numero_revisao'], $this->extensaoReal($item['foto'])),
            ];
        }

        foreach ($imovelStaging->fotos()->orderBy('ordem')->get()->values() as $i => $foto) {
            $arquivos[] = [
                'origem' => $foto->caminho,
                'destino' => sprintf('originais/%02d-original%s', $i + 1, $this->extensao($foto->caminho)),
            ];
        }

        return $arquivos;
    }

    /**
     * "Foto N: motivo" de cada foto cuja versão ativa não pode ir para o Prontos.
     *
     * @return array<int, string>
     */
    public function fotosQuePrecisamDeAjuste(ImovelStaging $imovelStaging): array
    {
        return $imovelStaging->fotos()->with(['edicaoAtiva', 'imovelStaging'])->orderBy('ordem')->get()->values()
            ->map(fn (ImovelStagingFoto $foto, int $i) => ($problema = $foto->problemaEntrega()) !== null ? 'Foto '.($i + 1).": {$problema}" : null)
            ->filter()
            ->values()
            ->all();
    }

    /** Extensão pelo formato REAL do arquivo entregue (não pelo nome). */
    private function extensaoReal(ImovelStagingFoto $foto): string
    {
        $formato = $foto->entrega()['formato'] ?? null;

        return in_array($formato, MetadadosFoto::FORMATOS_ENTREGA, true) ? ".{$formato}" : $this->extensao($foto->caminhoAtivo());
    }

    private function extensao(string $caminho): string
    {
        $extensao = pathinfo($caminho, PATHINFO_EXTENSION);

        return $extensao !== '' ? ".{$extensao}" : '';
    }

    /**
     * Resolve um caminho relativo do disco da foto (privado ou público legado) para um caminho
     * absoluto real, recusando qualquer resultado que escape da raiz do
     * disco (proteção contra path traversal) ou que não exista.
     */
    private function caminhoAbsolutoSeguro(string $caminhoRelativo): string
    {
        if (! ArmazenamentoFotos::existe($caminhoRelativo)) {
            throw new PacoteProntosException("Arquivo de foto não encontrado: \"{$caminhoRelativo}\".");
        }

        $raiz = realpath((string) ArmazenamentoFotos::raizDe($caminhoRelativo));
        $absoluto = realpath((string) ArmazenamentoFotos::caminhoAbsoluto($caminhoRelativo));

        if ($raiz === false || $absoluto === false || ! str_starts_with($absoluto, $raiz)) {
            throw new PacoteProntosException('Caminho de arquivo inválido.');
        }

        return $absoluto;
    }
}
