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
 *                        + activity ("Editando", "Rodando comando")
 *   PostToolUse       -> "running"          (a tool finished: back to work
 *                        after a permission/question), plus the file a
 *                        Write/Edit/MultiEdit/NotebookEdit just touched
 *   Notification      -> "needs_input" on a permission prompt/dialog,
 *                        "awaiting_review" when Claude sits idle waiting
 *                        for the next prompt (covers turns interrupted
 *                        with Esc, which never fire Stop)
 *   Stop              -> "awaiting_review"  (turn ended)
 *   SessionEnd        -> "idle"             (session actually closed)
 *   PermissionRequest -> "needs_input"
 *
 * Modal do Cockpit (só dentro do agent-runner, COCKPIT_IN_CONTAINER=1):
 * PermissionRequest, e PreToolUse de AskUserQuestion/ExitPlanMode, viram
 * um pedido (POST /api/approvals) e o hook ESPERA a resposta do usuário
 * na tela (até 590s), imprimindo a decisão pro Claude Code. Sem resposta,
 * ou fora do container (Claude do host em Mac/Windows/Linux), não imprime
 * nada e o terminal pergunta como sempre. PostToolUse avisa que a
 * ferramenta rodou (respondida no terminal) pra o pedido igual sumir.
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
// Arquivo que o AssistantWorkspace deixa na pasta do assistente.
const ASSISTANT_MARKER = '.cockpit-assistant';
// Menor intervalo de um cron recorrente do assistente, em minutos.
const CRON_MIN_MINUTES = 10;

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
    $isAssistant = is_file($projectPath.'/'.ASSISTANT_MARKER);

    // Cron do assistente disparando mais que de 10 em 10 min: recusado antes
    // de existir (cada disparo é um turno relendo a conversa inteira).
    if ($isAssistant && $eventName === 'PreToolUse' && ($refusal = cronRefusal($payload))) {
        echo json_encode(['hookSpecificOutput' => ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => $refusal]]);
        exit(0);
    }

    $body = match ($eventName) {
        'UserPromptSubmit' => buildRunningEvent($payload),
        'PreToolUse' => buildPreToolUseEvent($payload, $cwd),
        'PostToolUse' => buildPostToolUseEvent($payload),
        'Notification' => buildNotificationEvent($payload),
        'SessionEnd' => buildIdleEvent(),
        'Stop' => buildStopEvent($cwd, $payload),
        'PermissionRequest' => ['status' => 'needs_input'],
        default => null,
    };

    if ($body === null) {
        exit(0); // event we don't care about — nothing to report
    }

    // Crons do assistente: o Cockpit acompanha (dock, aviso de tarefa) pra
    // nenhum ficar órfão disparando até expirar.
    if ($isAssistant && $eventName === 'PostToolUse' && ($cron = cronEvent($payload))) {
        $body['cron'] = $cron;
    }

    // Qual evento gerou o status: o dock do assistente sabe quando começa um turno.
    $body['hook_event'] = $eventName;

    // Debug/tests: print what would be posted instead of posting it.
    if (getenv('COCKPIT_HOOK_DRY_RUN')) {
        echo json_encode(['project_path' => $projectPath, 'session_id' => $sessionId, ...$body]);
        exit(0);
    }

    $token = getenv('COCKPIT_HOOK_TOKEN') ?: (is_readable(TOKEN_FILE) ? trim(file_get_contents(TOKEN_FILE)) : null);

    if (! $token) {
        fwrite(STDERR, "cockpit-hook: no COCKPIT_HOOK_TOKEN, skipping.\n");
        exit(0);
    }

    $inContainer = getenv('COCKPIT_IN_CONTAINER') === '1';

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

    if ($inContainer && ($kind = approvalKind($eventName, $payload))) {
        $output = waitForApproval($token, $projectPath, $kind, $payload);
        if ($output !== null) {
            echo json_encode($output);
        }
    } elseif ($inContainer && $eventName === 'PostToolUse') {
        // Rodou: se havia pedido igual no modal, foi respondido no terminal.
        apiRequest('POST', '/approvals/resolve', $token, [
            'project_path' => $projectPath,
            'tool_name' => (string) ($payload['tool_name'] ?? ''),
            'tool_input' => (object) ($payload['tool_input'] ?? []),
        ], 3);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'cockpit-hook: '.$e->getMessage()."\n");
}

