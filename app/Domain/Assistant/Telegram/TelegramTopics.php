<?php

namespace App\Domain\Assistant\Telegram;

use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TelegramTopics
{
    public function __construct(private readonly TelegramSettings $settings) {}

    // O mesmo número de tópico pode existir em chats ou bots diferentes.
    public function key(): string
    {
        return 'telegram.topics.'.($this->settings->bot()['id'] ?? 0).'.'.($this->settings->chat()['id'] ?? 0);
    }

    private function state(): array
    {
        return Setting::get($this->key(), ['enabled' => false, 'auto' => false, 'selected' => [], 'map' => [], 'error' => null]);
    }

    /** A seleção e a sincronização usam os mesmos IDs de pasta e títulos. */
    private function groups(): array
    {
        $folders = Project::userProjects()->orderBy('name')->get(['id', 'name', 'branch', 'parent_project_id']);
        $children = $folders->groupBy('parent_project_id');
        $groups = [];
        foreach ($folders->whereNull('parent_project_id') as $root) {
            $fronts = [[
                'id' => $root->id, 'label' => 'Principal', 'branch' => $root->branch, 'title' => $root->name,
            ]];
            foreach ($children->get($root->id, []) as $front) {
                // WorktreeInstanceService grava “Projeto — Frente”.
                $label = Str::afterLast($front->name, ' — ');
                $fronts[] = [
                    'id' => $front->id, 'label' => $label, 'branch' => $front->branch,
                    'title' => "{$root->name} › {$label}",
                ];
            }
            $groups[] = ['id' => $root->id, 'name' => $root->name, 'fronts' => $fronts];
        }

        return $groups;
    }

    public function status(): array
    {
        $state = $this->state();
        $state['projects'] = $this->groups();
        $state['linked'] = array_keys($state['map']);
        unset($state['map'], $state['known']);

        return $state;
    }

    public function configure(array $options): bool
    {
        $key = $this->key();

        return (bool) Cache::lock($key, 60)->get(function () use ($key, $options) {
            $state = $this->state();
            $state['known'] = Project::userProjects()->pluck('id')->all();
            $options['selected'] = array_values(array_intersect($state['known'], $options['selected']));
            $state['error'] = null;
            $state['setup'] = $options['enabled'];
            Setting::put($key, array_replace($state, $options));

            return true;
        });
    }

    // Uma operação por volta para não bloquear a leitura de mensagens em lotes grandes.
    public function sync(TelegramApi $api): bool
    {
        if (! $this->settings->paired() || ! $this->state()['enabled']) {
            return false;
        }
        $key = $this->key();

        return (bool) Cache::lock($key, 60)->get(function () use ($key, $api) {
            $state = $this->state();
            if (! $state['enabled']) {
                return false;
            }
            $changed = false;
            $projects = collect($this->groups())->pluck('fronts')->collapse()->pluck('title', 'id')->all();
            $ids = array_keys($projects);
            $selected = $state['selected'];
            if ($state['auto']) {
                $selected = array_merge($selected, array_diff($ids, $state['known']));
            }
            $state['known'] = $ids;
            $state['selected'] = array_values(array_intersect($ids, $selected));
            $chat = $this->settings->chat()['id'];
            try {
                if ($state['setup'] || empty($state['bot_only'])) {
                    $api->enableTopics();
                    $state['setup'] = false;
                    $state['bot_only'] = true;
                }
                foreach ($state['selected'] as $id) {
                    $name = mb_substr($projects[$id], 0, 128);
                    $topic = $state['map'][$id] ?? null;
                    if ($topic && $topic['name'] === $name) {
                        continue;
                    }
                    $thread = $topic['thread'] ?? $api->createTopic($chat, $name);
                    if ($topic) {
                        $api->renameTopic($chat, $thread, $name);
                    }
                    $state['map'][$id] = compact('name', 'thread');
                    $changed = true;
                    break;
                }
                $state['error'] = null;
            } catch (TelegramException $e) {
                $state['error'] = 'Falha ao sincronizar tópicos ('.$e->getCode().'). Verifique o modo de tópicos do bot.';
            }
            if ($state !== Setting::get($key)) {
                Setting::put($key, $state);
            }

            return $changed;
        });
    }

    public function thread(int $project): ?int
    {
        $state = $this->state();

        return $state['enabled'] && in_array($project, $state['selected'], true) ? ($state['map'][$project]['thread'] ?? null) : null;
    }

    public function project(int $thread): ?Project
    {
        $state = $this->state();
        if ($state['enabled']) {
            foreach ($state['selected'] as $id) {
                if (($state['map'][$id]['thread'] ?? null) === $thread) {
                    return Project::userProjects()->find($id);
                }
            }
        }

        return null;
    }
}
