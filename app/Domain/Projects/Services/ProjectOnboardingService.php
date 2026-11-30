<?php

namespace App\Domain\Projects\Services;

use App\Events\ProjectDiscovered;
use App\Models\Project;
use RuntimeException;
use stdClass;

/**
 * Registers projects in Cockpit and writes its status hooks into
 * .claude/settings.json — the one deliberate exception to "Cockpit
 * never writes to a project", same carve-out used for worktree
 * instances.
 */
class ProjectOnboardingService
{
    /**
     * Registers a folder Cockpit itself just created (template / clone —
     * see ProjectProvisioner) as a project.
     */
    public function register(string $name, string $slug, string $path, ?int $vitePort = null): Project
    {
        $this->installHooks($path);

        $project = Project::create([
            'name' => $name,
            'slug' => $slug,
            'path' => $path,
            'vite_port' => $vitePort,
        ]);

        ProjectDiscovered::broadcastFor($project);

        return $project;
    }

    /**
     * Reverse of register(): unregisters the project from Cockpit. Never
     * touches the project's files beyond undoing installHooks() — no
     * folder, container or git state is removed. Agent sessions and
     * work boards go with the row (cascadeOnDelete).
     */
    public function offboard(Project $project): void
    {
        if ($project->is_worktree) {
            throw new RuntimeException('Isso é uma instância — use "Encerrar instância".');
        }

        if ($project->instances()->exists()) {
            throw new RuntimeException('Encerre as instâncias deste projeto antes de removê-lo.');
        }

        $this->removeHooks($project->path);

        $project->delete();
    }

    private function removeHooks(string $path): void
    {
        $settingsPath = $path.'/.claude/settings.json';

        if (! is_file($settingsPath)) {
            return;
        }

        $settings = json_decode(file_get_contents($settingsPath));

        if (! $settings instanceof stdClass || ! ($settings->hooks ?? null) instanceof stdClass) {
            return;
        }

        // Only the cockpit-hook.php commands go — an entry may also hold
        // hooks of the user's own, and those stay.
        foreach (get_object_vars($settings->hooks) as $event => $entries) {
            $kept = [];

            foreach ((array) $entries as $entry) {
                if (! is_object($entry) || ! is_array($entry->hooks ?? null)) {
                    $kept[] = $entry;

                    continue;
                }

                $entry->hooks = array_values(array_filter(
                    $entry->hooks,
                    fn ($hook) => ! self::isCockpitHook($hook),
                ));

                if ($entry->hooks !== []) {
                    $kept[] = $entry;
                }
            }

            if ($kept === []) {
                unset($settings->hooks->{$event});
            } else {
                $settings->hooks->{$event} = $kept;
            }
        }

        if (get_object_vars($settings->hooks) === []) {
            unset($settings->hooks);
        }

        self::writeSettings($settingsPath, $settings);
    }

    /**
     * Idempotente — chamado também por instância (worktree) e antes de
     * abrir o terminal: `.claude/` costuma estar no .gitignore dos
     * projetos, então um `git worktree add` nasce sem os hooks e o status
     * daquela frente nunca chegava no Cockpit.
     */
    public function installHooks(string $path): void
    {
        $claudeDir = $path.'/.claude';

        if (! is_dir($claudeDir)) {
            mkdir($claudeDir, 0755, true);
        }

        $settingsPath = $claudeDir.'/settings.json';
        $raw = is_file($settingsPath) ? trim((string) file_get_contents($settingsPath)) : '';

        // Objetos, não arrays: `"env": {}` volta como {} (array vazio
        // viraria [] e quebra o schema do Claude Code).
        $settings = $raw === '' ? new stdClass : json_decode($raw);

        if (! $settings instanceof stdClass) {
            // JSON inválido (editando à mão?) — não sobrescreve o arquivo.
            throw new RuntimeException("{$settingsPath} não é um JSON válido — hooks do Cockpit não instalados.");
        }

        $hookCommand = (object) [
            'type' => 'command',
            'command' => 'php '.config('cockpit.host_path').'/scripts/cockpit-hook.php',
        ];

        $settings->hooks ??= new stdClass;
        $changed = false;

        // Evento => matcher (null = evento sem matcher). PreToolUse em
        // toda ferramenta: alimenta a atividade ao vivo ("Editando x").
        $events = [
            'UserPromptSubmit' => null,
            'SessionEnd' => null,
            'PreToolUse' => '',
            'PostToolUse' => '',
            'Notification' => '',
            'Stop' => '',
        ];

        foreach ($events as $event => $matcher) {
            $entries = $settings->hooks->{$event} ?? [];

            if ($this->hasHook($entries)) {
                // Matcher antigo (ex.: PreToolUse só AskUserQuestion) → atual.
                foreach ($entries as $entry) {
                    if ($matcher !== null && ($entry->matcher ?? null) !== $matcher && $this->hasHook([$entry])) {
                        $entry->matcher = $matcher;
                        $changed = true;
                    }
                }

                continue;
            }

            $entries[] = $matcher !== null
                ? (object) ['matcher' => $matcher, 'hooks' => [$hookCommand]]
                : (object) ['hooks' => [$hookCommand]];
            $settings->hooks->{$event} = $entries;
            $changed = true;
        }

        // Só escreve quando falta hook — roda a cada terminal aberto.
        if ($changed) {
            self::writeSettings($settingsPath, $settings);
        }
    }

    /**
     * @param  array<int, object>  $entries
     */
    private function hasHook(array $entries): bool
    {
        foreach ($entries as $entry) {
            foreach ($entry->hooks ?? [] as $hook) {
                if (self::isCockpitHook($hook)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isCockpitHook(mixed $hook): bool
    {
        return is_object($hook) && str_contains($hook->command ?? '', 'cockpit-hook.php');
    }

    private static function writeSettings(string $path, stdClass $settings): void
    {
        file_put_contents($path, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }
}
