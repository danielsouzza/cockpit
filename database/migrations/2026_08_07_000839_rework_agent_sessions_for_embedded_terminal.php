<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Fase 2 pivot: custom chat UI (Agent SDK, message-by-message) ->
     * real embedded terminal (xterm.js + node-pty spawning the actual
     * `claude` CLI). session_messages was the structured chat history —
     * gone, the terminal's own output log is the history now. model/
     * slash_commands were chat-UI affordances built on top of the SDK
     * stream — gone too, both work natively by typing into the real
     * terminal (`/model`, `/`). permission_mode survives as an
     * *initial* flag at spawn time (the CLI's own Shift+Tab handles
     * switching after that).
     */
    public function up(): void
    {
        Schema::dropIfExists('session_messages');

        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn(['model', 'slash_commands']);
            $table->string('transcript_path')->nullable()->after('permission_mode');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn('transcript_path');
            $table->string('model')->nullable()->after('claude_session_id');
            $table->json('slash_commands')->nullable()->after('permission_mode');
        });

        Schema::create('session_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_session_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->longText('content')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }
};
