<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto do endereço exatamente como o corretor digitou no campo
 * "Endereço completo do imóvel": fica para conferência na revisão e para
 * reabrir a primeira etapa sem depender da extração.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->text('endereco_informado')->nullable()->after('complemento');
        });
    }

    public function down(): void
    {
        Schema::table('imovel_stagings', function (Blueprint $table) {
            $table->dropColumn('endereco_informado');
        });
    }
};