exit(0);

/** Motivo pra recusar o CronCreate, ou null. */
function cronRefusal(array $payload): ?string
{
    if (($payload['tool_name'] ?? null) !== 'CronCreate') {
        return null;
    }

    $input = (array) ($payload['tool_input'] ?? []);
    if (($input['recurring'] ?? true) === false) {
        return null;
    }

    $minutes = cronInterval((string) ($input['cron'] ?? ''));
    if ($minutes === null || $minutes >= CRON_MIN_MINUTES) {
        return null;
    }

    return 'Agendamento recorrente a cada '.$minutes.' min é frequente demais: cada disparo é um turno inteiro. O mínimo é '.CRON_MIN_MINUTES.' min. '
        .'Pra saber quando uma tarefa termina não agende nada: os avisos do Cockpit chegam sozinhos.';
}

/**
 * Menor intervalo entre dois disparos de uma expressão cron de 5 campos,
 * em minutos. null = não sei ler (não bloqueia).
 */
function cronInterval(string $cron): ?int
{
    $fields = preg_split('/\s+/', trim($cron));
    if (count($fields) !== 5) {
        return null;
    }

    $minutes = cronValues($fields[0], 0, 59);
    $hours = cronValues($fields[1], 0, 23);
    if ($minutes === null || $hours === null) {
        return null;
    }

    // Mais de um minuto por hora: o intervalo é entre esses minutos.
    if (count($minutes) > 1) {
        return cronGap($minutes, 60);
    }

    // Um minuto por hora: o intervalo é entre as horas.
    return cronGap($hours, 24) * 60;
}

/** Valores de um campo cron: *, N, a-b, lista e passo (/N). null = não sei ler. */
function cronValues(string $field, int $min, int $max): ?array
{
    $values = [];

    foreach (explode(',', $field) as $part) {
        if (! preg_match('/^(\*|\d+(?:-\d+)?)(?:\/(\d+))?$/', $part, $m)) {
            return null;
        }

        if ($m[1] === '*') {
            [$from, $to] = [$min, $max];
        } elseif (str_contains($m[1], '-')) {
            [$from, $to] = array_map('intval', explode('-', $m[1]));
        } else {
            // "5" é só o 5; "5/15" é do 5 até o fim, de 15 em 15.
            $from = (int) $m[1];
            $to = isset($m[2]) ? $max : $from;
        }
        $step = max(1, (int) ($m[2] ?? 1));

        for ($v = $from; $v <= $to; $v += $step) {
            $values[] = $v;
        }
    }

    $values = array_values(array_unique($values));
    sort($values);

    return $values === [] ? null : $values;
}

/** Menor distância entre valores consecutivos, dando a volta no ciclo. */
function cronGap(array $values, int $cycle): int
{
    $gap = $cycle - end($values) + $values[0];

    for ($i = 1; $i < count($values); $i++) {
        $gap = min($gap, $values[$i] - $values[$i - 1]);
    }

    return $gap;
}

