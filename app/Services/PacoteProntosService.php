<?php

namespace App\Services;

use App\Exceptions\PacoteProntosException;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingFoto;
use App\Support\ArmazenamentoFotos;
use App\Support\MetadadosFoto;
use App\Support\RegraFotosImovel;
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
    /**
     * Rótulos legíveis dos diferenciais (a lista fechada vem de
     * StoreImovelStagingRequest — mantida aqui só como rótulo de exibição,
     * não como nova fonte de validação).
     *
     * @var array<string, string>
     */
    private const ROTULOS_DIFERENCIAIS = [
        'armario_embutido' => 'Armário embutido',
        'cozinha_mobiliada' => 'Cozinha mobiliada',
        'portaria' => 'Portaria',
        'lavabo' => 'Lavabo',
        'churrasqueira' => 'Churrasqueira',
        'garagem' => 'Garagem',
        'quintal' => 'Quintal',
        'dependencia_empregados' => 'Dependência de empregados',
        // Checkbox "Serviços" do Prontos (mesmo rótulo da tela) — nunca
        // "Área de serviço", que é outro atributo.
        'servicos' => 'Serviços',
        'cozinha_americana' => 'Cozinha americana',
        'piscina' => 'Piscina',
    ];

    public const ROTULOS_CONDICAO_MOBILIA = [
        'mobiliado' => 'Mobiliado',
        'semimobiliado' => 'Semimobiliado',
        'sem_mobilia' => 'Sem mobília',
    ];

    /**
     * @return array<string, string> chave da seção => texto formatado.
     */
    public function montarSecoes(ImovelStaging $imovelStaging): array
    {
        return [
            'identificacao' => $this->secaoIdentificacao($imovelStaging),
            'medidas' => $this->secaoMedidas($imovelStaging),
            'negocio' => $this->secaoNegocio($imovelStaging),
            'adicionais' => $this->secaoAdicionais($imovelStaging),
            'anuncio' => $this->secaoAnuncio($imovelStaging),
            'fotos' => $this->secaoFotos($imovelStaging),
        ];
    }

    public function montarTextoCompleto(ImovelStaging $imovelStaging): string
    {
        return implode("\n\n", $this->montarSecoes($imovelStaging));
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
                '(o Prontos aceita JPG ou PNG com pelo menos 800 × 600 px; o sistema não conseguiu preparar estas).',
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
     * Decide QUAIS fotos entram no pacote e com que nome — sem tocar em
     * ZipArchive, pra manter a regra de negócio (capa primeiro e nunca
     * duplicada, edição APROVADA ativa substituindo o original nas fotos
     * "para o Prontos", pasta "originais" sempre com o arquivo original de
     * TODAS as fotos) testável independente da extensão "zip" estar
     * disponível.
     *
     * @return array<int, array{origem: string, destino: string}>
     */
    public function montarListaDeArquivos(ImovelStaging $imovelStaging): array
    {
        $fotos = $imovelStaging->fotos()->with(['edicaoAtiva', 'imovelStaging'])->orderBy('ordem')->get()->values();

        // Número visual (posição na grade) de cada foto, para as mensagens.
        $numeroPorId = $fotos->mapWithKeys(fn (ImovelStagingFoto $foto, int $i) => [$foto->id => $i + 1]);

        // Vão para "fotos-para-prontos" as versões ativas prontas (JPG/PNG
        // real, pelo menos 800 × 600 px) e, no lugar das menores, a cópia
        // 800 × 600 px gerada e conferida pelo sistema (mesmo arquivo do
        // download individual). Só o que o sistema não conseguiu preparar
        // vai para "precisam-de-ajuste", com o número da foto no nome.
        $prontas = $fotos->filter(fn (ImovelStagingFoto $foto) => $foto->problemaEntrega() === null)->values();
        $foraDoPadrao = $fotos->filter(fn (ImovelStagingFoto $foto) => $foto->problemaEntrega() !== null)->values();

        $fotoCapa = $prontas->firstWhere('id', $imovelStaging->foto_capa_id) ?? $prontas->first();

        $arquivos = [];

        // Fotos para o Prontos: capa primeiro (nunca duplicada), depois as
        // demais na ordem — sempre a versão ATIVA (recorte ou remoção
        // aprovada; caminhoAtivo() nunca resolve para uma edição rejeitada
        // ou apenas "gerada"/pendente).
        if ($fotoCapa) {
            $arquivos[] = [
                'origem' => $fotoCapa->entrega()['caminho'],
                'destino' => 'fotos-para-prontos/01-CAPA'.$this->extensaoReal($fotoCapa),
            ];
        }

        $indice = 1;
        foreach ($prontas as $foto) {
            if ($fotoCapa && $foto->id === $fotoCapa->id) {
                continue;
            }

            $indice++;
            $arquivos[] = [
                'origem' => $foto->entrega()['caminho'],
                'destino' => sprintf('fotos-para-prontos/%02d-foto%s', $indice, $this->extensaoReal($foto)),
            ];
        }

        foreach ($foraDoPadrao as $foto) {
            if (! ArmazenamentoFotos::existe($foto->caminhoAtivo())) {
                continue;
            }

            $arquivos[] = [
                'origem' => $foto->caminhoAtivo(),
                'destino' => sprintf('precisam-de-ajuste/foto-%02d%s', $numeroPorId[$foto->id], $this->extensaoReal($foto)),
            ];
        }

        // Pasta "originais": TODAS as fotos originais, sempre — nunca a
        // versão editada — para rastreabilidade completa independente do
        // que foi aprovado para uso.
        foreach ($fotos as $i => $foto) {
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

    private function secaoIdentificacao(ImovelStaging $imovelStaging): string
    {
        $linhas = [
            'IDENTIFICAÇÃO E LOCALIZAÇÃO',
            'CEP: '.$this->texto($imovelStaging->cep),
            'Tipo de imóvel: '.$this->texto($imovelStaging->tipo_imovel)
                .(($subtipo = RegraFotosImovel::rotuloSubtipo($imovelStaging->subtipo_imovel)) ? " ({$subtipo})" : ''),
            'Utilização: '.$this->texto($imovelStaging->utilizacao),
            'Em condomínio: '.$this->booleano($imovelStaging->em_condominio),
            'Nome do condomínio/edifício: '.$this->texto($imovelStaging->nome_edificio),
            'Estado: '.$this->texto($imovelStaging->estado),
            'Cidade: '.$this->texto($imovelStaging->cidade),
            'Bairro: '.$this->texto($imovelStaging->bairro),
            'Logradouro: '.$this->texto($imovelStaging->logradouro),
            'Número: '.($imovelStaging->sem_numero ? 'Sem número' : $this->texto($imovelStaging->numero)),
            'Complemento: '.$this->texto($imovelStaging->complemento),
        ];

        return implode("\n", $linhas);
    }

    private function secaoMedidas(ImovelStaging $imovelStaging): string
    {
        $linhas = [
            'MEDIDAS E CARACTERÍSTICAS',
            'Área útil (m²): '.$this->texto($imovelStaging->metragem),
            'Área total (m²): '.$this->texto($imovelStaging->area_total),
            'Dormitórios: '.$this->texto($imovelStaging->quartos),
            'Suítes: '.$this->texto($imovelStaging->suites),
            'Banheiros: '.$this->texto($imovelStaging->banheiros),
            'Salas: '.$this->texto($imovelStaging->salas),
            'Vagas: '.$this->texto($imovelStaging->vagas),
        ];

        return implode("\n", $linhas);
    }

    private function secaoNegocio(ImovelStaging $imovelStaging): string
    {
        $rotulos = [
            'venda' => 'Venda',
            'locacao' => 'Locação',
            'venda_e_locacao' => 'Venda e locação',
        ];

        $linhas = [
            'TIPO DE NEGÓCIO',
            'Negociação: '.($rotulos[$imovelStaging->negociacao] ?? $this->texto($imovelStaging->negociacao)),
            'Valor: '.$this->moeda($imovelStaging->valor),
        ];

        return implode("\n", $linhas);
    }

    private function secaoAdicionais(ImovelStaging $imovelStaging): string
    {
        $linhas = [
            'INFORMAÇÕES ADICIONAIS',
            'Condomínio (R$): '.$this->moeda($imovelStaging->condominio),
            'IPTU (R$): '.($imovelStaging->iptu_isento ? 'Isento' : $this->moeda($imovelStaging->iptu)),
            // Toggle "Imóvel está Mobiliado?" do Prontos: derivado SÓ da
            // condição canônica. Semimobiliado e sem mobília → "Não";
            // condição não revisada → "—" (nunca anunciada como mobiliada,
            // mesmo com o booleano legado marcado).
            'Mobiliado: '.$this->booleano($imovelStaging->mobiliadoParaIntegracao()),
            'Condição da mobília: '.(self::ROTULOS_CONDICAO_MOBILIA[$imovelStaging->condicao_mobilia] ?? 'Não informada (revisar)'),
            'Chaves: '.$this->texto($imovelStaging->chaves),
            'Ano de construção: '.$this->texto($imovelStaging->ano_construcao),
        ];

        return implode("\n", $linhas);
    }

    private function secaoAnuncio(ImovelStaging $imovelStaging): string
    {
        $diferenciais = collect($imovelStaging->diferenciais_uniao ?? [])
            ->map(fn ($slug) => self::ROTULOS_DIFERENCIAIS[$slug] ?? $slug)
            ->implode(', ');

        // Nunca exporta "Observações úteis": as observações brutas da
        // análise fotográfica (e as notas internas do corretor) são
        // material INTERNO — IDs de foto, cores, móveis, inferências —
        // e não podem ir para o texto copiado, para o ZIP nem para o
        // Prontos.
        $linhas = [
            'CONTEÚDO DO ANÚNCIO',
            'Título: '.$this->texto($imovelStaging->titulo_site),
            '',
            'Descrição:',
            $this->texto($imovelStaging->descricao_gerada),
            '',
            'Diferenciais: '.($diferenciais !== '' ? $diferenciais : '—'),
        ];

        return implode("\n", $linhas);
    }

    private function secaoFotos(ImovelStaging $imovelStaging): string
    {
        $fotos = $imovelStaging->fotos()->with(['edicaoAtiva', 'imovelStaging'])->orderBy('ordem')->get();
        $total = $fotos->count();
        $pendencias = $this->fotosQuePrecisamDeAjuste($imovelStaging);
        $prontas = $total - count($pendencias);
        $ajustadas = $fotos->filter(fn (ImovelStagingFoto $foto) => $foto->entrega()['ajustada'])->count();
        $minimo = RegraFotosImovel::minimoPara($imovelStaging);

        $linhas = [
            'FOTOS',
            "{$prontas} foto(s) pronta(s) para o Prontos (JPG/PNG, mínimo 800 × 600 px) — ver pasta \"fotos-para-prontos\" no pacote ZIP (01-CAPA é a foto de capa).",
            ...($ajustadas > 0 ? ["{$ajustadas} delas eram menores e foram ampliadas automaticamente para 800 × 600 px (foto inteira, borda neutra quando a proporção é diferente; o original foi preservado)."] : []),
            $prontas >= $minimo
                ? "Mínimo para este tipo de imóvel: {$minimo} fotos (atingido)."
                : "Mínimo para este tipo de imóvel: {$minimo} fotos — faltam ".($minimo - $prontas).'.',
        ];

        if ($pendencias !== []) {
            $linhas[] = 'Precisam de ajuste:';
            array_push($linhas, ...$pendencias);
        }

        return implode("\n", $linhas);
    }

    private function texto($valor): string
    {
        return $valor === null || $valor === '' ? '—' : (string) $valor;
    }

    private function moeda($valor): string
    {
        return $valor === null ? '—' : 'R$ '.number_format((float) $valor, 2, ',', '.');
    }

    private function booleano($valor): string
    {
        return $valor === null ? '—' : ($valor ? 'Sim' : 'Não');
    }
}
