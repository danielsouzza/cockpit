<?php

use App\Domain\Projects\Services\ProjectOnboardingService;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-hooks-'.uniqid();
    File::ensureDirectoryExists($this->dir.'/.claude');
    $this->file = $this->dir.'/.claude/settings.json';
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('adds hooks keeping empty objects and user settings', function () {
    file_put_contents($this->file, '{"env": {}, "permissions": {"allow": ["Bash"]}}');

    app(ProjectOnboardingService::class)->installHooks($this->dir);

    $json = file_get_contents($this->file);
    expect($json)->toContain('"env": {}')
        ->and(json_decode($json, true)['permissions']['allow'])->toBe(['Bash'])
        ->and(array_keys(json_decode($json, true)['hooks']))->toEqualCanonicalizing(['UserPromptSubmit', 'SessionEnd', 'PreToolUse', 'PostToolUse', 'Notification', 'Stop', 'PermissionRequest'])
        ->and(json_decode($json, true)['hooks']['PreToolUse'][0]['matcher'])->toBe('');
});

it('does not rewrite the file when hooks are already there', function () {
    app(ProjectOnboardingService::class)->installHooks($this->dir);
    file_put_contents($this->file, file_get_contents($this->file)."\n");
    $before = file_get_contents($this->file);

    app(ProjectOnboardingService::class)->installHooks($this->dir);

    expect(file_get_contents($this->file))->toBe($before);
});

it('refuses to overwrite invalid json', function () {
    file_put_contents($this->file, '{"env": {},}');

    expect(fn () => app(ProjectOnboardingService::class)->installHooks($this->dir))->toThrow(RuntimeException::class);
    expect(file_get_contents($this->file))->toBe('{"env": {},}');
});

it('atualiza o matcher antigo do PreToolUse pra todas as ferramentas', function () {
    $hook = ['type' => 'command', 'command' => 'php /x/scripts/cockpit-hook.php'];
    file_put_contents($this->file, json_encode(['hooks' => ['PreToolUse' => [['matcher' => 'AskUserQuestion', 'hooks' => [$hook]]]]]));

    app(ProjectOnboardingService::class)->installHooks($this->dir);

    $pre = json_decode(file_get_contents($this->file), true)['hooks']['PreToolUse'];
    expect($pre)->toHaveCount(1)->and($pre[0]['matcher'])->toBe('');
});

it('registra o PermissionRequest e dá 600s aos hooks que esperam uma decisão no Cockpit', function () {
    app(ProjectOnboardingService::class)->installHooks($this->dir);

    $hooks = json_decode(file_get_contents($this->file), true)['hooks'];

    expect($hooks)->toHaveKey('PermissionRequest')
        ->and($hooks['PermissionRequest'][0]['hooks'][0]['timeout'])->toBe(600)
        ->and($hooks['PreToolUse'][0]['hooks'][0]['timeout'])->toBe(600)
        ->and($hooks['Stop'][0]['hooks'][0])->not->toHaveKey('timeout');
});

it('atualiza o hook antigo do PreToolUse para esperar 600s', function () {
    file_put_contents($this->file, json_encode(['hooks' => ['PreToolUse' => [['matcher' => '', 'hooks' => [['type' => 'command', 'command' => 'php /x/scripts/cockpit-hook.php']]]]]]));

    app(ProjectOnboardingService::class)->installHooks($this->dir);

    expect(json_decode(file_get_contents($this->file), true)['hooks']['PreToolUse'][0]['hooks'][0]['timeout'])->toBe(600);
});