/** Cron criado ou apagado pelo assistente, pro Cockpit acompanhar; null = outra ferramenta ou falhou. */
function cronEvent(array $payload): ?array
{
    $tool = $payload['tool_name'] ?? null;
    $input = (array) ($payload['tool_input'] ?? []);
    $response = (array) ($payload['tool_response'] ?? []);
    $id = $response['id'] ?? ($tool === 'CronDelete' ? ($input['id'] ?? null) : null);

    if (! is_string($id) || $id === '') {
        return null;
    }

    return match ($tool) {
        'CronCreate' => [
            'action' => 'created',
            'id' => $id,
            'cron' => (string) ($input['cron'] ?? ''),
            'prompt' => mb_substr((string) ($input['prompt'] ?? ''), 0, 2000),
            'recurring' => (bool) ($response['recurring'] ?? $input['recurring'] ?? true),
            'human' => isset($response['humanSchedule']) ? (string) $response['humanSchedule'] : null,
            'next_fire_at' => isset($response['nextFireAt']) ? (int) $response['nextFireAt'] : null,
        ],
        'CronDelete' => ['action' => 'deleted', 'id' => $id],
        default => null,
    };
}

function buildRunningEvent(array $payload): array
{
    $prompt = trim((string) ($payload['prompt'] ?? ''));

    return [
        'status' => 'running',
        'summary' => $prompt !== '' ? mb_substr($prompt, 0, 500) : null,
        'activity' => 'Pensando…',
    ];
}

function buildPreToolUseEvent(array $payload, string $cwd = ''): array
{
    $tool = (string) ($payload['tool_name'] ?? '');

    if ($tool === 'AskUserQuestion' || $tool === 'ExitPlanMode') {
        return ['status' => 'needs_input'];
    }

    $event = ['status' => 'running', 'activity' => describeTool($tool)];

    // Só o terminal do assistente (marcador que o AssistantWorkspace cria):
    // o dock mostra cada passo, com o que ele escreveu e pensou antes.
    if ($cwd !== '' && is_file(rtrim($cwd, '/').'/'.ASSISTANT_MARKER)) {
        $event['step'] = [
            'tool' => $tool,
            'input' => clipInput((array) ($payload['tool_input'] ?? [])),
            ...currentTurnNotes($payload['transcript_path'] ?? null),
        ];
    }

    return $event;
}

/** Entrada da ferramenta sem textos gigantes (instrução, conteúdo de arquivo). */
function clipInput(array $input): array
{
    $out = [];

    foreach (array_slice($input, 0, 20, true) as $key => $value) {
        $out[$key] = match (true) {
            is_string($value) => mb_strlen($value) > 2000 ? mb_substr($value, 0, 2000).'…' : $value,
            is_scalar($value), $value === null => $value,
            default => strlen((string) json_encode($value)) <= 2000 ? $value : array_slice((array) $value, 0, 30),
        };
    }

    return $out;
}

/**
 * O último texto (narração) e o último raciocínio do turno atual, lidos do
 * fim do transcript. O turno começa no último prompt de verdade do usuário
 * (resultado de ferramenta também chega como "user", mas não conta).
 *
 * @return array{narration: ?string, thinking: ?string}
 */
function currentTurnNotes(?string $path): array
{
    $notes = ['narration' => null, 'thinking' => null];

    if (! $path || ! is_readable($path)) {
        return $notes;
    }

    $handle = fopen($path, 'rb');
    fseek($handle, max(0, filesize($path) - 256 * 1024));
    $tail = stream_get_contents($handle) ?: '';
    fclose($handle);

    foreach (array_reverse(explode("\n", $tail)) as $line) {
        $entry = json_decode($line, true);
        $type = $entry['type'] ?? null;
        $content = $entry['message']['content'] ?? null;

        if ($type === 'user') {
            $onlyToolResults = is_array($content) && $content !== []
                && array_filter($content, fn ($block) => ($block['type'] ?? null) !== 'tool_result') === [];

            if (! $onlyToolResults) {
                break;
            }

            continue;
        }

        if ($type !== 'assistant' || ! is_array($content)) {
            continue;
        }

        foreach (array_reverse($content) as $block) {
            $kind = $block['type'] ?? null;
            $key = match ($kind) {
                'text' => 'narration',
                'thinking' => 'thinking',
                default => null,
            };
            $text = $key === null ? '' : trim((string) ($block[$kind] ?? ''));

            if ($text !== '') {
                $notes[$key] ??= mb_substr($text, 0, $key === 'narration' ? 1000 : 2000);
            }
        }

        if ($notes['narration'] !== null && $notes['thinking'] !== null) {
            break;
        }
    }

    return $notes;
}

