<?php

namespace App\Models;

use App\Support\ArmazenamentoFotos;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'imovel_staging_foto_id',
    'solicitado_por_user_id',
    'itens_solicitados',
    'prompt_enviado',
    'provider',
    'modelo',
    'status',
    'caminho_arquivo_editado',
    'mensagem_erro',
    'iniciada_em',
    'concluida_em',
    'decidido_por_user_id',
    'decidida_em',
    'tipo',
    'caminho_base',
    'recorte',
    'edicao_anterior_id',
    'hash_arquivo',
    'hash_visual',
    'formato',
    'largura',
    'altura',
])]
class ImovelStagingFotoEdicao extends Model
{
    protected $table = 'imovel_staging_foto_edicoes';

    protected $appends = ['url'];

    /** Remoção de objeto pelo Gemini: só vale depois da aprovação do captador. */
    public const TIPO_REMOCAO = 'remocao';

    /** Recorte local (sem IA): aplicado na hora, pode ser reajustado ou desfeito. */
    public const TIPO_RECORTE = 'recorte';

    public const PENDENTE = 'pendente';

    public const PROCESSANDO = 'processando';

    public const GERADA = 'gerada';

    public const APROVADA = 'aprovada';

    public const REJEITADA = 'rejeitada';

    public const ERRO = 'erro';

    /**
     * Estados que ainda não têm um arquivo gerado para revisar — usados para
     * decidir se uma tentativa em curso já existe para uma foto (idempotência
     * contra duplo clique em "gerar edição").
     */
    public const EM_ANDAMENTO = [self::PENDENTE, self::PROCESSANDO];

    /**
     * Transições válidas da máquina de estados. pendente/processando são
     * geridas pelo job (nunca por uma ação do corretor); aprovar/rejeitar só
     * partem de "gerada". erro/rejeitada/aprovada são terminais para a
     * PRÓPRIA linha — uma nova tentativa é sempre uma linha nova.
     *
     * @var array<string, string[]>
     */
    private const TRANSICOES_VALIDAS = [
        self::PENDENTE => [self::PROCESSANDO],
        self::PROCESSANDO => [self::GERADA, self::ERRO],
        self::GERADA => [self::APROVADA, self::REJEITADA],
        self::APROVADA => [],
        self::REJEITADA => [],
        self::ERRO => [],
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'itens_solicitados' => 'array',
            'recorte' => 'array',
            'iniciada_em' => 'datetime',
            'concluida_em' => 'datetime',
            'decidida_em' => 'datetime',
        ];
    }

    public function imovelStagingFoto(): BelongsTo
    {
        return $this->belongsTo(ImovelStagingFoto::class);
    }

    public function solicitadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_user_id');
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_user_id');
    }

    public function podeTransicionarPara(string $novoStatus): bool
    {
        return in_array($novoStatus, self::TRANSICOES_VALIDAS[$this->status] ?? [], true);
    }

    /**
     * URL do arquivo editado desta tentativa — null enquanto não houver
     * "caminho_arquivo_editado" (pendente/processando/erro sem geração).
     */
    public function getUrlAttribute(): ?string
    {
        if ($this->caminho_arquivo_editado === null) {
            return null;
        }

        $foto = $this->imovelStagingFoto;

        // Mesma permissão da foto: link /storage só para anúncio publicado com
        // arquivo legado no disco público; senão, rota autenticada.
        if ($foto?->anuncioPublicado() && ArmazenamentoFotos::estaNoPublico($this->caminho_arquivo_editado)) {
            return url('/storage/'.$this->caminho_arquivo_editado);
        }

        return route('fotos.edicao.arquivo', [
            'imovelStaging' => $foto?->imovel_staging_id,
            'foto' => $this->imovel_staging_foto_id,
            'edicao' => $this->id,
        ]);
    }
}
