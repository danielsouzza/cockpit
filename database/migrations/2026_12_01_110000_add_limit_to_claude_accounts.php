<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table) {
            // Bateu no limite de uso: livre de novo a partir daqui.
            $table->timestamp('limited_until')->nullable();
            $table->string('limit_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table) {
            $table->dropColumn(['limited_until', 'limit_message']);
        });
    }
};