/** Estado curto do que o Claude está fazendo — sem detalhe (comando, arquivo). */
function describeTool(string $tool): string
{
    return match ($tool) {
        'Read', 'Glob' => 'Lendo o código',
        'Grep' => 'Buscando no código',
        'Edit', 'MultiEdit', 'NotebookEdit', 'Write' => 'Editando',
        'Bash' => 'Rodando comando',
        'WebFetch', 'WebSearch' => 'Pesquisando',
        'Task', 'Agent' => 'Com subagente',
        'TodoWrite' => 'Planejando',
        default => str_starts_with($tool, 'mcp__') ? describeMcpTool($tool) : 'Trabalhando',
    };
}

/** mcp__projects__ver_terminal → "Usando projects · ver terminal". */
function describeMcpTool(string $tool): string
{
    $parts = explode('__', $tool, 3);
    $name = str_replace('_', ' ', $parts[2] ?? '');

    return 'Usando '.($parts[1] ?? '').($name !== '' ? " · {$name}" : '');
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

function buildStopEvent(string $cwd, array $payload = []): array
{
    return array_filter([
        'status' => 'awaiting_review',
        'files_changed' => gitChangedFiles($cwd),
        'last_message' => lastAssistantMessage($payload),
        'context_tokens' => contextTokens($payload['transcript_path'] ?? null),
    ], fn ($value) => $value !== null);
}

/**
 * Tamanho da conversa: o que a última resposta do assistente releu
 * (entrada + cache gravado + cache lido). Cada turno custa isso, então o
 * Cockpit mostra e avisa quando cresce. Subagente (sidechain) e resposta
 * sintética (aviso de limite, sem uso) não contam.
 */
function contextTokens(?string $path): ?int
{
    if (! $path || ! is_readable($path)) {
        return null;
    }

    $handle = fopen($path, 'rb');
    fseek($handle, max(0, filesize($path) - 512 * 1024));
    $tail = stream_get_contents($handle) ?: '';
    fclose($handle);

    foreach (array_reverse(explode("\n", $tail)) as $line) {
        $entry = json_decode($line, true);

        if (($entry['type'] ?? null) !== 'assistant' || ($entry['isSidechain'] ?? false) || ($entry['message']['model'] ?? null) === '<synthetic>') {
            continue;
        }

        $usage = $entry['message']['usage'] ?? null;

        if (is_array($usage)) {
            return (int) (($usage['input_tokens'] ?? 0) + ($usage['cache_creation_input_tokens'] ?? 0) + ($usage['cache_read_input_tokens'] ?? 0));
        }
    }

    return null;
}

/**
 * What Claude said at the end of the turn — read by the voice assistant
 * ("what did project X do?") and spoken when the session IS the
 * assistant. Newer Claude Code sends it in the Stop payload; otherwise
 * the last assistant text block in the transcript (JSONL) is used.
 */
function lastAssistantMessage(array $payload): ?string
{
    $message = $payload['last_assistant_message'] ?? null;

    if (! is_string($message) || trim($message) === '') {
        $message = lastAssistantMessageFromTranscript($payload['transcript_path'] ?? null);
    }

    if ($message === null || trim($message) === '') {
        return null;
    }

    // Inteira: resposta de tarefa do assistente pode ser documentação longa.
    return mb_substr(trim($message), 0, 200000);
}

function lastAssistantMessageFromTranscript(?string $path): ?string
{
    if (! $path || ! is_readable($path)) {
        return null;
    }

    // Only the tail: transcripts grow to many MB over a long session.
    $handle = fopen($path, 'rb');
    $size = filesize($path);
    fseek($handle, max(0, $size - 512 * 1024));
    $tail = stream_get_contents($handle) ?: '';
    fclose($handle);

    foreach (array_reverse(explode("\n", $tail)) as $line) {
        $entry = json_decode($line, true);

        // Chegou no prompt deste turno sem achar texto: o turno não teve
        // resposta em texto (só ferramenta). Seguir voltando pegaria a
        // resposta do turno anterior, e ela iria de novo pro canal.
        if (isTurnPrompt($entry)) {
            return null;
        }

        if (($entry['type'] ?? null) !== 'assistant') {
            continue;
        }

        $content = $entry['message']['content'] ?? null;

        if (is_string($content) && trim($content) !== '') {
            return $content;
        }

        $texts = array_column(array_filter((array) $content, fn ($block) => ($block['type'] ?? null) === 'text'), 'text');

        if ($texts !== []) {
            return implode("\n", $texts);
        }
    }

    return null;
}

/** Mensagem do usuário que abriu um turno (não resultado de ferramenta nem meta). */
function isTurnPrompt(?array $entry): bool
{
    if (($entry['type'] ?? null) !== 'user' || ($entry['isMeta'] ?? false) || ($entry['isSidechain'] ?? false)) {
        return false;
    }

    $content = $entry['message']['content'] ?? null;

    return is_string($content)
        ? trim($content) !== ''
        : array_filter((array) $content, fn ($block) => ($block['type'] ?? null) === 'text') !== [];
}

function gitChangedFiles(string $cwd): array
{
    $cmd = 'git -C '.escapeshellarg($cwd).' diff --name-only HEAD 2>/dev/null';
    $output = shell_exec($cmd) ?: '';

    return array_values(array_filter(array_map('trim', explode("\n", $output))));
}

/** permission | question | plan — ou null se o evento não espera o usuário. */
function approvalKind(string $eventName, array $payload): ?string
{
    if ($eventName === 'PermissionRequest') {
        return 'permission';
    }

    if ($eventName === 'PreToolUse') {
        return match ($payload['tool_name'] ?? null) {
            'AskUserQuestion' => 'question',
            'ExitPlanMode' => 'plan',
            default => null,
        };
    }

    return null;
}

/**
 * Cria o pedido e espera a resposta do modal (1s por consulta, até 590s —
 * o Claude Code dá 600s a este hook). Devolve o JSON pro Claude Code, ou
 * null: sem resposta/sem Cockpit/"responder no terminal" → o terminal
 * pergunta como sempre.
 */
function waitForApproval(string $token, string $projectPath, string $kind, array $payload): ?array
{
    $created = apiRequest('POST', '/approvals', $token, [
        'project_path' => $projectPath,
        'kind' => $kind,
        'tool_name' => (string) ($payload['tool_name'] ?? ''),
        'payload' => (object) array_filter([
            'tool_input' => $payload['tool_input'] ?? null,
            'permission_suggestions' => $payload['permission_suggestions'] ?? null,
        ], fn ($v) => $v !== null),
    ], 5);

    $id = $created['id'] ?? null;
    if (! $id) {
        return null;
    }

    $deadline = time() + (int) (getenv('COCKPIT_APPROVAL_WAIT') ?: 590);
    while (time() < $deadline) {
        sleep(1);
        $state = apiRequest('GET', "/approvals/{$id}", $token, null, 5);
        $status = $state['status'] ?? null;

        if ($status === 'answered') {
            return $state['hook_output'] ?? null;
        }
        if ($status !== null && $status !== 'pending') {
            return null; // cancelado/expirado
        }
    }

    apiRequest('POST', "/approvals/{$id}/expire", $token, [], 3);

    return null;
}

/** JSON na API do Cockpit (mesma base do COCKPIT_URL). Falha = null. */
function apiRequest(string $method, string $path, string $token, ?array $body, int $timeout): ?array
{
    $url = preg_replace('~/agent-events$~', '', COCKPIT_URL).$path;
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer '.$token],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 2,
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    curl_close($ch);

    return is_string($response) ? (json_decode($response, true) ?: null) : null;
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
