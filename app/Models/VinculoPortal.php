<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VinculoPortal extends Model
{
    protected $table = 'vinculos_portal';

    protected $fillable = ['user_id', 'portal_user_id', 'portal_usuario', 'portal_nome', 'primeiro_navegador_ate', 'vinculado_por_user_id'];

    protected function casts(): array
    {
        return ['portal_user_id' => 'integer', 'primeiro_navegador_ate' => 'datetime'];
    }

    public function primeiroNavegadorLiberado(): bool
    {
        return $this->primeiro_navegador_ate?->isFuture() ?? false;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
