<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Descoberta automática de projetos removida. */
    public function up(): void
    {
        Schema::dropIfExists('discovered_projects');
    }

    public function down(): void
    {
        Schema::create('discovered_projects', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('path');
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
        });
    }
};
