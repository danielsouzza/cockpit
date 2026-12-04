<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Crons do assistente vistos pelo hook (scripts/cockpit-hook.php, em
 * dry-run): recorrente frequente demais é recusado antes de existir, e
 * criar/apagar vai pro Cockpit acompanhar (nada fica órfão).
 */
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-hook-cron-'.uniqid();
    File::ensureDirectoryExists($this->dir);
    touch($this->dir.'/.cockpit-assistant');
    $this->run = fn (array $payload, ?string $dir = null) => json_decode(
        Process::path($dir ?? $this->dir)
            ->env(['COCKPIT_HOOK_DRY_RUN' => '1'])
            ->input(json_encode(['cwd' => $dir ?? $this->dir, 'session_id' => 's1', ...$payload]))
            ->run(['php', base_path('scripts/cockpit-hook.php')])
            ->throw()
            ->output(),
        true,
    );
    $this->create = fn (string $cron, bool $recurring = true, ?string $dir = null) => ($this->run)([
        'hook_event_name' => 'PreToolUse',
        'tool_name' => 'CronCreate',
        'tool_input' => ['cron' => $cron, 'prompt' => 'Lembra o usuário da reunião', 'recurring' => $recurring],
    ], $dir);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function denied(?array $out): bool
{
    return ($out['hookSpecificOutput']['permissionDecision'] ?? null) === 'deny';
}

it('recorrente mais frequente que 10 min é recusado, dizendo por quê', function (string $cron) {
    $out = ($this->create)($cron);

    expect(denied($out))->toBeTrue()
        ->and($out['hookSpecificOutput']['permissionDecisionReason'])->toContain('10 min')->toContain('avisos');
})->with([
    '*/4 * * * *',
    '* * * * *',
    '0,5,10,15,20,25,30,35,40,45,50,55 * * * *',
    '*/9 9-18 * * 1-5',
    '1-59/2 * * * *',
    // do 5 em diante, de 4 em 4
    '5/4 * * * *',
    // 0 e 5: 5 min entre eles
    '0,5 * * * *',
    // 55 e o 0 da hora seguinte: 5 min dando a volta
    '0,55 * * * *',
]);

it('a cada 10 min ou mais, todo dia, ou numa hora fixa: passa', function (string $cron) {
    expect(denied(($this->create)($cron)))->toBeFalse();
})->with(['*/10 * * * *', '*/15 * * * *', '0 * * * *', '0 9 * * *', '30 8,18 * * 1-5', '0 9-18 * * *', '0 0 1 * *']);

it('uma vez só (não recorrente), mesmo com minuto curinga: passa', function () {
    expect(denied(($this->create)('*/2 * * * *', recurring: false)))->toBeFalse();
});

it('expressão que não sei ler: não bloqueia', function () {
    expect(denied(($this->create)('@hourly')))->toBeFalse();
});

it('fora do terminal do assistente, nem olha', function () {
    $project = sys_get_temp_dir().'/cockpit-hook-proj-'.uniqid();
    File::ensureDirectoryExists($project);

    expect(denied(($this->create)('*/2 * * * *', dir: $project)))->toBeFalse();
    File::deleteDirectory($project);
});

it('criado: o evento leva o cron com o id que o Claude Code devolveu', function () {
    $body = ($this->run)([
        'hook_event_name' => 'PostToolUse',
        'tool_name' => 'CronCreate',
        'tool_input' => ['cron' => '0 9 * * 1-5', 'prompt' => str_repeat('a', 3000), 'recurring' => true],
        'tool_response' => ['id' => 'job-1', 'humanSchedule' => 'dias úteis às 9h', 'recurring' => true, 'nextFireAt' => 1796500000000],
    ]);

    expect($body['cron'])->toMatchArray(['action' => 'created', 'id' => 'job-1', 'cron' => '0 9 * * 1-5', 'recurring' => true, 'human' => 'dias úteis às 9h', 'next_fire_at' => 1796500000000])
        ->and(mb_strlen($body['cron']['prompt']))->toBe(2000);
});

it('uma vez só: recurring falso vai junto', function () {
    $body = ($this->run)([
        'hook_event_name' => 'PostToolUse',
        'tool_name' => 'CronCreate',
        'tool_input' => ['cron' => '30 14 4 12 *', 'prompt' => 'Me lembra', 'recurring' => false],
        'tool_response' => ['id' => 'job-2', 'humanSchedule' => 'uma vez', 'recurring' => false],
    ]);

    expect($body['cron']['recurring'])->toBeFalse();
});

it('apagar sem id: nada vai pro Cockpit', function () {
    $body = ($this->run)(['hook_event_name' => 'PostToolUse', 'tool_name' => 'CronDelete', 'tool_input' => ['id' => ''], 'tool_response' => []]);

    expect($body)->not->toHaveKey('cron');
});

it('cron de um projeto (fora do terminal do assistente): não vai pro Cockpit', function () {
    $project = sys_get_temp_dir().'/cockpit-hook-proj-'.uniqid();
    File::ensureDirectoryExists($project);

    $body = ($this->run)(['hook_event_name' => 'PostToolUse', 'tool_name' => 'CronDelete', 'tool_input' => ['id' => 'job-1'], 'tool_response' => ['id' => 'job-1']], $project);

    expect($body)->not->toHaveKey('cron');
    File::deleteDirectory($project);
});

it('apagado: o evento leva o id', function () {
    $body = ($this->run)(['hook_event_name' => 'PostToolUse', 'tool_name' => 'CronDelete', 'tool_input' => ['id' => 'job-1'], 'tool_response' => ['id' => 'job-1']]);

    expect($body['cron'])->toBe(['action' => 'deleted', 'id' => 'job-1']);
});

it('criação sem id na resposta (falhou): nada vai pro Cockpit', function () {
    $body = ($this->run)(['hook_event_name' => 'PostToolUse', 'tool_name' => 'CronCreate', 'tool_input' => ['cron' => '0 9 * * *', 'prompt' => 'x'], 'tool_response' => []]);

    expect($body)->not->toHaveKey('cron');
});

it('outra ferramenta: sem cron no evento', function () {
    $body = ($this->run)(['hook_event_name' => 'PostToolUse', 'tool_name' => 'mcp__projects__list_projects', 'tool_input' => []]);

    expect($body)->not->toHaveKey('cron');
});
