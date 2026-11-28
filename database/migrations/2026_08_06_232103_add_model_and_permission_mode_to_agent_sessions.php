<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            // null = SDK/CLI default (currently "sonnet"). Changeable per
            // session from the chat toolbar; applies to the next message.
            $table->string('model')->nullable()->after('claude_session_id');

            // null = ClaudeCodeRunner's own default (bypassPermissions,
            // matches Fase 2 v1 behaviour). One of: default, acceptEdits,
            // plan, bypassPermissions.
            $table->string('permission_mode')->nullable()->after('model');

            // Captured from the SDK's system/init message (built-in +
            // project/personal skills & commands) — powers the "/"
            // autocomplete in the chat input. Refreshed every turn.
            $table->json('slash_commands')->nullable()->after('permission_mode');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn(['model', 'permission_mode', 'slash_commands']);
        });
    }
};
