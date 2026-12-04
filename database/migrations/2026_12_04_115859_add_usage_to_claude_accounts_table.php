<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uso das janelas de 5h e semanal de cada conta, como o Claude Code manda
 * no rate_limit_event (o painel de uso da extensão do VSCode).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table) {
            $table->json('usage')->nullable()->after('limit_message');
            $table->timestamp('usage_at')->nullable()->after('usage');
        });
    }

    public function down(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table) {
            $table->dropColumn(['usage', 'usage_at']);
        });
    }
};
