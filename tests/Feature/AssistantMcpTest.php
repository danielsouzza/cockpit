<?php

use App\Domain\Assistant\AssistantWorkspace;
use App\Jobs\ReloadAssistantMcp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

// Ferramentas listar/adicionar/remover_mcp do MCP projects: o assistente
// mexe nos próprios servidores MCP, com aprovação do usuário (ask).
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.assistant.dir' => $this->dir, 'cockpit.assistant.mcp_command' => ['node', '/app/src/mcp/projects.mjs']]);
    Queue::fake();
    $this->mcp = fn () => json_decode(file_get_contents($this->dir.'/.mcp.json'), true)['mcpServers'];
    $this->permissions = fn () => json_decode(file_get_contents($this->dir.'/.claude/settings.json'), true)['permissions'];
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('adiciona servidor remoto, libera as ferramentas dele e marca pra recarregar', function () {
    $this->withToken('secret')->postJson('/api/assistant/mcp-servers', ['name' => 'clickup', 'config' => ['url' => 'https://mcp.clickup.com/mcp']])
        ->assertOk()
        ->assertJsonPath('servers.0', ['name' => 'clickup', 'type' => 'http', 'target' => 'https://mcp.clickup.com/mcp']);

    expect(($this->mcp)()['clickup'])->toBe(['url' => 'https://mcp.clickup.com/mcp', 'type' => 'http'])
        ->and(($this->mcp)())->toHaveKey('projects')
        ->and(($this->permissions)()['allow'])->toContain('mcp__projects', 'mcp__clickup')
        ->and(($this->permissions)()['ask'])->toBe(AssistantWorkspace::ASK_TOOLS)
        ->and(Cache::get(AssistantWorkspace::RELOAD_KEY))->toBeTrue();
});

it('adiciona servidor local e lista sem expor env', function () {
    $this->withToken('secret')->postJson('/api/assistant/mcp-servers', ['name' => 'fs', 'config' => ['command' => 'npx', 'args' => ['-y', 'srv'], 'env' => ['TOKEN' => 'x']]])->assertOk();

    $this->withToken('secret')->getJson('/api/assistant/mcp-servers')
        ->assertExactJson(['servers' => [['name' => 'fs', 'type' => 'stdio', 'target' => 'npx -y srv']]]);
});

it('recusa nome do Cockpit e config sem url nem command', function () {
    $this->withToken('secret')->postJson('/api/assistant/mcp-servers', ['name' => 'projects', 'config' => ['url' => 'https://x.test']])->assertJsonValidationErrors('name');
    $this->withToken('secret')->postJson('/api/assistant/mcp-servers', ['name' => 'x', 'config' => ['type' => 'http']])->assertJsonValidationErrors(['config.url']);
    $this->withToken('secret')->postJson('/api/assistant/mcp-servers', ['name' => 'x', 'config' => ['args' => []]])->assertJsonValidationErrors(['config.command']);
});

it('remove servidor e a permissão dele', function () {
    app(AssistantWorkspace::class)->addMcpServer('clickup', ['type' => 'http', 'url' => 'https://mcp.clickup.com/mcp']);

    $this->withToken('secret')->deleteJson('/api/assistant/mcp-servers/clickup')->assertOk();
    $this->withToken('secret')->deleteJson('/api/assistant/mcp-servers/clickup')->assertNotFound();

    expect(($this->mcp)())->not->toHaveKey('clickup')
        ->and(($this->permissions)()['allow'])->not->toContain('mcp__clickup');
});

it('reinicia o assistente no fim do turno em que ele mexeu nos MCPs, uma vez só', function () {
    app(AssistantWorkspace::class)->addMcpServer('clickup', ['type' => 'http', 'url' => 'https://mcp.clickup.com/mcp']);
    $stop = fn () => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->dir, 'session_id' => 's1', 'status' => 'awaiting_review', 'hook_event' => 'Stop'])->assertSuccessful();

    $stop();
    $stop();

    Queue::assertPushed(ReloadAssistantMcp::class, 1);
});
