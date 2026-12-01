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
