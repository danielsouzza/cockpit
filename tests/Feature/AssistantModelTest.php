<?php

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantModel;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Modelo do assistente (Configurações): vai em todo spawn dele e, com ele
// aberto, troca na hora (chat) ou reabre (terminal ocioso).
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->live = [];
    $this->runnerModel = 200; // resposta do POST /sessions/:id/model (409 = terminal)
    // O que o Claude Code oferece pra conta (init.models do chat), como veio da sessão de verdade.
    $this->cliModels = [
        ['value' => 'default', 'resolvedModel' => 'claude-opus-5-5', 'displayName' => 'Default (recommended)', 'description' => 'Opus 5.5 · Best for everyday, complex tasks'],
        ['value' => 'opus', 'resolvedModel' => 'claude-opus-5-5', 'displayName' => 'Opus 5.5', 'description' => 'For complex work and everyday tasks'],
        ['value' => 'sonnet', 'resolvedModel' => 'claude-sonnet-5-5', 'displayName' => 'Sonnet 5.5', 'description' => 'Most efficient for simpler tasks'],
        ['value' => 'fable', 'resolvedModel' => 'claude-fable-5-2', 'displayName' => 'Fable 5.2', 'description' => 'For your toughest challenges'],
        ['value' => 'haiku', 'resolvedModel' => 'claude-haiku-5-5', 'displayName' => 'Haiku 5.5', 'description' => 'Fastest for quick answers'],
        // Versões antigas fixas (o valor é a própria versão): fora, a escolha é por família.
        ['value' => 'claude-sonnet-4-6', 'resolvedModel' => 'claude-sonnet-4-6', 'displayName' => 'Sonnet 4.6', 'description' => ''],
        ['value' => 'claude-opus-4-8', 'resolvedModel' => 'claude-opus-4-8', 'displayName' => 'Opus 4.8', 'description' => ''],
    ];
    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_ends_with($request->url(), '/models') => $this->cliModels === null ? Http::response(['message' => 'sem chat'], 404) : Http::response(['models' => $this->cliModels]),
        str_ends_with($request->url(), '/model') => Http::response($this->runnerModel === 200 ? ['ok' => true] : ['message' => 'terminal'], $this->runnerModel),
        str_contains($request->url(), '/accounts/') => Http::response(['logged_in' => true]),
        default => Http::response(['status' => 'spawned', 'ok' => true]),
    });
    $this->assistant = Project::create(['name' => 'Assistente', 'slug' => 'assistente', 'path' => '/tmp/assistant-'.uniqid(), 'kind' => Project::KIND_ASSISTANT]);
    $this->session = $this->assistant->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_session_id' => 'a1']);
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
});

function saveModel(?string $model)
{
    return test()->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'model' => $model]);
}

function spawnBodies(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))->map(fn (Request $r) => $r->data())->values()->all();
}

it('padrão da conta até escolher; Configurações grava e a tela recebe', function () {
    expect(AssistantModel::current())->toBeNull();

    saveModel('sonnet')->assertSessionHasNoErrors();
    expect(AssistantModel::current())->toBe('sonnet');
    $this->get(route('settings.index'))->assertInertia(fn ($page) => $page->where('assistant.model', 'sonnet'));

    saveModel(null)->assertSessionHasNoErrors();
    expect(AssistantModel::current())->toBeNull();
});

it('só os modelos da lista', function () {
    saveModel('gpt-5')->assertSessionHasErrors('model');
    expect(AssistantModel::current())->toBeNull();
});

it('salvar sem o campo não mexe no modelo', function () {
    AssistantModel::set('opus');

    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name()])->assertSessionHasNoErrors();

    expect(AssistantModel::current())->toBe('opus');
});

it('valor antigo fora da lista (modelo que saiu) vira o padrão da conta', function () {
    Setting::put(AssistantModel::SETTING, 'claude-2');

    app(DispatchSessionService::class)->ensureSpawned($this->session);

    expect(AssistantModel::current())->toBeNull()->and(spawnBodies()[0]['model'])->toBeNull();
});

it('todo spawn do assistente leva o modelo; o de projeto não', function () {
    AssistantModel::set('sonnet');
    $projectSession = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    app(DispatchSessionService::class)->ensureSpawned($this->session);
    app(DispatchSessionService::class)->ensureSpawned($projectSession);

    expect(spawnBodies()[0]['model'])->toBe('sonnet')
        ->and(spawnBodies()[1]['model'])->toBeNull();
});

it('assistente aberto no chat: troca na hora, sem reabrir', function () {
    $this->live = [(string) $this->session->id];

    saveModel('sonnet');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/model") && $r['model'] === 'sonnet');
    expect(spawnBodies())->toBe([]);
});

it('voltar pro padrão manda modelo vazio', function () {
    AssistantModel::set('opus');
    $this->live = [(string) $this->session->id];

    saveModel(null);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/model') && $r['model'] === null);
});

it('mesmo modelo: não fala com o runner', function () {
    AssistantModel::set('sonnet');
    $this->live = [(string) $this->session->id];

    saveModel('sonnet');

    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/model'));
});

it('terminal ocioso: reabre com o modelo novo', function () {
    $this->live = [(string) $this->session->id];
    $this->runnerModel = 409;

    saveModel('sonnet');

    expect(spawnBodies()[0])->toMatchArray(['model' => 'sonnet', 'restart' => true, 'initial_prompt' => null]);
});

it('terminal respondendo: reabre quando o turno termina', function () {
    $this->session->update(['status' => AgentSession::STATUS_RUNNING]);
    $this->live = [(string) $this->session->id];
    $this->runnerModel = 409;

    saveModel('sonnet');
    expect(spawnBodies())->toBe([])->and($this->session->fresh()->restart_pending)->toBeTrue();

    $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'awaiting_review'])->assertCreated();

    expect(spawnBodies()[0])->toMatchArray(['model' => 'sonnet', 'restart' => true]);
});

