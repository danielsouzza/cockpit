<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Candidates found by `projects:discover` — a running, Traefik-fronted
     * container not yet a Cockpit project. Deliberately NOT the `projects`
     * table: these are unconfirmed, most fields (branch, sessions, status)
     * don't apply yet, and mixing "maybe" rows into the real list would
     * force every other query to filter them back out. A row here either
     * gets promoted to a real `projects` row (onboarded, then deleted) or
     * dismissed (kept, marked, so it stops re-notifying every minute).
     */
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('discovered_projects');
    }
};
