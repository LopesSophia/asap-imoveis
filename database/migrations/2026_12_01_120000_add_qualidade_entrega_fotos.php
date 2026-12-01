<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entrega de fotos (mínimo por tipo, duplicadas, recorte local e validação
 * de formato/dimensão). Só colunas novas e anuláveis: fotos antigas ganham
 * as assinaturas sob demanda (App\Support\MetadadosFoto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            // Subtipo informado no cadastro (sobrado, studio, kitnet, sala
            // comercial...). Define o mínimo de fotos junto com tipo_imovel.
            $table->string('subtipo_imovel', 40)->nullable()->after('tipo_imovel');
            // Pares de possíveis duplicadas que o captador marcou como fotos diferentes.
            $table->json('duplicidades_ignoradas')->nullable();
        });

        Schema::table('imovel_staging_fotos', function (Blueprint $table) {
            $table->string('hash_arquivo', 64)->nullable()->index();
            $table->string('hash_visual', 16)->nullable();
            $table->string('formato', 10)->nullable();
            $table->unsignedInteger('largura')->nullable();
            $table->unsignedInteger('altura')->nullable();
        });

        Schema::table('imovel_staging_foto_edicoes', function (Blueprint $table) {
            // "remocao" (Gemini, exige aprovação) ou "recorte" (local, sem IA).
            $table->string('tipo', 20)->default('remocao');
            // Arquivo de partida desta versão (original ou outra versão aprovada).
            $table->string('caminho_base')->nullable();
            // Recorte: {x, y, largura, altura} em pixels do arquivo base.
            $table->json('recorte')->nullable();
            // Versão que estava ativa antes do recorte (para "Desfazer").
            $table->unsignedBigInteger('edicao_anterior_id')->nullable();
            $table->string('hash_arquivo', 64)->nullable();
            $table->string('hash_visual', 16)->nullable();
            $table->string('formato', 10)->nullable();
            $table->unsignedInteger('largura')->nullable();
            $table->unsignedInteger('altura')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('imovel_staging_foto_edicoes', function (Blueprint $table) {
            $table->dropColumn(['tipo', 'caminho_base', 'recorte', 'edicao_anterior_id', 'hash_arquivo', 'hash_visual', 'formato', 'largura', 'altura']);
        });

        Schema::table('imovel_staging_fotos', function (Blueprint $table) {
            $table->dropIndex(['hash_arquivo']);
            $table->dropColumn(['hash_arquivo', 'hash_visual', 'formato', 'largura', 'altura']);
        });

        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->dropColumn(['subtipo_imovel', 'duplicidades_ignoradas']);
        });
    }
};
