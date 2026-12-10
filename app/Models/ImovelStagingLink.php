<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link de vídeo ou tour virtual de um imóvel, cadastrado pelo administrador.
 * Só os marcados com incluir_no_relatorio aparecem no relatório final (tela e
 * cadastro-prontos.txt), na seção do destino e na ordem definida.
 */
class ImovelStagingLink extends Model
{
    public const DESTINO_VIDEOS = 'videos';

    public const DESTINO_TOUR = 'tour_virtual';

    public const DESTINOS = [
        self::DESTINO_VIDEOS => 'Vídeos',
        self::DESTINO_TOUR => 'Tour Virtual',
    ];

    protected $fillable = ['imovel_staging_id', 'titulo', 'url', 'destino', 'incluir_no_relatorio', 'ordem', 'criado_por_user_id'];

    protected function casts(): array
    {
        return [
            'incluir_no_relatorio' => 'boolean',
            'ordem' => 'integer',
        ];
    }

    public function imovelStaging(): BelongsTo
    {
        return $this->belongsTo(ImovelStaging::class);
    }
}
