<?php

use App\Domain\Agents\Approvals;
use App\Events\ApprovalUpdated;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\Project;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    Http::fake(['*' => Http::response(['live' => []])]);
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING]);
});

function hookPost($test, array $data)
{
    return $test->withToken('secret')->postJson('/api/approvals', ['project_path' => $test->project->path, ...$data]);
}

function poll($test, int $id)
{
    return $test->withToken('secret')->getJson("/api/approvals/{$id}")->json();
}

it('sem o token do hook não cria nem consulta', function () {
    $this->postJson('/api/approvals', ['project_path' => $this->project->path, 'kind' => 'permission', 'tool_name' => 'Bash', 'payload' => []])->assertStatus(401);
});

it('pedido de permissão fica pendente, avisa a tela e libera com "permitir"', function () {
    Event::fake([ApprovalUpdated::class]);

    $id = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'npm test']]])->assertCreated()->json('id');

    expect(poll($this, $id))->toMatchArray(['status' => 'pending', 'hook_output' => null]);
    Event::assertDispatched(ApprovalUpdated::class);
    $this->get(route('approvals.index'))->assertJsonPath('approvals.0.project.name', 'Loja');

    $this->postJson(route('approvals.answer', $id), ['decision' => 'allow'])->assertOk();

    expect(poll($this, $id))->toMatchArray([
        'status' => 'answered',
        'hook_output' => ['hookSpecificOutput' => ['hookEventName' => 'PermissionRequest', 'decision' => ['behavior' => 'allow']]],
    ]);
});

it('o aviso pra tela já chega pendente: o modal abre ao vivo, sem recarregar', function () {
    Event::fake([ApprovalUpdated::class]);

    $id = hookPost($this, ['kind' => 'plan', 'tool_name' => 'ExitPlanMode', 'payload' => ['tool_input' => ['plan' => '# Plano']]])->assertCreated()->json('id');

    Event::assertDispatched(ApprovalUpdated::class, fn (ApprovalUpdated $e) => $e->broadcastWith()['approval']['id'] === $id
        && $e->broadcastWith()['approval']['status'] === 'pending');
});

it('"permitir sempre" devolve a sugestão do Claude; negar leva a mensagem', function () {
    $suggestion = ['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'npm test']], 'behavior' => 'allow', 'destination' => 'localSettings'];
    $always = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'npm test'], 'permission_suggestions' => [$suggestion]]])->json('id');
    $deny = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'rm -rf /']]])->json('id');

    $this->postJson(route('approvals.answer', $always), ['decision' => 'allow', 'suggestion' => 0])->assertOk();
    $this->postJson(route('approvals.answer', $deny), ['decision' => 'deny', 'message' => 'não apague nada'])->assertOk();

    expect(poll($this, $always)['hook_output']['hookSpecificOutput']['decision'])->toBe(['behavior' => 'allow', 'updatedPermissions' => [$suggestion]])
        ->and(poll($this, $deny)['hook_output']['hookSpecificOutput']['decision'])->toBe(['behavior' => 'deny', 'message' => 'não apague nada']);
});

it('pergunta (AskUserQuestion) volta com as respostas no formato do Claude', function () {
    $questions = [
        ['question' => 'Qual banco?', 'header' => 'Banco', 'multiSelect' => false, 'options' => [['label' => 'MySQL'], ['label' => 'Postgres']]],
        ['question' => 'Quais extras?', 'header' => 'Extras', 'multiSelect' => true, 'options' => [['label' => 'Redis'], ['label' => 'Mail']]],
    ];
    $id = hookPost($this, ['kind' => 'question', 'tool_name' => 'AskUserQuestion', 'payload' => ['tool_input' => ['questions' => $questions]]])->json('id');

    $this->postJson(route('approvals.answer', $id), ['answers' => ['Qual banco?' => 'Postgres', 'Quais extras?' => ['Redis', 'Mail']]])->assertOk();

    expect(poll($this, $id)['hook_output']['hookSpecificOutput'])->toBe([
        'hookEventName' => 'PreToolUse',
        'permissionDecision' => 'allow',
        'updatedInput' => ['questions' => $questions, 'answers' => ['Qual banco?' => 'Postgres', 'Quais extras?' => 'Redis, Mail']],
    ]);
});

it('"responder no terminal" solta o hook sem decisão', function () {
    $id = hookPost($this, ['kind' => 'question', 'tool_name' => 'AskUserQuestion', 'payload' => ['tool_input' => ['questions' => []]]])->json('id');

    $this->postJson(route('approvals.answer', $id), ['decision' => 'terminal'])->assertOk();

    expect(poll($this, $id))->toMatchArray(['status' => 'answered', 'hook_output' => null]);
});

it('plano: aprovar nega com o motivo de aprovado; rejeitar nega com o comentário', function () {
    $input = ['plan' => "# Plano\n- passo 1"];
    $ok = hookPost($this, ['kind' => 'plan', 'tool_name' => 'ExitPlanMode', 'payload' => ['tool_input' => $input]])->json('id');
    $no = hookPost($this, ['kind' => 'plan', 'tool_name' => 'ExitPlanMode', 'payload' => ['tool_input' => $input]])->json('id');

    $this->postJson(route('approvals.answer', $ok), ['decision' => 'allow'])->assertOk();
    $this->postJson(route('approvals.answer', $no), ['decision' => 'deny', 'message' => 'faltou o teste'])->assertOk();

    // aprovado: nega com o motivo e o Cockpit reabre no auto no fim do turno (AssistantPlanModeTest)
    expect(poll($this, $ok)['hook_output']['hookSpecificOutput'])->toBe(['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => Approvals::PLAN_APPROVED_REASON])
        ->and(poll($this, $no)['hook_output']['hookSpecificOutput'])->toBe(['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => 'faltou o teste']);
});

it('respondido no terminal: o PostToolUse da mesma ferramenta e entrada cancela o pendente', function () {
    $same = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'npm test']]])->json('id');
    $other = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'npm run build']]])->json('id');

    $this->withToken('secret')->postJson('/api/approvals/resolve', ['project_path' => $this->project->path, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'npm test']])->assertOk();

    expect(Approval::find($same)->status)->toBe('cancelled')
        ->and(Approval::find($other)->status)->toBe('pending');
});

it('sessão que encerra cancela os pedidos pendentes dela', function () {
    $id = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'npm test']]])->json('id');

    $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/exited")->assertSuccessful();

    expect(Approval::find($id)->status)->toBe('cancelled');
});

it('o hook expira o pedido quando desiste de esperar; não dá pra responder depois', function () {
    $id = hookPost($this, ['kind' => 'permission', 'tool_name' => 'Bash', 'payload' => ['tool_input' => ['command' => 'x']]])->json('id');

    $this->withToken('secret')->postJson("/api/approvals/{$id}/expire")->assertOk();

    expect(Approval::find($id)->status)->toBe('expired');
    $this->postJson(route('approvals.answer', $id), ['decision' => 'allow'])->assertStatus(409);
    $this->get(route('approvals.index'))->assertJsonCount(0, 'approvals');
});
