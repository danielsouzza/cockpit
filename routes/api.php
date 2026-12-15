<?php

use App\Http\Controllers\AssistantChatController;
use App\Http\Controllers\NewProjectController;
use App\Http\Controllers\Api\AgentEventController;
use App\Http\Controllers\Api\AgentSessionExitController;
use App\Http\Controllers\Api\AgentSessionInterruptedController;
use App\Http\Controllers\Api\AgentSessionLimitController;
use App\Http\Controllers\Api\AgentSessionModeController;
use App\Http\Controllers\Api\AgentSessionUsageController;
use App\Http\Controllers\Api\AndroidDeviceController;
use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\AssistantApprovalsController;
use App\Http\Controllers\Api\AssistantAudioController;
use App\Http\Controllers\Api\AssistantChannelSwitchController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AssistantInboundController;
use App\Http\Controllers\Api\AssistantMcpController;
use App\Http\Controllers\Api\AssistantPowersController;
use App\Http\Controllers\Api\AssistantWhatsAppContactsController;
use App\Http\Controllers\Api\ProjectSetupController;
use App\Http\Controllers\KeepAwakeController;
use App\Http\Controllers\SkillController;
use Illuminate\Support\Facades\Route;

Route::middleware('cockpit.hook')->group(function () {
    Route::get('/skills', [SkillController::class, 'catalog']);
    Route::get('/skills/{skill}', [SkillController::class, 'show']);

    Route::post('/agent-events', [AgentEventController::class, 'store']);
    Route::post('/agent-sessions/{agentSession}/exited', AgentSessionExitController::class);
    Route::post('/agent-sessions/{agentSession}/limit', AgentSessionLimitController::class);
    Route::post('/agent-sessions/{agentSession}/usage', AgentSessionUsageController::class);
    Route::post('/agent-sessions/{agentSession}/interrupted', AgentSessionInterruptedController::class);
    Route::post('/agent-sessions/{agentSession}/mode', AgentSessionModeController::class);

    // Pedidos que esperam o usuário no modal (hook bloqueante — cockpit-hook.php).
    Route::post('/approvals', [ApprovalController::class, 'store']);
    Route::post('/approvals/resolve', [ApprovalController::class, 'resolve']);
    Route::get('/approvals/{approval}', [ApprovalController::class, 'show']);
    Route::post('/approvals/{approval}/expire', [ApprovalController::class, 'expire']);

    // MCP `cockpit` (agent-runner/src/mcp/cockpit.mjs): projeto pelo `path`.
    Route::prefix('setup')->controller(ProjectSetupController::class)->group(function () {
        Route::get('/status', 'status');
        Route::get('/stack', 'stack');
        Route::post('/node', 'node');
        Route::post('/compose', 'compose');
        Route::post('/env', 'env');
        Route::post('/database', 'database');
        Route::post('/connect', 'connect');
        Route::post('/install', 'install');
        Route::post('/up', 'up');
        Route::post('/stop', 'stop');
        Route::post('/recreate', 'recreate');
        Route::get('/logs', 'logs');
        Route::post('/exec', 'exec');
        Route::get('/check', 'check');
    });

    // Android nativo (ver AndroidDeviceController): ferramentas android_*.
    Route::prefix('setup/android')->controller(AndroidDeviceController::class)->group(function () {
        Route::post('/configure', 'configure');
        Route::post('/run', 'run');
        Route::post('/build', 'build');
        Route::post('/launch', 'launch');
        Route::post('/snapshot', 'snapshot');
        Route::post('/tap', 'tap');
        Route::post('/type', 'type');
        Route::post('/key', 'key');
        Route::post('/swipe', 'swipe');
        Route::post('/screenshot', 'screenshot');
        Route::post('/logcat', 'logcat');
    });

    // Voice assistant's MCP `projects` (agent-runner/src/mcp/projects.mjs).
    Route::get('/assistant/chat', [AssistantChatController::class, 'show']);
    Route::put('/assistant/chat', [AssistantChatController::class, 'update']);
    Route::get('/assistant/github/repositories', [NewProjectController::class, 'repositories']);
    Route::post('/assistant/provisions', [NewProjectController::class, 'storeForAssistant']);
    Route::get('/assistant/provisions/{provision}', [NewProjectController::class, 'status']);
    Route::get('/assistant/projects', [AssistantController::class, 'index']);
    Route::get('/assistant/projects/{project}', [AssistantController::class, 'show']);
    Route::post('/assistant/projects/{project}/instructions', [AssistantController::class, 'instruct']);
    Route::post('/assistant/opencode/instructions', [AssistantController::class, 'instructOpenCodeForPath']);
    Route::get('/assistant/tasks', [AssistantController::class, 'openTasks']);
    Route::post('/assistant/tasks/close', [AssistantController::class, 'closeTasks']);
    Route::get('/assistant/tasks/{task}', [AssistantController::class, 'task']);

    // "Mantém a tela acesa" (ferramenta keep_awake do MCP projects).
    Route::post('/assistant/keep-awake', [KeepAwakeController::class, 'update']);
    // Pedidos dos projetos repassados pelo assistente (chave em Configurações, ApprovalRelay).
    Route::get('/assistant/approvals', [AssistantApprovalsController::class, 'index']);
    Route::post('/assistant/approvals/{approval}/answer', [AssistantApprovalsController::class, 'answer']);

    // O que o assistente faz sozinho num projeto (ver AssistantPowersController).
    Route::prefix('/assistant/projects/{project}')->controller(AssistantPowersController::class)->group(function () {
        Route::get('/screen', 'screen');
        Route::post('/keys', 'keys');
        Route::get('/settings', 'settings');
        Route::post('/settings', 'configure');
        Route::post('/restart', 'restart');
        Route::get('/mode', 'mode');
        Route::post('/mode', 'setMode');
        Route::post('/containers/{action}', 'containers');
        Route::get('/logs', 'logs');
        Route::post('/pull-request', 'pullRequest');
        Route::post('/claude-account', 'claudeAccount');
        Route::post('/github-account', 'githubAccount');
    });

    // Servidores MCP do próprio assistente (ver AssistantMcpController).
    Route::get('/assistant/mcp-servers', [AssistantMcpController::class, 'index']);
    Route::post('/assistant/mcp-servers', [AssistantMcpController::class, 'store']);
    Route::delete('/assistant/mcp-servers/{name}', [AssistantMcpController::class, 'destroy']);

    // Canal WhatsApp (whatsapp/): o que a pessoa escreve no chat consigo
    // mesma entra igual ao chat digitado no dock.
    Route::post('/assistant/inbound', AssistantInboundController::class);
    Route::post('/assistant/inbound-audio', AssistantAudioController::class);
    // O assistente liga/desliga um canal quando o usuário pede (MCP projects).
    Route::post('/assistant/channels/{channel}', AssistantChannelSwitchController::class);
    // Contatos e mensagem pra outra pessoa, quando o usuário pede (MCP projects).
    Route::get('/assistant/whatsapp/contacts', [AssistantWhatsAppContactsController::class, 'index']);
    Route::post('/assistant/whatsapp/send', [AssistantWhatsAppContactsController::class, 'send']);
});
