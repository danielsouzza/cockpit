<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desde quando o usuário conversa direto com o chat do projeto (o último
     * prompt foi dele, não do assistente). null = não está. Ver
     * App\Domain\Assistant\DirectConversation.
     */
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->timestamp('direct_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn('direct_at');
        });
    }
};
