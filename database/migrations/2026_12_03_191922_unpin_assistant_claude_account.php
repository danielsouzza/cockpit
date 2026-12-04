<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A conta do assistente agora é calculada (ClaudeAccounts::forAssistant):
     * a fixada por uma troca automática antiga prendia ele numa conta.
     */
    public function up(): void
    {
        DB::table('projects')->where('kind', 'assistant')->update(['claude_account_id' => null]);
    }

    public function down(): void
    {
        // Nada a desfazer: a conta fixa do assistente não volta.
    }
};
