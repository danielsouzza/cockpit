<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fase 4 — camada plugável de integrações de quadro de tarefas.
     * Só a CREDENCIAL vive aqui (uma conexão ClickUp = um token) — qual
     * lista alimenta qual projeto é outra coisa (project_work_boards),
     * porque um workspace tem várias listas (sprint, geral, etc.) e cada
     * projeto escolhe a(s) sua(s), não a integração inteira.
     */
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->string('driver');
            $table->string('name');
            $table->text('credentials');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integrations');
    }
};
