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
            // Only set for worktree instances — the port allocated to
            // them out of the 5180-5199 range (see WorktreeInstanceService).
            // Persisted so restarting Cockpit doesn't lose track and
            // hand out a port that's already in someone's compose file.
            $table->unsignedSmallInteger('vite_port')->nullable()->after('is_worktree');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('vite_port');
        });
    }
};
