<?php

use App\Http\Controllers\AssistantChatController;
use App\Http\Controllers\AgentInstructionsController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AssistantTelegramController;
use App\Http\Controllers\AssistantWhatsAppController;
use App\Http\Controllers\ClaudeAccountController;
use App\Http\Controllers\ClaudeLoginController;
use App\Http\Controllers\CodexSettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GitHubSyncController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\KeepAwakeController;
use App\Http\Controllers\NewProjectController;
use App\Http\Controllers\OpenCodeSettingsController;
use App\Http\Controllers\ProjectAndroidController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectDockerController;
use App\Http\Controllers\ProjectEnvironmentController;
use App\Http\Controllers\ProjectInstanceController;
use App\Http\Controllers\ProjectPreviewController;
use App\Http\Controllers\ProjectWorkBoardController;
use App\Http\Controllers\PullRequestController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\VoiceAssistantController;
use App\Http\Controllers\WorkItemController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// Sem login: o Cockpit roda só na máquina do usuário e as portas
// escutam apenas em 127.0.0.1 (ver docker-compose.yaml).
Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

Route::get('/skills', [SkillController::class, 'index'])->name('skills.index');
Route::get('/skills/catalog', [SkillController::class, 'catalog'])->name('skills.catalog');
Route::get('/skills/{skill}', [SkillController::class, 'show'])->name('skills.show');
Route::post('/skills', [SkillController::class, 'store'])->name('skills.store');
Route::put('/skills/{skill}', [SkillController::class, 'update'])->name('skills.update');
Route::delete('/skills/{skill}', [SkillController::class, 'destroy'])->name('skills.destroy');

Route::post('/claude/login', [ClaudeLoginController::class, 'store'])->name('claude.login');
Route::get('/claude/login', [ClaudeLoginController::class, 'status'])->name('claude.login.status');
Route::delete('/claude/login', [ClaudeLoginController::class, 'destroy'])->name('claude.login.stop');

Route::get('/workspace', [WorkspaceController::class, 'index'])->name('workspace');
Route::put('/workspace', [WorkspaceController::class, 'update'])->name('workspace.update');

// Antes de /projects/{project} — senão "new" casaria como {project}.
Route::get('/projects/new', [NewProjectController::class, 'create'])->name('projects.new');
Route::post('/projects/new', [NewProjectController::class, 'store'])->name('projects.new.store');
Route::get('/provisions/{provision}', [NewProjectController::class, 'show'])->name('provisions.show');
Route::get('/provisions/{provision}/status', [NewProjectController::class, 'status'])->name('provisions.status');
Route::get('/github/repositories', [NewProjectController::class, 'repositories'])->name('github.repositories');
Route::get('/github/branches', [NewProjectController::class, 'branches'])->name('github.branches');
Route::get('/github/inspect', [NewProjectController::class, 'inspect'])->name('github.inspect');
Route::get('/github/owners', [NewProjectController::class, 'owners'])->name('github.owners');

// Antes de /projects/{project}: o agent-runner só conhece a pasta.
Route::get('/projects/open', [SessionController::class, 'openByPath'])->name('projects.open');
Route::get('/projects/{project}', [SessionController::class, 'show'])->name('projects.show');
Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
Route::get('/projects/{project}/branch', [SessionController::class, 'branch'])->name('projects.branch');
Route::post('/projects/{project}/branch', [SessionController::class, 'switchBranch'])->name('projects.branch.switch');
Route::get('/projects/{project}/pull-request', [PullRequestController::class, 'show'])->name('projects.pull-request.show');
Route::post('/projects/{project}/pull-request', [PullRequestController::class, 'store'])->name('projects.pull-request.store');
Route::post('/projects/{project}/sessions', [SessionController::class, 'start'])->name('sessions.start');
Route::post('/projects/{project}/seen', [SessionController::class, 'seen'])->name('projects.seen');

Route::post('/projects/{project}/instances', [ProjectInstanceController::class, 'store'])->name('instances.store');
Route::delete('/projects/{instance}/instances', [ProjectInstanceController::class, 'destroy'])->name('instances.destroy');

