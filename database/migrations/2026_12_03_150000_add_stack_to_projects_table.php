<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // Stack que o Cockpit configurou (ex.: `android`). Decide
            // ferramentas do Claude e o modo do preview sem reler arquivos
            // a cada request. null = não configurado pelo Cockpit (detecção
            // por arquivo, como antes) — ver App\Domain\Projects\Stacks.
            $table->string('stack')->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('stack');
        });
    }
};