it('assistente fechado: só grava, vale quando abrir', function () {
    saveModel('sonnet');

    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/model') || str_ends_with($r->url(), '/spawn'));
});

describe('lista de modelos vinda do Claude Code', function () {
    it('com o assistente aberto: a lista dele, com a versão de hoje, e fica guardada', function () {
        $this->live = [(string) $this->session->id];

        $options = app(AssistantModel::class)->options();

        expect($options)->toBe([
            ['value' => null, 'label' => 'Padrão da conta (hoje Opus 5.5)', 'resolved' => 'claude-opus-5-5'],
            ['value' => 'opus', 'label' => 'Opus 5.5', 'resolved' => 'claude-opus-5-5'],
            ['value' => 'sonnet', 'label' => 'Sonnet 5.5', 'resolved' => 'claude-sonnet-5-5'],
            ['value' => 'fable', 'label' => 'Fable 5.2', 'resolved' => 'claude-fable-5-2'],
            ['value' => 'haiku', 'label' => 'Haiku 5.5', 'resolved' => 'claude-haiku-5-5'],
        ]);

        // runner fora depois: a guardada
        $this->live = [];
        expect(app(AssistantModel::class)->options())->toBe($options);
    });

    it('sessão aberta sem lista ainda (antes de carregar): a guardada', function () {
        $this->live = [(string) $this->session->id];
        app(AssistantModel::class)->options();
        $this->cliModels = null;

        expect(array_column(app(AssistantModel::class)->options(), 'value'))->toBe([null, 'opus', 'sonnet', 'fable', 'haiku']);
    });

    it('nunca houve lista: os apelidos de sempre, sem versão', function () {
        expect(app(AssistantModel::class)->options())->toBe([
            ['value' => null, 'label' => 'Padrão da conta', 'resolved' => null],
            ['value' => 'sonnet', 'label' => 'Sonnet', 'resolved' => null],
            ['value' => 'opus', 'label' => 'Opus', 'resolved' => null],
            ['value' => 'haiku', 'label' => 'Haiku', 'resolved' => null],
        ]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/models'));
    });

    it('versão antiga fixa não entra na lista nem pode ser salva', function () {
        $this->live = [(string) $this->session->id];
        app(AssistantModel::class)->options();
        $this->live = [];

        saveModel('claude-sonnet-4-6')->assertSessionHasErrors('model');
        expect(AssistantModel::current())->toBeNull();
    });

    it('família nova que o Claude Code oferece (Fable) pode ser escolhida', function () {
        $this->live = [(string) $this->session->id];
        app(AssistantModel::class)->options();
        $this->live = [];

        saveModel('fable')->assertSessionHasNoErrors();

        expect(AssistantModel::current())->toBe('fable');
    });

    it('família que sumiu da lista: volta pro padrão da conta, e o spawn sai sem modelo', function () {
        AssistantModel::set('sonnet');
        $this->live = [(string) $this->session->id];
        $this->cliModels = array_values(array_filter($this->cliModels, fn ($m) => $m['value'] !== 'sonnet'));
        app(AssistantModel::class)->options();

        expect(AssistantModel::current())->toBeNull();

        $this->live = [];
        app(DispatchSessionService::class)->ensureSpawned($this->session);
        expect(spawnBodies()[0]['model'])->toBeNull();
    });

    it('lista com item torto é ignorada no que estiver torto', function () {
        $this->live = [(string) $this->session->id];
        $this->cliModels = [['value' => 'sonnet', 'displayName' => 'Sonnet 5.5'], ['displayName' => 'sem value'], ['value' => '', 'displayName' => 'vazio'], 'lixo'];

        expect(app(AssistantModel::class)->options())->toBe([
            ['value' => null, 'label' => 'Padrão da conta', 'resolved' => null],
            ['value' => 'sonnet', 'label' => 'Sonnet 5.5', 'resolved' => null],
        ]);
    });

    it('resposta só com itens tortos não apaga a lista boa; lista vazia guardada cai nos apelidos', function () {
        $this->live = [(string) $this->session->id];
        $good = app(AssistantModel::class)->options();
        $this->cliModels = ['lixo', ['displayName' => 'sem value']];

        expect(app(AssistantModel::class)->options())->toBe($good);

        Setting::put(AssistantModel::LIST_SETTING, []);
        $this->live = [];
        expect(array_column(app(AssistantModel::class)->options(), 'value'))->toBe([null, 'sonnet', 'opus', 'haiku']);
    });

    it('padrão da conta sem a versão na descrição: só "Padrão da conta"; item sem nome usa o valor', function () {
        $this->live = [(string) $this->session->id];
        $this->cliModels = [['value' => 'default', 'resolvedModel' => 'claude-opus-5-5', 'description' => ''], ['value' => 'sonnet']];

        expect(app(AssistantModel::class)->options())->toBe([
            ['value' => null, 'label' => 'Padrão da conta', 'resolved' => 'claude-opus-5-5'],
            ['value' => 'sonnet', 'label' => 'sonnet', 'resolved' => null],
        ]);
    });

    it('valor salvo que não é texto vira o padrão da conta', function () {
        Setting::put(AssistantModel::SETTING, ['sonnet']);

        expect(AssistantModel::current())->toBeNull();
    });

    it('a tela de Configurações recebe a lista', function () {
        $this->get(route('settings.index'))->assertInertia(fn ($page) => $page->where('assistantModels.1.value', 'sonnet'));
    });
});
