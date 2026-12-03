<?php

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantWorkspace;
use App\Events\ApprovalUpdated;
use App\Jobs\ExecuteApprovedPlan;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

// Com a chave ligada em Configurações, o assistente repassa os pedidos dos
// projetos (plano, permissão, pergunta) e responde quando o usuário manda,
// pelo mesmo caminho do modal (Approvals::answer).
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    Queue::fake();
    Http::fake(['*' => Http::response(['live' => []])]);
    Setting::put(ApprovalRelay::SETTING, true);
    $this->project = Project::create(['name' => 'Mentor', 'slug' => 'mentor', 'path' => '/tmp/mentor-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_NEEDS_INPUT, 'claude_session_id' => 'abc']);
    $approvals = app(Approvals::class);
    $this->plan = $approvals->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => '# Login social']]);
    $this->permission = $approvals->create($this->project, 'permission', 'Bash', [
        'tool_input' => ['command' => 'composer test'],
        'permission_suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'composer test']], 'behavior' => 'allow', 'destination' => 'localSettings']],
    ]);
    $this->question = $approvals->create($this->project, 'question', 'AskUserQuestion', ['tool_input' => ['questions' => [
        ['question' => 'Qual banco?', 'header' => 'Banco', 'multiSelect' => false, 'options' => [['label' => 'Postgres', 'description' => ''], ['label' => 'MySQL', 'description' => '']]],
    ]]]);
});

function answerAsAssistant($test, Approval $approval, array $body)
{
    return $test->withToken('secret')->postJson("/api/assistant/approvals/{$approval->id}/answer", $body);
}

describe('lista', function () {
    it('traz os pedidos pendentes dos três tipos, sem os já respondidos', function () {
        app(Approvals::class)->answer(app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => 'velho']]), ['decision' => 'deny']);

        $list = $this->withToken('secret')->getJson('/api/assistant/approvals')->assertOk()->json('approvals');

        expect(collect($list)->pluck('kind')->all())->toBe(['plan', 'permission', 'question'])
            ->and($list[0]['project']['name'])->toBe('Mentor')
            ->and($list[0]['payload']['tool_input']['plan'])->toBe('# Login social');
    });

    it('plano longo vai cortado, com a indicação', function () {
        $this->plan->update(['payload' => ['tool_input' => ['plan' => str_repeat('a', 7000)]]]);

        $plan = $this->withToken('secret')->getJson('/api/assistant/approvals')->json('approvals.0.payload.tool_input.plan');

        expect(mb_strlen($plan))->toBeLessThan(6100)->and($plan)->toEndWith('[… plano cortado: 7000 caracteres, o resto está no modal do Cockpit]');
    });

    it('exige o token', function () {
        $this->getJson('/api/assistant/approvals')->assertUnauthorized();
    });
});

