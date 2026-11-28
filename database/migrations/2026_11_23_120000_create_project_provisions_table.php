<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Novo projeto" (template ou clone do GitHub) roda num job de
     * minutos — esta linha é o estado + log que a tela acompanha.
     */
    public function up(): void
    {
        Schema::create('project_provisions', function (Blueprint $table) {
            $table->id();
            $table->string('source'); // template | github
            $table->string('template')->nullable();
            $table->string('repository')->nullable(); // owner/repo ou URL
            $table->string('branch')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->string('path');
            $table->json('options')->nullable();
            $table->string('status')->default('pending'); // pending | running | succeeded | failed
            $table->string('step')->nullable();
            $table->longText('log')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_provisions');
    }
};
