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
        Schema::rename('agent_runs', 'agent_sessions');

        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->renameColumn('session_id', 'claude_session_id');
        });

        Schema::create('session_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_session_id')->constrained()->cascadeOnDelete();
            $table->string('role'); // user | assistant
            $table->longText('content')->nullable(); // plain text, or JSON-encoded content blocks
            $table->json('metadata')->nullable(); // tool_uses / tool_results for this turn
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('session_messages');

        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->renameColumn('claude_session_id', 'session_id');
        });

        Schema::rename('agent_sessions', 'agent_runs');
    }
};
