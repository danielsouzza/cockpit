<?php

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\MergePermission;
use App\Models\Project;
use Illuminate\Support\Facades\File;

// Flag em Configurações: com ela ligada, os projetos podem rodar
// `gh pr merge` sem trava quando o usuário pede pelo assistente (regra
// permissions.allow no .claude/settings.json de cada projeto).
beforeEach(function () {
    $this->dirs = [];
    $this->make = function (string $slug, string $kind = Project::KIND_PROJECT) {
        $dir = sys_get_temp_dir().'/cockpit-merge-'.uniqid();
        File::ensureDirectoryExists($dir.'/.claude');
        $this->dirs[] = $dir;

        return Project::create(['name' => $slug, 'slug' => $slug, 'path' => $dir, 'kind' => $kind]);
    };
});

afterEach(fn () => array_map(fn ($d) => File::deleteDirectory($d), $this->dirs));

$allow = fn (Project $p) => json_decode((string) @file_get_contents($p->path.'/.claude/settings.json'), true)['permissions']['allow'] ?? [];

it('desligada por padrão; Configurações liga e desliga e grava já nos projetos, menos no assistente', function () use ($allow) {
    $mentor = ($this->make)('mentor');
    $outro = ($this->make)('outro');
    $assistente = ($this->make)('assistente', Project::KIND_ASSISTANT);
    expect(MergePermission::enabled())->toBeFalse();

    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'allow_merge' => true])->assertRedirect();

    expect(MergePermission::enabled())->toBeTrue()
        ->and($allow($mentor))->toBe([MergePermission::RULE])
        ->and($allow($outro))->toBe([MergePermission::RULE])
        ->and(file_exists($assistente->path.'/.claude/settings.json'))->toBeFalse();

    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'allow_merge' => false])->assertRedirect();

    expect(MergePermission::enabled())->toBeFalse()->and($allow($mentor))->toBe([]);
});

it('salvar sem mexer na flag não toca nos projetos', function () {
    $mentor = ($this->make)('mentor');

    $this->put(route('settings.assistant.update'), [
        'name' => AssistantWorkspace::name(),
        'allow_merge' => false,
        'auto_compaction' => false,
    ])->assertRedirect();

    expect(file_exists($mentor->path.'/.claude/settings.json'))->toBeFalse();
});

it('projeto com settings.json inválido não impede os outros', function () use ($allow) {
    $quebrado = ($this->make)('quebrado');
    file_put_contents($quebrado->path.'/.claude/settings.json', '{,}');
    $mentor = ($this->make)('mentor');

    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'allow_merge' => true])->assertRedirect();

    expect($allow($mentor))->toBe([MergePermission::RULE])
        ->and(file_get_contents($quebrado->path.'/.claude/settings.json'))->toBe('{,}');
});

it('a flag vai para a tela de Configurações', function () {
    MergePermission::setEnabled(true);

    $this->get(route('settings.index'))->assertInertia(fn ($page) => $page->where('assistant.allow_merge', true));
});

it('a persona anterior (a da main antes desta), sem edição, vira a nova, que fala do merge', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    mkdir($dir);
    $this->dirs[] = $dir;
    $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v5.md')));
    file_put_contents("{$dir}/CLAUDE.md", $old);

    app(AssistantWorkspace::class)->writePersonaIn($dir);

    expect(file_get_contents("{$dir}/CLAUDE.md"))->toContain('merge pelo assistente')->not->toBe($old)
        ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old);
});
