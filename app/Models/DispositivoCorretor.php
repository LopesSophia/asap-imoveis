<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Navegador do corretor (pendente | ativo | recusado). No máximo um ativo por
 * conta (índice único em ativo_chave).
 */
class DispositivoCorretor extends Model
{
    public const STATUS_PENDENTE = 'pendente';

    public const STATUS_ATIVO = 'ativo';

    public const STATUS_RECUSADO = 'recusado';

    protected $table = 'dispositivos_corretor';

    protected $fillable = [
        'user_id',
        'status',
        'ativo_chave',
        'token_hash',
        'nome',
        'user_agent',
        'ip_solicitacao',
        'ultimo_ip',
        'solicitado_em',
        'decidido_em',
        'decidido_por_user_id',
        'ultimo_acesso_em',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'solicitado_em' => 'datetime',
            'decidido_em' => 'datetime',
            'ultimo_acesso_em' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_user_id');
    }

    public function sessoes(): HasMany
    {
        return $this->hasMany(SessaoDispositivo::class, 'dispositivo_id');
    }

    public function rotulo(): string
    {
        return $this->nome ?: 'Navegador #'.$this->id;
    }
}
