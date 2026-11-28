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
        ->and(array_keys(json_decode($json, true)['hooks']))->toEqualCanonicalizing(['UserPromptSubmit', 'SessionEnd', 'PreToolUse', 'PostToolUse', 'Notification', 'Stop'])
        ->and(json_decode($json, true)['hooks']['PreToolUse'][0]['matcher'])->toBe('AskUserQuestion');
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
