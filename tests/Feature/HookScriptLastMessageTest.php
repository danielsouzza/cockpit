<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * scripts/cockpit-hook.php roda como processo do `claude` — testado de
 * verdade, em modo dry-run (imprime o corpo em vez de postar).
 */
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-hook-'.uniqid();
    File::ensureDirectoryExists($this->dir);
    $this->run = fn (array $payload) => json_decode(
        Process::path($this->dir)
            ->env(['COCKPIT_HOOK_DRY_RUN' => '1'])
            ->input(json_encode(['cwd' => $this->dir, 'session_id' => 's1', ...$payload]))
            ->run(['php', base_path('scripts/cockpit-hook.php')])
            ->throw()
            ->output(),
        true,
    );
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('usa last_assistant_message do payload do Stop', function () {
    $body = ($this->run)(['hook_event_name' => 'Stop', 'last_assistant_message' => '  Pronto, corrigi.  ']);

    expect($body)->toMatchArray(['status' => 'awaiting_review', 'last_message' => 'Pronto, corrigi.']);
});

it('sem o campo, lê o último texto do assistente no transcript', function () {
    $transcript = $this->dir.'/t.jsonl';
    file_put_contents($transcript, implode("\n", [
        json_encode(['type' => 'user', 'message' => ['content' => 'oi']]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Resposta antiga']]]]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Bash'], ['type' => 'text', 'text' => 'Resposta nova']]]]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Read']]]]),
        '',
    ]));

    $body = ($this->run)(['hook_event_name' => 'Stop', 'transcript_path' => $transcript]);

    expect($body['last_message'])->toBe('Resposta nova');
});

it('sem nada pra ler, não manda o campo', function () {
    $body = ($this->run)(['hook_event_name' => 'Stop', 'transcript_path' => '/nao/existe.jsonl']);

    expect($body)->not->toHaveKey('last_message')
        ->and($body['status'])->toBe('awaiting_review');
});

describe('passos do assistente', function () {
    beforeEach(function () {
        $this->transcript = $this->dir.'/t.jsonl';
        file_put_contents($this->transcript, implode("\n", array_map('json_encode', [
            ['type' => 'user', 'message' => ['content' => 'primeiro pedido']],
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Narração de outro turno']]]],
            ['type' => 'user', 'message' => ['content' => [['type' => 'text', 'text' => 'manda o TechRios corrigir o login']]]],
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'thinking', 'thinking' => 'Primeiro vejo a lista.']]]],
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Vou ver os projetos.'], ['type' => 'tool_use', 'name' => 'mcp__projects__list_projects']]]],
            ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'content' => 'TechRios']]]],
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'mcp__projects__send_instruction']]]],
        ])));
        $this->pre = fn () => ($this->run)([
            'hook_event_name' => 'PreToolUse',
            'transcript_path' => $this->transcript,
            'tool_name' => 'mcp__projects__send_instruction',
            'tool_input' => ['project' => 'TechRios', 'instruction' => str_repeat('x', 3000)],
        ]);
    });

    it('na pasta do assistente, o PreToolUse leva a ferramenta, a entrada e a narração do turno atual', function () {
        touch($this->dir.'/.cockpit-assistant');

        $body = ($this->pre)();

        expect($body)->toMatchArray(['status' => 'running', 'activity' => 'Usando projects · send instruction', 'hook_event' => 'PreToolUse'])
            ->and($body['step']['tool'])->toBe('mcp__projects__send_instruction')
            ->and($body['step']['input']['project'])->toBe('TechRios')
            ->and(mb_strlen($body['step']['input']['instruction']))->toBeLessThanOrEqual(2001)
            ->and($body['step']['narration'])->toBe('Vou ver os projetos.')
            ->and($body['step']['thinking'])->toBe('Primeiro vejo a lista.');
    });

    it('turno sem narração não pega texto de turno anterior', function () {
        touch($this->dir.'/.cockpit-assistant');
        file_put_contents($this->transcript, implode("\n", array_map('json_encode', [
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Narração de outro turno']]]],
            ['type' => 'user', 'message' => ['content' => 'novo pedido']],
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Bash']]]],
        ])));

        $body = ($this->pre)();

        expect($body['step']['narration'])->toBeNull()->and($body['step']['thinking'])->toBeNull();
    });

    it('em projeto comum não manda passo', function () {
        expect(($this->pre)())->not->toHaveKey('step')->toHaveKey('hook_event', 'PreToolUse');
    });
});