Route::post('/projects/{project}/docker/start', [ProjectDockerController::class, 'start'])->name('projects.docker.start');
Route::post('/projects/{project}/docker/stop', [ProjectDockerController::class, 'stop'])->name('projects.docker.stop');
Route::get('/projects/{project}/docker/status', [ProjectDockerController::class, 'status'])->name('projects.docker.status');
Route::get('/projects/{project}/docker/containers', [ProjectDockerController::class, 'containers'])->name('projects.docker.containers');
Route::get('/projects/{project}/docker/logs', [ProjectDockerController::class, 'logs'])->name('projects.docker.logs');

Route::get('/projects/{project}/environment', [ProjectEnvironmentController::class, 'show'])->name('projects.env.show');
Route::put('/projects/{project}/environment', [ProjectEnvironmentController::class, 'update'])->name('projects.env.update');
Route::post('/projects/{project}/environment/services', [ProjectEnvironmentController::class, 'connect'])->name('projects.env.connect');
Route::delete('/projects/{project}/environment/services/{service}', [ProjectEnvironmentController::class, 'disconnect'])->name('projects.env.disconnect');
Route::post('/projects/{project}/docker/recreate', [ProjectDockerController::class, 'recreate'])->name('projects.docker.recreate');

Route::post('/projects/{project}/preview-sessions', [ProjectPreviewController::class, 'store'])->name('projects.preview-sessions.store');
Route::post('/projects/{project}/android-device', [ProjectAndroidController::class, 'device'])->name('projects.android.device');
Route::post('/projects/{project}/android/{action}', ProjectAndroidController::class)->whereIn('action', ProjectAndroidController::ACTIONS)->name('projects.android');

Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
Route::post('/services/{service}/{action}', [ServiceController::class, 'action'])->whereIn('action', ['start', 'stop', 'restart'])->name('services.action');
Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');
Route::get('/services/{service}/logs', [ServiceController::class, 'logs'])->name('services.logs');
Route::post('/services/{service}/databases', [ServiceController::class, 'storeDatabase'])->name('services.databases.store');
Route::delete('/service-databases/{database}', [ServiceController::class, 'destroyDatabase'])->name('services.databases.destroy');

Route::get('/assistant/chat', [AssistantChatController::class, 'show'])->name('assistant.chat');
Route::put('/assistant/chat', [AssistantChatController::class, 'update'])->name('assistant.chat.update');
Route::post('/assistant/start', [VoiceAssistantController::class, 'start'])->name('assistant.start');
Route::post('/assistant/message', [VoiceAssistantController::class, 'message'])->name('assistant.message');
Route::post('/assistant/speech', [VoiceAssistantController::class, 'speech'])->name('assistant.speech');
Route::post('/assistant/interrupt', [VoiceAssistantController::class, 'interrupt'])->name('assistant.interrupt');
Route::post('/assistant/notices', [VoiceAssistantController::class, 'notices'])->name('assistant.notices');
Route::get('/assistant/tasks', [VoiceAssistantController::class, 'tasks'])->name('assistant.tasks');
Route::get('/assistant/state', [VoiceAssistantController::class, 'state'])->name('assistant.state');
Route::post('/assistant/crons/{id}/stop', [VoiceAssistantController::class, 'stopCron'])->name('assistant.crons.stop');
Route::get('/assistant/whatsapp', [AssistantWhatsAppController::class, 'status'])->name('assistant.whatsapp');
Route::post('/assistant/whatsapp/connect', [AssistantWhatsAppController::class, 'connect'])->name('assistant.whatsapp.connect');
Route::post('/assistant/whatsapp/logout', [AssistantWhatsAppController::class, 'logout'])->name('assistant.whatsapp.logout');
Route::post('/assistant/whatsapp/conversation', [AssistantWhatsAppController::class, 'conversation'])->name('assistant.whatsapp.conversation');
Route::post('/assistant/whatsapp/notices', [AssistantWhatsAppController::class, 'notices'])->name('assistant.whatsapp.notices');
Route::get('/assistant/telegram', [AssistantTelegramController::class, 'status'])->name('assistant.telegram');
Route::post('/assistant/telegram/connect', [AssistantTelegramController::class, 'connect'])->name('assistant.telegram.connect');
Route::post('/assistant/telegram/conversation', [AssistantTelegramController::class, 'conversation'])->name('assistant.telegram.conversation');
Route::post('/assistant/telegram/notices', [AssistantTelegramController::class, 'notices'])->name('assistant.telegram.notices');
Route::post('/assistant/telegram/disconnect', [AssistantTelegramController::class, 'disconnect'])->name('assistant.telegram.disconnect');

Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
Route::get('/settings/codex', [CodexSettingsController::class, 'index'])->name('settings.codex');
Route::post('/settings/codex', [CodexSettingsController::class, 'store'])->name('settings.codex.store');
Route::put('/settings/codex/{account}', [CodexSettingsController::class, 'update'])->whereUuid('account')->name('settings.codex.update');
Route::get('/settings/opencode', [OpenCodeSettingsController::class, 'show'])->name('settings.opencode');
Route::put('/settings/opencode', [OpenCodeSettingsController::class, 'update'])->name('settings.opencode.update');
Route::put('/settings/voice', [SettingsController::class, 'updateVoice'])->name('settings.voice.update');
Route::put('/settings/assistant', [SettingsController::class, 'updateAssistant'])->name('settings.assistant.update');
Route::get('/settings/keep-awake', [KeepAwakeController::class, 'status'])->name('settings.keep-awake');
Route::post('/settings/keep-awake', [KeepAwakeController::class, 'update'])->name('settings.keep-awake.update');
Route::post('/settings/github/sync', GitHubSyncController::class)->name('settings.github.sync');
Route::get('/settings/voices', [SettingsController::class, 'voices'])->name('settings.voices');
Route::get('/settings/instructions', [AgentInstructionsController::class, 'show'])->name('settings.instructions');
Route::put('/settings/instructions', [AgentInstructionsController::class, 'update'])->name('settings.instructions.update');
Route::get('/projects/{project}/instructions', [AgentInstructionsController::class, 'project'])->name('projects.instructions');
Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
Route::post('/approvals/{approval}/answer', [ApprovalController::class, 'answer'])->name('approvals.answer');

