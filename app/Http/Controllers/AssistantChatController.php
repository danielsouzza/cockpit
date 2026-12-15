<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\AssistantModel;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class AssistantChatController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $configuration = $this->configuration();
        if ($request->boolean('models')) {
            $configuration['models'] = $this->models($configuration['agent'], $configuration['account']);
        }

        return response()->json($configuration);
    }

    public function update(Request $request, AssistantModel $claude, AssistantWorkspace $workspace): JsonResponse
    {
        $data = $request->validate([
            'agent' => ['sometimes', 'in:claude,opencode,codex'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'account' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $current = $this->configuration();
        $agent = $data['agent'] ?? $current['agent'];
        if (! in_array($agent, $current['agents'], true)) {
            throw ValidationException::withMessages(['agent' => 'Conecte o agente em Configurações.']);
        }

        $account = $data['account'] ?? $current['account'];
        if (($data['agent'] ?? null) === 'codex' && ! isset($data['account'])
            && ! in_array($account, array_column($current['accounts'], 'id'), true)) {
            $account = $current['accounts'][0]['id'] ?? null;
        }
        if ($agent === 'codex' && ! in_array($account, array_column($current['accounts'], 'id'), true)) {
            throw ValidationException::withMessages(['account' => 'Selecione uma conta Codex conectada.']);
        }

        if ($agent === 'codex' && $account !== $current['account']) {
            $workspace->ensure();
            $query = http_build_query(['directory' => $workspace->dir(), 'account' => $account]);
            if ($this->runner('/assistant/chat/codex/locked?'.$query)['locked'] ?? true) {
                throw ValidationException::withMessages(['account' => 'Encerre o turno ou a aprovação antes de trocar de conta.']);
            }
        }

        if (array_key_exists('model', $data)) {
            $model = $data['model'];
            if ($model !== null && ! in_array($model, array_column($this->models($agent, $account), 'value'), true)) {
                throw ValidationException::withMessages(['model' => 'O agente não oferece esse modelo. Consulte a lista de modelos.']);
            }

            if ($agent === 'claude') {
                $claude->change($model);
            } else {
                Setting::put($this->modelKey($agent, $account), $model);
            }
        }

        if ($agent === 'opencode' && ($current['agent'] !== 'opencode' || ! is_file($workspace->dir().'/opencode.json'))) {
            $workspace->prepareOpenCodeChat();
        }
        if ($agent === 'codex') {
            Setting::put('assistant.chat.codex_account', $account);
        }
        Setting::put('assistant.chat.agent', $agent);

        return response()->json($this->configuration());
    }

    private function configuration(): array
    {
        $openCode = $this->runner('/settings/opencode');
        $codex = $this->runner('/settings/codex');
        $accounts = ($codex['enabled'] ?? false) ? array_values(array_filter($codex['accounts'] ?? [], fn ($account) => $account['connected'] ?? false)) : [];
        $accounts = array_map(fn ($account) => ['id' => $account['id'], 'name' => $account['name']], $accounts);
        $agents = ['claude'];
        if ($openCode['configured'] ?? false) {
            $agents[] = 'opencode';
        }
        if ($accounts !== []) {
            $agents[] = 'codex';
        }

        $agent = Setting::get('assistant.chat.agent', 'claude');
        $account = Setting::get('assistant.chat.codex_account') ?? ($accounts[0]['id'] ?? null);
        $url = null;
        if ($agent !== 'claude' && in_array($agent, $agents, true)
            && ($agent !== 'codex' || in_array($account, array_column($accounts, 'id'), true))) {
            $parameters = ['token' => config('cockpit.hook_token'), 'directory' => config('cockpit.assistant.dir')];
            if ($agent === 'codex') {
                $parameters['account'] = $account;
            }
            $url = rtrim(config('cockpit.agent_runner_ws_url'), '/')."/ws/chat/v1/{$agent}?".http_build_query($parameters);
        }

        return [
            'agent' => $agent, 'agents' => $agents, 'accounts' => $accounts, 'account' => $account, 'ws_url' => $url,
            'model' => $agent === 'claude' ? AssistantModel::current() : Setting::get($this->modelKey($agent, $account)),
        ];
    }

    private function modelKey(string $agent, ?string $account): string
    {
        return "assistant.chat.model.{$agent}".($agent === 'codex' ? ".{$account}" : '');
    }

    private function models(string $agent, ?string $account): array
    {
        if ($agent === 'claude') {
            return app(AssistantModel::class)->options();
        }

        $suffix = $agent === 'codex' ? '/'.rawurlencode((string) $account) : '';

        return $this->runner("/assistant/chat/models/{$agent}{$suffix}")['models'] ?? [];
    }

    private function runner(string $path): array
    {
        return rescue(fn () => Http::withToken(config('cockpit.hook_token'))->acceptJson()
            ->timeout(str_starts_with($path, '/settings/') ? 4 : 35)->get(rtrim(config('cockpit.agent_runner_url'), '/').$path)->throw()->json(), [], false);
    }
}