it('pedido de permissão e plano marcam o projeto como esperando o usuário', function () {
    expect(($this->run)(['hook_event_name' => 'PermissionRequest', 'tool_name' => 'Bash']))->toMatchArray(['status' => 'needs_input'])
        ->and(($this->run)(['hook_event_name' => 'PreToolUse', 'tool_name' => 'ExitPlanMode']))->toMatchArray(['status' => 'needs_input']);
});

it('fora do container o hook nunca espera o modal; dentro, sem Cockpit no ar, desiste na hora', function () {
    $payload = json_encode(['cwd' => $this->dir, 'session_id' => 's1', 'hook_event_name' => 'PermissionRequest', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']]);
    $run = fn (array $env) => Process::path($this->dir)
        ->env(['COCKPIT_URL' => 'http://127.0.0.1:9/api/agent-events', 'COCKPIT_HOOK_TOKEN' => 'x', ...$env])
        ->timeout(20)->input($payload)->run(['php', base_path('scripts/cockpit-hook.php')]);

    $start = microtime(true);
    $host = $run([]);
    $container = $run(['COCKPIT_IN_CONTAINER' => '1']);

    expect($host->exitCode())->toBe(0)->and(trim($host->output()))->toBe('')
        ->and($container->exitCode())->toBe(0)->and(trim($container->output()))->toBe('')
        ->and(microtime(true) - $start)->toBeLessThan(15);
});

it('o fim de turno leva o tamanho da conversa: o uso da última resposta do assistente', function () {
    $transcript = $this->dir.'/t.jsonl';
    file_put_contents($transcript, implode("\n", [
        json_encode(['type' => 'assistant', 'message' => ['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1, 'cache_creation_input_tokens' => 10, 'cache_read_input_tokens' => 100], 'content' => [['type' => 'text', 'text' => 'velha']]]]),
        json_encode(['type' => 'assistant', 'message' => ['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 3, 'cache_creation_input_tokens' => 2000, 'cache_read_input_tokens' => 180000], 'content' => [['type' => 'text', 'text' => 'nova']]]]),
        json_encode(['type' => 'assistant', 'isSidechain' => true, 'message' => ['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 9, 'cache_read_input_tokens' => 9], 'content' => []]]),
        json_encode(['type' => 'assistant', 'message' => ['model' => '<synthetic>', 'usage' => ['input_tokens' => 0], 'content' => [['type' => 'text', 'text' => 'limite']]]]),
        '',
    ]));

    $body = ($this->run)(['hook_event_name' => 'Stop', 'last_assistant_message' => 'ok', 'transcript_path' => $transcript]);

    expect($body['context_tokens'])->toBe(182003);
});

it('sem transcript, sem tamanho', function () {
    $body = ($this->run)(['hook_event_name' => 'Stop', 'last_assistant_message' => 'ok']);

    expect($body)->not->toHaveKey('context_tokens');
});

it('turno sem texto (só ferramenta) não pega a resposta do turno anterior', function () {
    $transcript = $this->dir.'/t.jsonl';
    file_put_contents($transcript, implode("\n", [
        json_encode(['type' => 'user', 'message' => ['content' => '(Telegram) como está o Navegante?']]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Passou nos testes.']]]]),
        json_encode(['type' => 'user', 'message' => ['content' => [['type' => 'text', 'text' => '(Telegram) desliga os avisos']]]]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'mcp__projects__canal']]]]),
        json_encode(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'content' => 'ok']]]]),
        json_encode(['type' => 'user', 'isMeta' => true, 'message' => ['content' => 'lembrete do sistema']]),
        '',
    ]));

    $body = ($this->run)(['hook_event_name' => 'Stop', 'transcript_path' => $transcript]);

    expect($body)->not->toHaveKey('last_message');
});

it('resultado de ferramenta no meio do turno não corta a busca', function () {
    $transcript = $this->dir.'/t.jsonl';
    file_put_contents($transcript, implode("\n", [
        json_encode(['type' => 'user', 'message' => ['content' => 'oi']]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Olhei o terminal.']]]]),
        json_encode(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'content' => 'tela']]]]),
        json_encode(['type' => 'user', 'isSidechain' => true, 'message' => ['content' => 'subagente']]),
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Read']]]]),
        '',
    ]));

    $body = ($this->run)(['hook_event_name' => 'Stop', 'transcript_path' => $transcript]);

    expect($body['last_message'])->toBe('Olhei o terminal.');
});
