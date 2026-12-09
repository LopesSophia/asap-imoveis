<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Troca e redefinição de senha.
 *
 *  - senha_temporaria: a conta entrou com senha inicial ou redefinida pelo
 *    administrador e precisa escolher a senha pessoal antes de usar o ASAP.
 *  - senha_versao: muda a cada troca/redefinição; sessões abertas com uma
 *    versão anterior são encerradas.
 *
 * Aditiva e com defaults neutros: as contas existentes continuam entrando
 * com as senhas atuais, sem troca obrigatória e sem perder a sessão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('senha_temporaria')->default(false)->after('ativo');
            $table->unsignedInteger('senha_versao')->default(0)->after('senha_temporaria');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['senha_temporaria', 'senha_versao']);
        });
    }
};
