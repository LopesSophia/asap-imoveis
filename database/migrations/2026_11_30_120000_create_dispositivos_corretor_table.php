<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acesso do corretor por navegador aprovado: e-mail + senha +
 * cookie persistente do navegador aprovado pelo administrador (um por
 * corretor). O IP fica apenas para auditoria.
 *
 * Aditiva: users ganha perfil/ativo com defaults seguros; tabelas novas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('perfil', 20)->default('corretor')->after('password');
            $table->boolean('ativo')->default(true)->after('perfil');
        });

        Schema::create('dispositivos_corretor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // pendente | ativo | recusado. Dispositivo substituído ou revogado é
            // apagado (credencial revogada, vínculo removido); só o evento fica
            // em auditoria_acesso.
            $table->string('status', 20)->default('pendente')->index();
            // = user_id somente enquanto status = ativo. O índice único garante,
            // no banco, no máximo 1 dispositivo autorizado por conta.
            $table->unsignedBigInteger('ativo_chave')->nullable()->unique();
            // Hash SHA-256 do token aleatório guardado no cookie persistente do
            // navegador (HttpOnly). O token em si nunca é gravado no servidor.
            // O mesmo navegador pode ser pedido por mais de uma conta: a
            // unicidade é por conta.
            $table->char('token_hash', 64);
            $table->string('nome', 120)->nullable();
            $table->text('user_agent')->nullable();
            // Auditoria apenas: nunca usado como fator de autorização.
            $table->string('ip_solicitacao', 45)->nullable();
            $table->string('ultimo_ip', 45)->nullable();
            $table->timestamp('solicitado_em')->nullable();
            $table->timestamp('decidido_em')->nullable();
            $table->foreignId('decidido_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ultimo_acesso_em')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->unique(['user_id', 'token_hash']);
        });

        // Sessões abertas por cada dispositivo: permitem destruí-las na troca/revogação.
        Schema::create('sessoes_dispositivo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispositivo_id')->constrained('dispositivos_corretor')->cascadeOnDelete();
            $table->string('session_id')->index();
            $table->timestamp('created_at')->nullable();
        });

        // Append-only. Guarda o evento da troca (e da revogação) com o que
        // identificava o aparelho removido, já que a linha dele deixa de existir.
        Schema::create('auditoria_acesso', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 40)->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->json('dados')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auditoria_acesso');
        Schema::dropIfExists('sessoes_dispositivo');
        Schema::dropIfExists('dispositivos_corretor');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['perfil', 'ativo']);
        });
    }
};
