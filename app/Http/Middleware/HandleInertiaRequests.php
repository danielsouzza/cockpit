<?php

namespace App\Http\Middleware;

use App\Domain\Agents\ContextCompaction;
use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantModel;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\MergePermission;
use App\Domain\Assistant\ProjectNotices;
use App\Domain\Assistant\VoiceSettings;
use App\Domain\Projects\Presenters\SpaceTree;
use App\Models\ClaudeAccount;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Sidebar "Espaços" (árvore + status de cada agente). Closure:
            // só roda quando a página é renderizada, e `only: [...]` em
            // reloads parciais pula.
            'spaces' => fn () => app(SpaceTree::class)->all(),
            'assistant' => fn () => ['name' => AssistantWorkspace::name(), 'voice' => app(VoiceSettings::class)->current(), 'answer_approvals' => ApprovalRelay::enabled(), 'model' => AssistantModel::current(), 'allow_merge' => MergePermission::enabled(), 'project_notices' => ProjectNotices::enabled(), 'auto_compaction' => ContextCompaction::enabled()],
            // Contas do Claude na barra do topo: só o banco (login de cada
            // uma é consulta ao agent-runner — o painel busca ao abrir).
            'claudeAccountsNav' => fn () => $this->claudeAccounts(),
            // Toda página conecta no agent-runner (/ws/cockpit): o Claude de
            // um projeto pode pedir pra abrir o preview dele (preview_*).
            'agentRunner' => ['ws' => config('cockpit.agent_runner_ws_url'), 'token' => config('cockpit.hook_token')],
        ];
    }

    /** @return array<int, array{id: int, name: string, is_primary: bool, limited_until: ?string}> principal primeiro */
    private function claudeAccounts(): array
    {
        ClaudeAccount::primary(); // garante a conta default no primeiro uso

        return ClaudeAccount::query()->orderByDesc('is_primary')->orderBy('name')->get()
            ->map(fn (ClaudeAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'is_primary' => $a->is_primary,
                'limited_until' => $a->isLimited() ? $a->limited_until->toIso8601String() : null,
            ])->all();
    }
}
