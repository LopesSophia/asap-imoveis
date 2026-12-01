<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Análise de relevância do Edifício/Condomínio (campo nome_edificio).
 * Processo INTERNO: nada destas colunas entra no anúncio — só decide se o
 * nome pode ser destacado no primeiro parágrafo.
 *
 * Nenhum registro antigo é preenchido: o status fica nulo e passa a valer
 * "pendente" enquanto houver nome sem verificação.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->string('condominio_relevancia_status', 20)->nullable()->after('nome_edificio');
            $table->text('condominio_relevancia_justificativa')->nullable()->after('condominio_relevancia_status');
            $table->json('condominio_relevancia_metricas')->nullable()->after('condominio_relevancia_justificativa');
            $table->json('condominio_relevancia_fontes')->nullable()->after('condominio_relevancia_metricas');
            $table->timestamp('condominio_relevancia_verificado_em')->nullable()->after('condominio_relevancia_fontes');
            $table->string('condominio_relevancia_chave', 64)->nullable()->after('condominio_relevancia_verificado_em');
        });
    }

    public function down(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->dropColumn([
                'condominio_relevancia_status',
                'condominio_relevancia_justificativa',
                'condominio_relevancia_metricas',
                'condominio_relevancia_fontes',
                'condominio_relevancia_verificado_em',
                'condominio_relevancia_chave',
            ]);
        });
    }
};
