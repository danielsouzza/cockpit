<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Modo da tarefa: null = direto (subagente em segundo plano), "plan" =
     * o projeto reabre em modo plano e o plano passa pelo modal.
     */
    public function up(): void
    {
        Schema::table('assistant_tasks', function (Blueprint $table) {
            $table->string('mode')->nullable()->after('next_step');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('assistant_tasks', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
