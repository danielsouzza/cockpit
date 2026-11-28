<?php

namespace App\Domain\Projects\Services;

use App\Events\ProjectCandidateFound;
use App\Models\DiscoveredProject;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Fase 1's "descoberta automática de projetos" — Cockpit never registers
 * a project on its own; it only *notices* a running, Traefik-fronted
 * container that isn't a Cockpit project yet and surfaces it as a
 * candidate (see app/Domain/Projects/README.md). Turning a candidate
 * into a real project — writing .claude/settings.json, creating the
 * `projects` row — only happens through an explicit click, handled by
 * ProjectOnboardingService. Same "explicit action, not silent
 * auto-config" carve-out already used for worktree instances.
 */
class ProjectDiscoveryService
{
    /**
     * @return Collection<int, DiscoveredProject> newly created candidates
     *                                            — empty most runs, since this is idempotent (skips
     *                                            anything already registered or already a known candidate,
     *                                            dismissed or not).
     */
    public function discover(): Collection
    {
        $discovered = collect();

        foreach ($this->candidateContainers() as $container) {
            if (Project::query()->where('path', $container['path'])->exists()) {
                continue;
            }

            if (DiscoveredProject::query()->where('path', $container['path'])->exists()) {
                continue;
            }

            $candidate = DiscoveredProject::create([
                'name' => Str::headline($container['slug']),
                'slug' => $container['slug'],
                'path' => $container['path'],
            ]);

            ProjectCandidateFound::broadcastFor($candidate);

            $discovered->push($candidate);
        }

        return $discovered;
    }

    /**
     * @return array<int, array{slug: string, path: string}>
     */
    private function candidateContainers(): array
    {
        $ids = trim(Process::run(['docker', 'ps', '--filter', 'label=traefik.enable=true', '--format', '{{.ID}}'])->output());

        if ($ids === '') {
            return [];
        }

        // Docker sets the container's own hostname to its (short) ID by
        // default — the one reliable way to recognize "this is me" from
        // inside the container, since working_dir is a HOST path and
        // base_path() is always /var/www in ANY container (that
        // comparison silently never matched — caught by testing against
        // real containers before this was fixed).
        $ownId = trim(Process::run(['hostname'])->output());

        $containers = [];

        foreach (explode("\n", $ids) as $id) {
            if (str_starts_with($id, $ownId) || str_starts_with($ownId, $id)) {
                continue;
            }

            $data = json_decode(Process::run(['docker', 'inspect', $id])->output(), true)[0] ?? null;

            if (! $data) {
                continue;
            }

            $labels = $data['Config']['Labels'] ?? [];

            // Every service in a docker-compose project carries these —
            // narrows to the actual app container (not `node`/`database`/
            // etc. — those don't get traefik.enable in the first place,
            // this is just a sanity check) and gives the exact project
            // folder without needing to hunt through Mounts for a
            // hardcoded `/var/www` guess.
            if (($labels['com.docker.compose.service'] ?? null) !== 'app') {
                continue;
            }

            $path = $labels['com.docker.compose.project.working_dir'] ?? null;
            $slug = $this->extractSlug($labels);

            if (! $path || ! $slug) {
                continue;
            }

            $containers[] = ['slug' => $slug, 'path' => $path];
        }

        return $containers;
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function extractSlug(array $labels): ?string
    {
        foreach ($labels as $key => $value) {
            if (str_starts_with($key, 'traefik.http.routers.') && str_ends_with($key, '.rule')) {
                if (preg_match('/Host\(`([a-z0-9-]+)\.localhost`\)/', $value, $m)) {
                    return $m[1];
                }
            }
        }

        return null;
    }
}
