<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * limited_at: parada por limite sem conta livre (AccountFailover
     * retoma quando uma libera). restart_pending: reabrir quando o turno
     * acabar (conta principal ou modelo trocados no meio de uma resposta).
     */
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->timestamp('limited_at')->nullable()->after('claude_account_id');
            $table->boolean('restart_pending')->default(false)->after('limited_at');
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn(['limited_at', 'restart_pending']);
        });
    }
};
