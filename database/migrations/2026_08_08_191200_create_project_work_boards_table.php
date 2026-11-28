<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Esse projeto puxa tarefas dessa lista do ClickUp" — um projeto
     * pode ter mais de uma (sprint atual + backlog geral, por exemplo),
     * por isso é uma tabela própria e não uma coluna em `projects`.
     */
    public function up(): void
    {
        Schema::create('project_work_boards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->string('external_list_id');
            $table->string('name')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'integration_id', 'external_list_id'], 'work_boards_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_work_boards');
    }
};
