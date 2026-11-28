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
        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('session_id')->nullable()->index(); // Claude Code session_id, correlates repeated hook events
            $table->text('prompt')->nullable(); // filled when the run was dispatched from Cockpit (Fase 2)
            $table->string('status')->default('idle'); // idle | running | awaiting_review | needs_input
            $table->text('summary')->nullable();
            $table->json('files_changed')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
    }
};
