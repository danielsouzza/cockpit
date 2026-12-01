<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cada pedido do assistente a um projeto. O projeto roda num
        // subagente e responde com `[Cockpit #id]` — é assim que se sabe
        // qual resposta é da tarefa e qual é do usuário usando o terminal.
        Schema::create('assistant_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->text('instruction');
            // O que o assistente combinou fazer com a resposta.
            $table->text('next_step')->nullable();
            $table->string('status')->default('pending'); // pending | done
            $table->mediumText('reply')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::table('agent_sessions', function (Blueprint $table) {
            // Respostas longas (documentação) passavam de 64 KB.
            $table->mediumText('last_message')->nullable()->change();
            // Substituído por assistant_tasks.
            $table->dropColumn('dispatched_by_assistant');
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->boolean('dispatched_by_assistant')->default(false)->after('last_message');
            $table->text('last_message')->nullable()->change();
        });

        Schema::dropIfExists('assistant_tasks');
    }
};
