<?php

namespace App\Models;

use App\Services\EntregaFotoService;
use App\Support\ArmazenamentoFotos;
use App\Support\MetadadosFoto;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['imovel_staging_id', 'caminho', 'ordem', 'itens_removiveis_sugeridos', 'edicao_ativa_id', 'hash_arquivo', 'hash_visual', 'formato', 'largura', 'altura'])]
class ImovelStagingFoto extends Model
{
    protected $appends = ['url', 'url_original'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'itens_removiveis_sugeridos' => 'array',
        ];
    }

    public function imovelStaging(): BelongsTo
    {
        return $this->belongsTo(ImovelStaging::class);
    }

    /**
     * Histórico completo de tentativas de edição desta foto (mais recente
     * primeiro) — nunca apagado, mesmo quando rejeitada ou substituída por
     * uma aprovação mais nova.
     */
    public function edicoes(): HasMany
    {
        return $this->hasMany(ImovelStagingFotoEdicao::class)->latest('id');
    }

    /**
     * Tentativa de edição ATIVA — aponta pra uma linha com status "aprovada"
     * ou é null (foto exibe o arquivo original). Nunca aponta pra uma linha
     * "rejeitada", "pendente", "processando" ou "erro".
     */
    public function edicaoAtiva(): BelongsTo
    {
        return $this->belongsTo(ImovelStagingFotoEdicao::class, 'edicao_ativa_id');
    }

    /**
     * URL do conteúdo ATIVO desta foto: a edição aprovada em vigor, se
     * houver, senão o arquivo original. É o que a grade de fotos, a capa e a
     * revisão final devem exibir — nunca precisam saber se existe edição.
     */
    public function getUrlAttribute(): ?string
    {
        // Consulta parcial (sem id/imovel_staging_id): não há como montar a URL.
        if ($this->id === null || $this->imovel_staging_id === null) {
            return null;
        }

        if ($this->anuncioPublicado()) {
            $caminho = $this->caminhoAtivo();

            // Anúncio publicado: link /storage legado preservado enquanto o
            // arquivo estiver no disco público; senão, rota pública da foto.
            return ArmazenamentoFotos::estaNoPublico($caminho)
                ? url('/storage/'.$caminho)
                : route('anuncios.foto', ['foto' => $this->id, 'v' => $this->edicao_ativa_id ?? 0]);
        }

        // Rascunho: só pela rota autenticada (dono do rascunho ou admin).
        return route('fotos.arquivo', [
            'imovelStaging' => $this->imovel_staging_id,
            'foto' => $this->id,
            'v' => $this->edicao_ativa_id ?? 0,
        ]);
    }

    /**
     * URL do arquivo ORIGINAL (caminho), sempre — independentemente de
     * existir edição ativa. Usado pela tela de comparação lado a lado.
     */
    public function getUrlOriginalAttribute(): ?string
    {
        if ($this->id === null || $this->imovel_staging_id === null) {
            return null;
        }

        if ($this->anuncioPublicado() && ArmazenamentoFotos::estaNoPublico($this->caminho)) {
            return url('/storage/'.$this->caminho);
        }

        return route('fotos.arquivo.original', ['imovelStaging' => $this->imovel_staging_id, 'foto' => $this->id]);
    }

    /**
     * As fotos seguem as permissões do rascunho; só ficam públicas quando o
     * anúncio está publicado (ImovelStaging::estaPublicado()).
     */
    public function anuncioPublicado(): bool
    {
        $staging = $this->relationLoaded('imovelStaging')
            ? $this->imovelStaging
            : ImovelStaging::query()->select(['id', 'status_propagacao'])->find($this->imovel_staging_id);

        return (bool) $staging?->estaPublicado();
    }

    /**
     * Caminho relativo (no disco da foto, não URL) do conteúdo ATIVO desta foto —
     * mesma resolução de getUrlAttribute(), mas devolvendo o caminho bruto
     * em vez da URL pública. Usado pelo pacote de entrega ao Prontos, que
     * precisa do arquivo de verdade, não de um link.
     */
    public function caminhoAtivo(): string
    {
        if ($this->edicao_ativa_id !== null && $this->edicaoAtiva?->caminho_arquivo_editado) {
            return $this->edicaoAtiva->caminho_arquivo_editado;
        }

        return $this->caminho;
    }

    /**
     * Assinaturas, formato e dimensões da versão ATIVA (a que vai para o
     * Prontos). Null quando o arquivo não existe.
     *
     * @return array{hash_arquivo: string, hash_visual: ?string, formato: ?string, largura: ?int, altura: ?int}|null
     */
    public function metadadosAtivos(): ?array
    {
        $linha = $this->edicao_ativa_id !== null && $this->edicaoAtiva?->caminho_arquivo_editado
            ? $this->edicaoAtiva
            : $this;

        $caminho = $linha === $this ? $this->caminho : $linha->caminho_arquivo_editado;

        if (! MetadadosFoto::garantir($linha, $caminho)) {
            return null;
        }

        return $linha->only(['hash_arquivo', 'hash_visual', 'formato', 'largura', 'altura']);
    }

    /** @var array{chave: string, dados: array}|null */
    private ?array $entregaPreparada = null;

    /**
     * Arquivo que vai para o Prontos (ZIP e download): a versão ativa, ou a
     * cópia 800 × 600 px gerada pelo sistema quando ela é menor que o mínimo.
     *
     * @return array{caminho: ?string, formato: ?string, largura: ?int, altura: ?int, ajustada: bool, problema: ?string}
     */
    public function entrega(): array
    {
        $chave = $this->edicao_ativa_id.'|'.$this->caminhoAtivo();

        if ($this->entregaPreparada === null || $this->entregaPreparada['chave'] !== $chave) {
            $this->entregaPreparada = ['chave' => $chave, 'dados' => app(EntregaFotoService::class)->preparar($this)];
        }

        return $this->entregaPreparada['dados'];
    }

    /**
     * Motivo pelo qual a foto não pode ir para o Prontos (null = pronta,
     * inclusive quando o sistema preparou a versão 800 × 600 px).
     */
    public function problemaEntrega(): ?string
    {
        return $this->entrega()['problema'];
    }
}
