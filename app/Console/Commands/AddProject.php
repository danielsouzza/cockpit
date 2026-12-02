<?php

namespace App\Console\Commands;

use App\Domain\Projects\Provisioning\LocalFiles;
use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('projects:add {path : pasta que já existe, dentro da pasta de projetos} {--name= : nome do espaço (padrão: nome da pasta)}')]
#[Description('Cadastra uma pasta existente como espaço — o mesmo que o Novo espaço faz depois de clonar, sem clonar nada.')]
class AddProject extends Command
{
    public function handle(ProjectOnboardingService $onboarding): int
    {
        $path = realpath((string) $this->argument('path'));
        $root = realpath((string) config('cockpit.projects_dir'));

        if ($path === false || ! is_dir($path)) {
            $this->error("Pasta não encontrada: {$this->argument('path')}");

            return self::FAILURE;
        }

        // Os containers só enxergam a pasta de projetos (mesmo caminho do host).
        if ($root === false || ! str_starts_with($path, $root.'/')) {
            $this->error("A pasta precisa estar dentro de {$root} (COCKPIT_PROJECTS_DIR).");

            return self::FAILURE;
        }

        if (Project::where('path', $path)->exists()) {
            $this->error("{$path} já é um espaço do Cockpit.");

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: basename($path)));
        $base = Str::slug($name) ?: 'espaco';
        $slug = $base;
        for ($i = 2; Project::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        $project = $onboarding->register($name, $slug, $path);

        // Arquivo de hooks fora do git (repo dos outros: .git/info/exclude).
        // Sem .git, nada a esconder — não cria .gitignore na pasta de ninguém.
        if (is_dir("{$path}/.git")) {
            LocalFiles::exclude($path, ['.claude/settings.json']);
        }

        $this->info("Espaço #{$project->id} \"{$name}\" ({$slug}) → {$path}");

        return self::SUCCESS;
    }
}