Route::get('/settings/claude-accounts', [ClaudeAccountController::class, 'index'])->name('claude-accounts.index');
Route::post('/settings/claude-accounts', [ClaudeAccountController::class, 'store'])->name('claude-accounts.store');
Route::put('/settings/claude-accounts/auto', [ClaudeAccountController::class, 'auto'])->name('claude-accounts.auto');
Route::post('/settings/claude-accounts/{account}/login', [ClaudeAccountController::class, 'login'])->name('claude-accounts.login');
Route::post('/settings/claude-accounts/{account}/login/stop', [ClaudeAccountController::class, 'stopLogin'])->name('claude-accounts.login.stop');
Route::post('/settings/claude-accounts/{account}/primary', [ClaudeAccountController::class, 'primary'])->name('claude-accounts.primary');
Route::post('/settings/claude-accounts/{account}/release', [ClaudeAccountController::class, 'release'])->name('claude-accounts.release');
Route::delete('/settings/claude-accounts/{account}', [ClaudeAccountController::class, 'destroy'])->name('claude-accounts.destroy');
Route::put('/projects/{project}/claude-account', [ClaudeAccountController::class, 'assign'])->name('projects.claude-account');

Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
Route::post('/integrations', [IntegrationController::class, 'store'])->name('integrations.store');
Route::delete('/integrations/{integration}', [IntegrationController::class, 'destroy'])->name('integrations.destroy');
Route::get('/integrations/{integration}/lists', [IntegrationController::class, 'lists'])->name('integrations.lists');
Route::post('/integrations/{integration}/default', [IntegrationController::class, 'makeDefaultGitHub'])->name('integrations.default');
Route::put('/projects/{project}/github-account', [IntegrationController::class, 'assignGitHub'])->name('projects.github-account');

Route::post('/projects/{project}/work-boards', [ProjectWorkBoardController::class, 'store'])->name('work-boards.store');
Route::delete('/work-boards/{workBoard}', [ProjectWorkBoardController::class, 'destroy'])->name('work-boards.destroy');
Route::post('/work-boards/{workBoard}/sync', [ProjectWorkBoardController::class, 'sync'])->name('work-boards.sync');

Route::post('/work-items/{workItem}/start', [WorkItemController::class, 'start'])->name('work-items.start');
