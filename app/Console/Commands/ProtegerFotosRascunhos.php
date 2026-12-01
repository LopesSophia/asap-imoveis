<?php

namespace App\Console\Commands;

use App\Models\ImovelStaging;
use App\Support\ArmazenamentoFotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Bloqueia os links antigos /storage/imoveis/... das fotos de rascunho:
 * move os arquivos do disco público para o privado (mesmo caminho relativo,
 * sem tocar no banco). Fotos de anúncio publicado continuam no disco público.
 *
 *   php artisan asap:fotos:proteger-rascunhos --dry-run   (só relata)
 *   php artisan asap:fotos:proteger-rascunhos
 *
 * Idempotente: pode ser executado de novo sem efeito colateral.
 */
class ProtegerFotosRascunhos extends Command
{
    protected $signature = 'asap:fotos:proteger-rascunhos {--dry-run : apenas lista o que seria movido}';

    protected $description = 'Move as fotos de rascunhos não publicados do disco público para o privado';

    public function handle(): int
    {
        $publico = Storage::disk(ArmazenamentoFotos::DISCO_PUBLICO);
        $simular = (bool) $this->option('dry-run');
        $movidos = 0;
        $mantidos = 0;
        $falhas = 0;

        foreach ($publico->directories('imoveis') as $diretorio) {
            $id = basename($diretorio);
            $staging = ctype_digit($id) ? ImovelStaging::query()->find((int) $id, ['id', 'status_propagacao']) : null;

            $arquivos = $publico->allFiles($diretorio);

            // Anúncio publicado: fotos continuam públicas, com os mesmos links.
            if ($staging?->estaPublicado()) {
                $mantidos += count($arquivos);

                continue;
            }

            foreach ($arquivos as $arquivo) {
                if ($simular) {
                    $movidos++;

                    continue;
                }

                if (ArmazenamentoFotos::moverParaPrivado($arquivo)) {
                    $movidos++;
                } else {
                    $falhas++;
                    $this->warn("Não foi possível mover: {$arquivo}");
                }
            }
        }

        $this->info(($simular ? '[simulação] ' : '')."Arquivos de rascunho movidos para o disco privado: {$movidos}");
        $this->info("Arquivos de anúncios publicados mantidos públicos: {$mantidos}");

        if ($falhas > 0) {
            $this->error("Falhas: {$falhas}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
