<?php

use App\Domain\Assistant\AssistantWorkspace;
use Illuminate\Support\Facades\File;

// A persona do assistente: quem tem uma versão anterior sem edição recebe
// a nova (senão as regras e ferramentas novas nunca chegam), a editada
// fica, e trocar o nome mexe só no nome.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.assistant.dir' => $this->dir, 'cockpit.assistant.name' => 'Atlas']);
    File::ensureDirectoryExists($this->dir);
    $this->render = fn (string $file, string $name = 'Atlas') => str_replace('{{name}}', $name, file_get_contents(resource_path("assistant/{$file}")));
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('toda versão já publicada, sem edição, vira a atual (com cópia da antiga)', function (string $version) {
    file_put_contents($this->dir.'/CLAUDE.md', ($this->render)($version));

    app(AssistantWorkspace::class)->writePersonaIn($this->dir);

    expect(file_get_contents($this->dir.'/CLAUDE.md'))->toBe(($this->render)('CLAUDE.md'))
        ->and(file_get_contents($this->dir.'/CLAUDE.md.bak'))->toBe(($this->render)($version));
})->with(['CLAUDE.v0.md', 'CLAUDE.v1.md', 'CLAUDE.v2.md', 'CLAUDE.v3.md', 'CLAUDE.v4.md', 'CLAUDE.v5.md']);

it('as versões guardadas são as que estiveram no repositório, e a atual é nova', function () {
    $versions = collect(['v0', 'v1', 'v2', 'v3', 'v4', 'v5'])->map(fn ($v) => md5_file(resource_path("assistant/CLAUDE.{$v}.md")));

    expect($versions->unique())->toHaveCount(6)
        ->and($versions)->not->toContain(md5_file(resource_path('assistant/CLAUDE.md')));
});

it('editada à mão: não mexe', function () {
    file_put_contents($this->dir.'/CLAUDE.md', ($this->render)('CLAUDE.v5.md')."\nMinha regra.");

    app(AssistantWorkspace::class)->writePersonaIn($this->dir);

    expect(file_get_contents($this->dir.'/CLAUDE.md'))->toEndWith('Minha regra.');
});

it('trocar o nome mexe só no nome: "Cockpit" não apaga a marca [Cockpit] dos avisos', function () {
    config(['cockpit.assistant.name' => 'Cockpit']);
    app(AssistantWorkspace::class)->ensure();
    $before = file_get_contents($this->dir.'/CLAUDE.md');

    app(AssistantWorkspace::class)->rename('Jarvis');

    $after = file_get_contents($this->dir.'/CLAUDE.md');
    expect($after)->toStartWith("# Jarvis\n")
        ->toContain('Você é Jarvis,')
        ->toContain('[Cockpit]')
        ->and(substr_count($after, 'Cockpit'))->toBe(substr_count($before, 'Cockpit') - 2);
});

it('persona escrita com um nome antigo (sem o nome salvo): troca o nome que está nela', function () {
    file_put_contents($this->dir.'/CLAUDE.md', ($this->render)('CLAUDE.md', 'Cockpit'));

    app(AssistantWorkspace::class)->rename('Jarvis');

    expect(file_get_contents($this->dir.'/CLAUDE.md'))->toStartWith("# Jarvis\n")->toContain('Você é Jarvis,')->toContain('[Cockpit]');
});

it('"Claude" pra outro nome não vira "Outro Code"', function () {
    config(['cockpit.assistant.name' => 'Claude']);
    app(AssistantWorkspace::class)->ensure();

    app(AssistantWorkspace::class)->rename('Atena');

    expect(file_get_contents($this->dir.'/CLAUDE.md'))->toContain('Claude Code')->not->toContain('Atena Code');
});

it('persona atual: sem checagem agendada, repasse pelo id da tarefa, decisão do usuário', function () {
    $persona = file_get_contents(resource_path('assistant/CLAUDE.md'));

    expect($persona)->toContain('com_resposta_da_tarefa')
        ->toContain('chegam sozinhos')
        ->toContain('open_task')
        ->not->toContain('Sempre chame `list_projects`')
        ->not->toContain('completo, sem cortar');
});
