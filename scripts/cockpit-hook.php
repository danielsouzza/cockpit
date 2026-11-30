#!/usr/bin/env php
<?php

/**
 * Claude Code hook — reports session lifecycle to Cockpit.
 *
 * One script, every hook type, dispatched by `hook_event_name` in the
 * stdin payload (Claude Code sends this on every hook, regardless of type):
 *
 *   UserPromptSubmit -> "running"          (turn started), activity "Pensando…"
 *   PreToolUse        -> "needs_input" for AskUserQuestion (Claude is
 *                        asking you something); any other tool: "running"
 *                        + activity ("Editando App.vue", "Rodando: npm test")
 *   PostToolUse       -> "running"          (a tool finished: back to work
 *                        after a permission/question), plus the file a
 *                        Write/Edit/MultiEdit/NotebookEdit just touched
 *   Notification      -> "needs_input" on a permission prompt/dialog,
 *                        "awaiting_review" when Claude sits idle waiting
 *                        for the next prompt (covers turns interrupted
 *                        with Esc, which never fire Stop)
 *   Stop              -> "awaiting_review"  (turn ended)
 *   SessionEnd        -> "idle"             (session actually closed)
 *
 * "needs_input" used to be guessed from the last message ending in "?",
 * which was wrong both ways; now it only comes from Claude Code actually
 * blocking on you.
 *
 * Installed into each project's .claude/settings.json by
 * ProjectOnboardingService::installHooks().
 *
 * Never fails the hook lifecycle — errors are swallowed, script always exits 0.
 */

// Overridable because this script runs INSIDE agent-runner now (see
// Fase 2 pivot to node-pty), where cockpit.localhost resolves to the
// container's own loopback (nothing listens there — Traefik is a
// different container) instead of routing through Traefik like it
// would from the host. agent-runner's compose environment points this
// at the Docker-network service name instead (http://app/...).
define('COCKPIT_URL', getenv('COCKPIT_URL') ?: 'http://cockpit.localhost/api/agent-events');
define('TOKEN_FILE', getenv('COCKPIT_HOOK_TOKEN_FILE') ?: rtrim((string) getenv('HOME'), '/').'/.cockpit/hook_token');
const FILE_TOOLS = ['Write', 'Edit', 'MultiEdit', 'NotebookEdit'];

// Imagem do agent-runner sem php-mbstring até ser reconstruída — sem
// isso o hook morria calado em todo UserPromptSubmit.
if (! function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null): string
    {
        preg_match_all('/./us', $s, $m);

        return implode('', array_slice($m[0], $start, $length));
    }

    function mb_strlen(string $s): int
    {
        return (int) preg_match_all('/./us', $s);
    }
}

try {
    $raw = stream_get_contents(STDIN) ?: '';
    $payload = json_decode($raw, true) ?: [];

    $cwd = $payload['cwd'] ?? getcwd();
    $projectPath = rtrim($cwd, '/');
    $sessionId = $payload['session_id'] ?? 'unknown';
    $eventName = $payload['hook_event_name'] ?? 'Stop';

    $body = match ($eventName) {
        'UserPromptSubmit' => buildRunningEvent($payload),
        'PreToolUse' => buildPreToolUseEvent($payload),
        'PostToolUse' => buildPostToolUseEvent($payload),
        'Notification' => buildNotificationEvent($payload),
        'SessionEnd' => buildIdleEvent(),
        'Stop' => buildStopEvent($cwd),
        default => null,
    };

    if ($body === null) {
        exit(0); // event we don't care about — nothing to report
    }

    $token = getenv('COCKPIT_HOOK_TOKEN') ?: (is_readable(TOKEN_FILE) ? trim(file_get_contents(TOKEN_FILE)) : null);

    if (! $token) {
        fwrite(STDERR, "cockpit-hook: no COCKPIT_HOOK_TOKEN, skipping.\n");
        exit(0);
    }

    postEvent($token, array_merge([
        // NOT slug — used to be basename($cwd), which silently diverges
        // from the DB's real slug whenever a project's folder name
        // isn't identical to it (e.g. "my_app" folder vs "my-app" slug,
        // taken from Traefik's Host() rule). 404 was swallowed by
        // this script's own always-exit-0 policy, so status just
        // silently stopped updating with no trace anywhere. path is the
        // one identifier every code path already treats as canonical.
        'project_path' => $projectPath,
        'session_id' => $sessionId,
    ], $body));
} catch (Throwable $e) {
    fwrite(STDERR, 'cockpit-hook: '.$e->getMessage()."\n");
}

