<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relatório final no formato do Prontos:
 *  - valor_locacao: valor da locação quando o imóvel é de venda E locação
 *    (em "locacao", o valor continua na coluna valor, como antes);
 *  - imovel_staging_links: vídeos e tour virtual cadastrados pelo
 *    administrador, com seleção e ordem do que entra no relatório.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->decimal('valor_locacao', 12, 2)->nullable()->after('valor');
        });

        Schema::create('imovel_staging_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imovel_staging_id')->constrained('imovel_stagings')->cascadeOnDelete();
            $table->string('titulo', 120);
            $table->string('url', 2048);
            $table->string('destino', 20); // videos | tour_virtual
            $table->boolean('incluir_no_relatorio')->default(true);
            $table->unsignedInteger('ordem')->default(0);
            $table->foreignId('criado_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['imovel_staging_id', 'destino', 'ordem']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imovel_staging_links');

        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->dropColumn('valor_locacao');
        });
    }
};
