<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tamanho da conversa na última resposta (tokens que o modelo releu):
     * cada turno custa isso, então o Cockpit mostra e avisa quando cresce.
     */
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->unsignedInteger('context_tokens')->nullable()->after('last_message');
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn('context_tokens');
        });
    }
};
