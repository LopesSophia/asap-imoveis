<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only: nunca atualizado nem apagado pela aplicação. */
class AuditoriaAcesso extends Model
{
    public const UPDATED_AT = null;

    public const TIPO_DISPOSITIVO_TROCADO = 'dispositivo_trocado';

    public const TIPO_DISPOSITIVO_REVOGADO = 'dispositivo_revogado';

    public const TIPO_SENHA_REDEFINIDA = 'senha_redefinida';

    public const TIPO_SENHA_ALTERADA = 'senha_alterada';

    public const TIPO_PORTAL_VINCULADO = 'portal_vinculado';

    public const TIPO_PORTAL_DESVINCULADO = 'portal_desvinculado';

    public const TIPO_PRIMEIRO_NAVEGADOR = 'primeiro_navegador';

    public const ROTULOS = [
        self::TIPO_DISPOSITIVO_TROCADO => 'Troca de navegador',
        self::TIPO_DISPOSITIVO_REVOGADO => 'Revogação',
        self::TIPO_SENHA_REDEFINIDA => 'Senha redefinida',
        self::TIPO_SENHA_ALTERADA => 'Senha alterada',
        self::TIPO_PORTAL_VINCULADO => 'Vínculo com o Portal',
        self::TIPO_PORTAL_DESVINCULADO => 'Vínculo com o Portal removido',
        self::TIPO_PRIMEIRO_NAVEGADOR => 'Primeiro navegador liberado pelo cadastro',
    ];

    protected $table = 'auditoria_acesso';

    protected $fillable = ['tipo', 'user_id', 'admin_user_id', 'ip', 'dados'];

    protected function casts(): array
    {
        return ['dados' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('auditoria_acesso é append-only.'));
        static::deleting(fn () => throw new LogicException('auditoria_acesso é append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }
}
