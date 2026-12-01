<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Condição de mobília CANÔNICA: 'mobiliado', 'semimobiliado',
 * 'sem_mobilia' ou null (desconhecida — aguarda revisão humana). O
 * booleano legado "mobiliado" não comporta três situações e passa a ser
 * derivado deste campo.
 *
 * Compatibilidade com registros existentes (nada é apagado; o booleano
 * legado fica intacto):
 *  - mobiliado = true → condicao_mobilia = 'mobiliado', EXCETO quando o
 *    texto do corretor fala em semimobiliado/parcialmente mobiliado — aí a
 *    condição fica nula, para revisão humana (foi assim que o "Semi
 *    mobiliado" de cadastros antigos virou mobiliado = true);
 *  - mobiliado = false ou nulo → condicao_mobilia nula: "não mobiliado"
 *    antigo pode ter sido um semimobiliado, nunca vira "sem mobília" por
 *    presunção.
 */
return new class extends Migration
{
    private const PADRAO_SEMI = '/\bsemi[\s-]?mobiliad|\bparcialmente\s+mobiliad/iu';

    public function up(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->string('condicao_mobilia', 20)->nullable()->after('mobiliado');
        });

        $this->preencherCondicaoLegada();
    }

    /**
     * Idempotente: só toca registros com mobiliado = true e condição ainda
     * nula. Nunca altera o booleano legado nem a condição já escolhida.
     */
    public function preencherCondicaoLegada(): void
    {
        DB::table('imovel_stagings')
            ->where('mobiliado', true)
            ->whereNull('condicao_mobilia')
            ->select(['id', 'observacoes_corretor', 'diferenciais_outros'])
            ->chunkById(200, function ($registros) {
                foreach ($registros as $registro) {
                    $texto = (string) $registro->observacoes_corretor.' '.(string) $registro->diferenciais_outros;
                    if (preg_match(self::PADRAO_SEMI, $texto)) {
                        continue;
                    }
                    DB::table('imovel_stagings')->where('id', $registro->id)->update(['condicao_mobilia' => 'mobiliado']);
                }
            });
    }

    public function down(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->dropColumn('condicao_mobilia');
        });
    }
};
