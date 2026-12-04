<?php

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\MergePermission;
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

// Flag "merge pelo assistente" (Configurações): o Cockpit põe e tira só a
// regra dele em permissions.allow; o resto do permissions é do usuário.
describe('merge pelo assistente', function () {
    $rule = 'Bash(gh pr merge:*)';

    it('ligada, acrescenta a regra uma vez e mantém o allow e o deny do usuário', function () use ($rule) {
        MergePermission::setEnabled(true);
        file_put_contents($this->file, json_encode(['permissions' => ['allow' => ['Bash(ls:*)'], 'deny' => ['WebFetch']]]));

        app(ProjectOnboardingService::class)->installHooks($this->dir);
        app(ProjectOnboardingService::class)->installHooks($this->dir);

        $perm = json_decode(file_get_contents($this->file), true)['permissions'];
        expect($perm['allow'])->toBe(['Bash(ls:*)', $rule])->and($perm['deny'])->toBe(['WebFetch']);
    });

    it('ligada, num settings.json sem permissions, cria só o allow', function () use ($rule) {
        MergePermission::setEnabled(true);

        app(ProjectOnboardingService::class)->installHooks($this->dir);

        expect(json_decode(file_get_contents($this->file), true)['permissions'])->toBe(['allow' => [$rule]]);
    });

    it('desligada, tira só a regra do Cockpit; allow vazio some', function () use ($rule) {
        file_put_contents($this->file, json_encode(['permissions' => ['allow' => ['Bash(ls:*)', $rule]]]));

        app(ProjectOnboardingService::class)->installHooks($this->dir);
        expect(json_decode(file_get_contents($this->file), true)['permissions']['allow'])->toBe(['Bash(ls:*)']);

        file_put_contents($this->file, json_encode(['permissions' => ['allow' => [$rule], 'deny' => ['X']]]));
        app(ProjectOnboardingService::class)->installHooks($this->dir);
        expect(json_decode(file_get_contents($this->file), true)['permissions'])->toBe(['deny' => ['X']]);

        file_put_contents($this->file, json_encode(['permissions' => ['allow' => [$rule]]]));
        app(ProjectOnboardingService::class)->installHooks($this->dir);
        expect(json_decode(file_get_contents($this->file), true))->not->toHaveKey('permissions');
    });

    it('com a regra já certa, não regrava o arquivo', function () {
        MergePermission::setEnabled(true);
        app(ProjectOnboardingService::class)->installHooks($this->dir);
        file_put_contents($this->file, file_get_contents($this->file)."\n");
        $before = file_get_contents($this->file);

        app(ProjectOnboardingService::class)->installHooks($this->dir);

        expect(file_get_contents($this->file))->toBe($before);
    });

    it('a pasta do assistente não ganha a regra', function () {
        MergePermission::setEnabled(true);
        touch($this->dir.'/'.AssistantWorkspace::MARKER);

        app(ProjectOnboardingService::class)->installHooks($this->dir);

        expect(json_decode(file_get_contents($this->file), true))->not->toHaveKey('permissions');
    });

    it('tirar o projeto do Cockpit tira a regra mesmo sem hook nenhum no arquivo', function () use ($rule) {
        $project = app(ProjectOnboardingService::class)->register('Y', 'y-'.uniqid(), $this->dir);
        file_put_contents($this->file, json_encode(['permissions' => ['allow' => [$rule, 'Bash(ls:*)']]]));

        app(ProjectOnboardingService::class)->offboard($project);

        expect(json_decode(file_get_contents($this->file), true))->toBe(['permissions' => ['allow' => ['Bash(ls:*)']]]);
    });

    it('tirar o projeto do Cockpit tira a regra junto com os hooks', function () {
        MergePermission::setEnabled(true);
        $project = app(ProjectOnboardingService::class)->register('X', 'x-'.uniqid(), $this->dir);
        $settings = json_decode(file_get_contents($this->file), true);
        $settings['permissions']['allow'][] = 'Bash(ls:*)';
        file_put_contents($this->file, json_encode($settings));

        app(ProjectOnboardingService::class)->offboard($project);

        expect(json_decode(file_get_contents($this->file), true))->toBe(['permissions' => ['allow' => ['Bash(ls:*)']]]);
    });
});
