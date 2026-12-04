<?php

use App\Domain\Agents\EditorDelegation;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Opção em Configurações: os projetos planejam no modelo da conta e passam
// a aplicar as edições a um subagente "editor" em Sonnet. Vai no spawn, o
// runner monta (chat: opções do SDK; terminal: --agents). O assistente não
// recebe, e nada é gravado nos arquivos do projeto.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    Http::fake(fn (Request $request) => Http::response(['status' => 'spawned', 'ok' => true]));
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->assistant = Project::create(['name' => 'Assistente', 'slug' => 'assistente', 'path' => '/tmp/assistant-'.uniqid(), 'kind' => Project::KIND_ASSISTANT]);
    $this->spawn = function (Project $project): array {
        $session = $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
        app(DispatchSessionService::class)->ensureSpawned($session);

        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), "/sessions/{$session->id}/spawn"))
            ->map(fn (Request $r) => $r->data())->last();
    };
});

it('desligada por padrão: sem payload e o spawn de projeto vai sem delegação', function () {
    expect(EditorDelegation::enabled())->toBeFalse()
        ->and(EditorDelegation::payload())->toBeNull()
        ->and(($this->spawn)($this->project)['delegation'])->toBeNull();
});

it('ligada: o payload tem o subagente editor no modelo da config e a instrução pro agente principal', function () {
    EditorDelegation::set(true);

    $payload = EditorDelegation::payload();

    expect(EditorDelegation::enabled())->toBeTrue()
        ->and($payload['name'])->toBe('editor')
        ->and($payload['model'])->toBe('sonnet')
        ->and($payload['description'])->toContain('edições')
        ->and($payload['prompt'])->toContain('exatamente')
        ->and($payload['instructions'])->toContain('editor')->toContain('plano completo');

    config(['cockpit.delegation.model' => 'haiku']);
    expect(EditorDelegation::payload()['model'])->toBe('haiku');
});

it('ligada: o spawn de projeto leva a delegação, o do assistente não', function () {
    EditorDelegation::set(true);

    expect(($this->spawn)($this->project)['delegation'])->toMatchArray(['name' => 'editor', 'model' => 'sonnet'])
        ->and(($this->spawn)($this->assistant)['delegation'])->toBeNull();
});

it('desligar volta ao spawn sem delegação', function () {
    EditorDelegation::set(true);
    EditorDelegation::set(false);

    expect(($this->spawn)($this->project)['delegation'])->toBeNull();
});

it('Configurações liga e desliga, e só mexe no que veio', function () {
    $this->put(route('settings.projects.update'), ['editor_delegation' => true])->assertRedirect();
    expect(EditorDelegation::enabled())->toBeTrue();

    $this->put(route('settings.projects.update'), [])->assertRedirect();
    expect(EditorDelegation::enabled())->toBeTrue();

    $this->put(route('settings.projects.update'), ['editor_delegation' => false])->assertRedirect();
    expect(EditorDelegation::enabled())->toBeFalse();
});

it('Configurações recusa valor que não é booleano', function () {
    $this->put(route('settings.projects.update'), ['editor_delegation' => 'talvez'])->assertSessionHasErrors('editor_delegation');

    expect(Setting::get(EditorDelegation::SETTING))->toBeNull();
});

it('a tela recebe a opção', function () {
    EditorDelegation::set(true);

    // Resposta Inertia (JSON): não depende do build do Vite.
    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->get(route('settings.index'))->assertOk()->assertJsonPath('props.projects.editor_delegation', true);
});
