<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quadros da tela Workspace: um terminal do Claude por pasta, num
     * retângulo de células (x, y, width, height) da matriz 12 × 4.
     * x/y null = o front recalcula o encaixe.
     */
    public function up(): void
    {
        Schema::create('workspace_panes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->unsignedTinyInteger('x')->nullable();
            $table->unsignedTinyInteger('y')->nullable();
            $table->unsignedTinyInteger('width')->default(6);
            $table->unsignedTinyInteger('height')->default(2);
            $table->boolean('pinned')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_panes');
    }
};
