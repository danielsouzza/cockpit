<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Serviços compartilhados (banco, cache, mail, ferramentas): um
     * container cada na rede da infra, usados por vários projetos.
     */
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('type'); // chave do ServiceCatalog
            $table->string('name')->unique();
            $table->string('version');
            $table->string('container')->unique();
            $table->unsignedInteger('host_port')->nullable();
            $table->text('credentials')->nullable(); // encrypted:array
            $table->boolean('managed')->default(true); // false = adotado (Cockpit não recria)
            $table->timestamps();
        });

        // Bancos dentro de um serviço de banco — um banco serve a vários projetos.
        Schema::create('service_databases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('username');
            $table->text('password')->nullable(); // encrypted; null = desconhecida (adotado)
            $table->timestamps();
            $table->unique(['service_id', 'name']);
        });

        Schema::create('project_service', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_database_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_service');
        Schema::dropIfExists('service_databases');
        Schema::dropIfExists('services');
    }
};
