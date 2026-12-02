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
        Schema::table('projects', function (Blueprint $table) {
            // `assistant` = the voice assistant session's own folder (see
            // App\Domain\Assistant\AssistantWorkspace). Kept out of every
            // project list via Project::scopeUserProjects().
            $table->string('kind')->default('project')->after('slug');
        });

        Schema::table('agent_sessions', function (Blueprint $table) {
            // Last thing Claude said in the turn (Stop hook). Lets the
            // assistant answer "what did project X do?" without the UI.
            $table->text('last_message')->nullable()->after('summary');
            // Set when the assistant sent this project an instruction:
            // the next finished turn is reported back to it once.
            $table->boolean('dispatched_by_assistant')->default(false)->after('last_message');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('kind');
        });

        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->dropColumn(['last_message', 'dispatched_by_assistant']);
        });
    }
};