exit(0);

function buildRunningEvent(array $payload): array
{
    $prompt = trim((string) ($payload['prompt'] ?? ''));

    return [
        'status' => 'running',
        'summary' => $prompt !== '' ? mb_substr($prompt, 0, 500) : null,
        'activity' => 'Pensando…',
    ];
}

function buildPreToolUseEvent(array $payload): array
{
    $tool = (string) ($payload['tool_name'] ?? '');

    if ($tool === 'AskUserQuestion') {
        return ['status' => 'needs_input'];
    }

    return ['status' => 'running', 'activity' => describeTool($tool, (array) ($payload['tool_input'] ?? []))];
}

/** Linha curta do que a ferramenta vai fazer — o "status" ao vivo. */
function describeTool(string $tool, array $input): string
{
    $file = fn () => basename((string) ($input['file_path'] ?? $input['notebook_path'] ?? $input['path'] ?? ''));
    $short = fn (string $text, int $max = 60) => mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;

    $text = match ($tool) {
        'Read' => 'Lendo '.$file(),
        'Edit', 'MultiEdit', 'NotebookEdit' => 'Editando '.$file(),
        'Write' => 'Escrevendo '.$file(),
        'Bash' => 'Rodando: '.$short(trim(strtok((string) ($input['command'] ?? ''), "\n"))),
        'Grep' => 'Buscando "'.$short((string) ($input['pattern'] ?? ''), 40).'"',
        'Glob' => 'Procurando arquivos',
        'WebFetch' => 'Lendo '.(parse_url((string) ($input['url'] ?? ''), PHP_URL_HOST) ?: 'página'),
        'WebSearch' => 'Pesquisando "'.$short((string) ($input['query'] ?? ''), 40).'"',
        'Task', 'Agent' => 'Subagente: '.$short((string) ($input['description'] ?? 'trabalhando'), 50),
        'TodoWrite' => 'Organizando tarefas',
        default => str_starts_with($tool, 'mcp__')
            ? implode(': ', array_slice(explode('__', $tool), 1, 2))
            : $tool,
    };

    return mb_substr(trim($text) ?: $tool, 0, 200);
}

/**
 * Every tool posts "running": it's what flips a needs_input (permission
 * granted, question answered) back. File tools also feed the "arquivos
 * tocados" panel.
 */
function buildPostToolUseEvent(array $payload): array
{
    $event = ['status' => 'running', 'activity' => 'Pensando…'];

    if (in_array($payload['tool_name'] ?? null, FILE_TOOLS, true)) {
        $input = $payload['tool_input'] ?? [];
        $path = $input['file_path'] ?? $input['notebook_path'] ?? null;

        if ($path) {
            $event['files_changed'] = [$path];
        }
    }

    return $event;
}

/**
 * `notification_type` on current Claude Code; older versions only send
 * the message text, so fall back to matching it.
 */
function buildNotificationEvent(array $payload): ?array
{
    $type = $payload['notification_type'] ?? null;
    $message = strtolower((string) ($payload['message'] ?? ''));

    if (in_array($type, ['permission_prompt', 'elicitation_dialog'], true) || str_contains($message, 'permission')) {
        return ['status' => 'needs_input'];
    }

    if ($type === 'idle_prompt' || str_contains($message, 'waiting for your input')) {
        return ['status' => 'awaiting_review'];
    }

    return null;
}

function buildIdleEvent(): array
{
    return [
        'status' => 'idle',
    ];
}

function buildStopEvent(string $cwd): array
{
    return [
        'status' => 'awaiting_review',
        'files_changed' => gitChangedFiles($cwd),
    ];
}

function gitChangedFiles(string $cwd): array
{
    $cmd = 'git -C '.escapeshellarg($cwd).' diff --name-only HEAD 2>/dev/null';
    $output = shell_exec($cmd) ?: '';

    return array_values(array_filter(array_map('trim', explode("\n", $output))));
}

function postEvent(string $token, array $body): void
{
    $ch = curl_init(COCKPIT_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer '.$token,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    curl_exec($ch);
    curl_close($ch);
}
