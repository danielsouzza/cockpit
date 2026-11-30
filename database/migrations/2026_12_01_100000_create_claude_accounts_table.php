<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contas do Claude Code. slug "default" = ~/.claude; as outras têm
        // pasta própria no agent-runner (~/.cockpit/accounts/<slug>).
        Schema::create('claude_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::table('projects', function (Blueprint $table) {
            // null = segue a conta principal.
            $table->foreignId('claude_account_id')->nullable()->constrained('claude_accounts')->nullOnDelete();
        });

        Schema::table('agent_sessions', function (Blueprint $table) {
            // Conta com que o processo `claude` vivo foi aberto.
            $table->foreignId('claude_account_id')->nullable()->constrained('claude_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', fn (Blueprint $table) => $table->dropConstrainedForeignId('claude_account_id'));
        Schema::table('projects', fn (Blueprint $table) => $table->dropConstrainedForeignId('claude_account_id'));
        Schema::dropIfExists('claude_accounts');
    }
};
