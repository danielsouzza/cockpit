<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tarefas sincronizadas de UM board (project_work_boards) — o
     * projeto vem daí, não de uma coluna direta aqui (a lista já sabe
     * de qual projeto é). title/description/external_status sempre vêm
     * do sync; status local (iniciado/não) é derivado de ter ou não um
     * agent_session — não guardado aqui.
     */
    public function up(): void
    {
        Schema::create('work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_work_board_id')->constrained()->cascadeOnDelete();
            $table->string('external_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('external_status')->nullable();
            $table->boolean('started')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['project_work_board_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_items');
    }
};
