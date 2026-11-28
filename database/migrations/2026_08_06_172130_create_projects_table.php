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
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable(); // prep for future multi-tenant use (see docs/architecture.md)
            $table->foreignId('parent_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('path'); // absolute path to the project folder on disk
            $table->string('branch')->nullable(); // git branch, set when this row is a worktree instance
            $table->boolean('is_worktree')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