describe('responder', function () {
    it('plano aprovado: a mesma saída do modal, e no fim do turno reabre no auto', function () {
        Event::fake([ApprovalUpdated::class]);

        answerAsAssistant($this, $this->plan, ['decision' => 'allow'])->assertOk()->assertJsonPath('result', 'Plano aprovado: o projeto Mentor vai reabrir no modo auto e executar.');

        expect($this->plan->fresh()->hook_output['hookSpecificOutput']['permissionDecisionReason'])->toBe(Approvals::PLAN_APPROVED_REASON);
        Event::assertDispatched(ApprovalUpdated::class);
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review'])->assertCreated();
        Queue::assertPushed(ExecuteApprovedPlan::class);
    });

    it('plano negado leva o comentário', function () {
        answerAsAssistant($this, $this->plan, ['decision' => 'deny', 'message' => 'falta o teste'])->assertOk();

        expect($this->plan->fresh()->hook_output['hookSpecificOutput']['permissionDecisionReason'])->toBe('falta o teste');
    });

    it('permissão: permitir, permitir sempre (a sugestão do Claude) e negar', function () {
        answerAsAssistant($this, $this->permission, ['decision' => 'allow', 'suggestion' => 0])->assertOk();
        expect($this->permission->fresh()->hook_output['hookSpecificOutput']['decision'])
            ->toBe(['behavior' => 'allow', 'updatedPermissions' => [$this->permission->payload['permission_suggestions'][0]]]);

        $other = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'rm -rf build']]);
        answerAsAssistant($this, $other, ['decision' => 'deny', 'message' => 'não apaga'])->assertOk();
        expect($other->fresh()->hook_output['hookSpecificOutput']['decision'])->toBe(['behavior' => 'deny', 'message' => 'não apaga']);
    });

    it('pergunta: as respostas vão no formato do Claude', function () {
        answerAsAssistant($this, $this->question, ['decision' => 'allow', 'answers' => ['Qual banco?' => 'Postgres']])->assertOk();

        expect($this->question->fresh()->hook_output['hookSpecificOutput']['updatedInput']['answers'])->toBe(['Qual banco?' => 'Postgres']);
    });

    it('pergunta sem respostas, ou decisão que não existe: 422, nada respondido', function () {
        answerAsAssistant($this, $this->question, ['decision' => 'allow'])->assertUnprocessable();
        answerAsAssistant($this, $this->plan, ['decision' => 'talvez'])->assertUnprocessable();

        expect($this->question->fresh()->status)->toBe(Approval::PENDING)->and($this->plan->fresh()->status)->toBe(Approval::PENDING);
    });

    it('já respondido: 409', function () {
        answerAsAssistant($this, $this->plan, ['decision' => 'deny'])->assertOk();

        answerAsAssistant($this, $this->plan, ['decision' => 'allow'])->assertStatus(409);
    });

    it('chave desligada em Configurações: 403, nada respondido', function () {
        Setting::put(ApprovalRelay::SETTING, false);

        answerAsAssistant($this, $this->plan, ['decision' => 'allow'])->assertForbidden();
        $this->withToken('secret')->getJson('/api/assistant/approvals')->assertForbidden();

        expect($this->plan->fresh()->status)->toBe(Approval::PENDING);
    });

    it('exige o token', function () {
        $this->postJson("/api/assistant/approvals/{$this->plan->id}/answer", ['decision' => 'allow'])->assertUnauthorized();
    });
});

describe('aviso e chave', function () {
    it('chave ligada: o aviso de pedido conta o número e diz pra repassar e responder quando o usuário mandar', function () {
        $text = NotifyAssistant::message($this->session, AgentSession::STATUS_NEEDS_INPUT);

        expect($text)->toContain("#{$this->plan->id}")->toContain('pedidos_pendentes')->toContain('responder_pedido')->toContain('quando ele mandar');
    });

    it('chave desligada: o aviso de hoje, sem responder por ele', function () {
        Setting::put(ApprovalRelay::SETTING, false);

        $text = NotifyAssistant::message($this->session, AgentSession::STATUS_NEEDS_INPUT);

        expect($text)->not->toContain('responder_pedido')->toContain('na tela');
    });

    it('desligada por padrão; Configurações liga e desliga', function () {
        Setting::query()->where('key', ApprovalRelay::SETTING)->delete();
        expect(ApprovalRelay::enabled())->toBeFalse();

        $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'answer_approvals' => true])->assertRedirect();
        expect(ApprovalRelay::enabled())->toBeTrue();

        $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'answer_approvals' => false])->assertRedirect();
        expect(ApprovalRelay::enabled())->toBeFalse();
    });

    it('a persona anterior (v2), sem edição, vira a nova, que fala da chave', function () {
        $dir = sys_get_temp_dir().'/assistant-'.uniqid();
        mkdir($dir);
        $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v2.md')));
        file_put_contents("{$dir}/CLAUDE.md", $old);

        app(AssistantWorkspace::class)->writePersonaIn($dir);

        expect(file_get_contents("{$dir}/CLAUDE.md"))->toContain('responder_pedido')->not->toBe($old)
            ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old);
    });
});
