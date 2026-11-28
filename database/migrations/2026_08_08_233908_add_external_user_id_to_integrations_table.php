<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Quem sou eu" na origem — buscado uma vez ao conectar (dobra como
     * validação do token: se falhar aqui, o token já tava errado, você
     * sabe na hora em vez de só descobrir no primeiro sync). Usado pra
     * filtrar "só minhas tarefas" sem bater na API a cada clique.
     */
    public function up(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->string('external_user_id')->nullable()->after('credentials');
        });
    }

    public function down(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->dropColumn('external_user_id');
        });
    }
};
