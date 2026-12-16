<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculo entre a conta do ASAP e o usuário do Portal do Corretor, autorizado
 * pelo administrador de um dos dois. Um para um nos dois sentidos. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vinculos_portal', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // Id do usuário no Portal: é o que identifica a pessoa. Usuário e
            // nome são só para o administrador reconhecer o vínculo.
            $table->unsignedBigInteger('portal_user_id')->unique();
            $table->string('portal_usuario', 100);
            $table->string('portal_nome', 255);
            // Autorização de uso único para o primeiro navegador da conta
            // (null = não concedida, usada ou cancelada).
            $table->timestamp('primeiro_navegador_ate')->nullable();
            $table->foreignId('vinculado_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vinculos_portal');
    }
};
