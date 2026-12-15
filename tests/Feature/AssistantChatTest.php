<?php

use App\Domain\Assistant\AssistantModel;
use App\Jobs\ProvisionProject;
use App\Models\ProjectProvision;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'cockpit.hook_token' => 'test-hook',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.agent_runner_ws_url' => 'ws://runner',
        'cockpit.projects_dir' => sys_get_temp_dir().'/cockpit-projects-'.uniqid(),
    ]);
});

it('keeps Claude by default and changes the selected agent and its advertised model through MCP', function () {
    $account = '48dfbe43-74bc-4aa4-a899-66259be2f8d9';
    Http::fake([
        'http://runner/settings/opencode' => Http::response(['configured' => false]),
        'http://runner/settings/codex' => Http::response(['enabled' => true, 'accounts' => [['id' => $account, 'name' => 'Pessoal', 'connected' => true]]]),
        "http://runner/assistant/chat/models/codex/{$account}" => Http::response(['models' => [['value' => 'example', 'label' => 'Example']]]),
    ]);

    $this->getJson(route('assistant.chat'))->assertOk()->assertJsonPath('agent', 'claude')->assertJsonPath('model', null);
    $this->withToken('test-hook')->putJson('/api/assistant/chat', ['agent' => 'codex', 'model' => 'example'])
        ->assertOk()->assertJsonPath('agent', 'codex')->assertJsonPath('model', 'example')->assertJsonPath('account', $account);
    $this->getJson(route('assistant.chat'))->assertJsonPath('model', 'example');
    $this->withToken('test-hook')->putJson('/api/assistant/chat', ['model' => 'unavailable'])
        ->assertUnprocessable()->assertJsonValidationErrors('model');
    $this->withToken('test-hook')->putJson('/api/assistant/chat', ['agent' => 'claude'])
        ->assertOk()->assertJsonPath('model', null);
    expect(AssistantModel::current())->toBeNull();
});

it('queues an authenticated GitHub clone through the existing provisioner and exposes its status', function () {
    Queue::fake();

    $payload = ['source' => 'github', 'repository' => 'owner/shop', 'name' => 'Shop', 'folder' => 'shop', 'database' => 'none'];
    $this->postJson('/api/assistant/provisions', $payload)->assertUnauthorized();
    $result = $this->withToken('test-hook')->postJson('/api/assistant/provisions', $payload)->assertAccepted();
    $provision = ProjectProvision::findOrFail($result->json('id'));
    expect($provision->repository)->toBe('owner/shop');
    Queue::assertPushed(ProvisionProject::class);

    $this->withToken('test-hook')->getJson("/api/assistant/provisions/{$provision->id}")
        ->assertOk()->assertJsonPath('status', 'pending');
    $this->withToken('test-hook')->postJson('/api/assistant/provisions', $payload)->assertUnprocessable();
});
