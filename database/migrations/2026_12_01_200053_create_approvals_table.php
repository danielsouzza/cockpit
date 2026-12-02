<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pedido de um agente que espera o usuário (permissão, pergunta,
        // plano) — o hook bloqueia até a resposta pelo modal do Cockpit.
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20); // permission | question | plan
            $table->string('tool_name', 120);
            $table->json('payload'); // tool_input + sugestões/perguntas/plano
            $table->string('status', 20)->default('pending'); // pending | answered | expired | cancelled
            $table->json('hook_output')->nullable(); // o que o hook imprime pro Claude
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
    }
};
