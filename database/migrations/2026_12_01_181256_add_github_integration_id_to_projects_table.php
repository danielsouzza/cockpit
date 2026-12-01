<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // Conta do GitHub do projeto (uma integração driver=github).
            // null = segue a padrão, a mais antiga.
            $table->foreignId('github_integration_id')->nullable()->constrained('integrations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropConstrainedForeignId('github_integration_id'));
    }
};
