<?php

use App\Models\Skill;

it('manages skills and loads instructions only for the selected skill', function () {
    $skill = [
        'name' => 'Revisar acessibilidade',
        'description' => 'Audita melhorias em uma tela.',
        'instructions' => 'Verifique navegação por teclado e foco.',
    ];

    $this->post(route('skills.store'), $skill)->assertRedirect(route('skills.index'));
    $id = Skill::where('name', $skill['name'])->sole()->id;

    $this->get(route('skills.index'))->assertInertia(fn ($page) => $page->component('Skills'));
    $this->getJson(route('skills.catalog'))->assertOk()
        ->assertJsonFragment(['id' => $id, 'name' => $skill['name']])
        ->assertJsonMissingPath('0.instructions');
    $this->getJson(route('skills.show', $id))->assertOk()
        ->assertJsonPath('instructions', $skill['instructions']);

    $skill['instructions'] = 'Verifique também os rótulos.';
    $this->put(route('skills.update', $id), $skill)->assertRedirect(route('skills.index'));
    $this->getJson(route('skills.show', $id))->assertJsonPath('instructions', $skill['instructions']);

    $this->delete(route('skills.destroy', $id))->assertRedirect(route('skills.index'));
    $this->getJson(route('skills.show', $id))->assertNotFound();
});

it('requires the hook token for the MCP catalog and detail', function () {
    config(['cockpit.hook_token' => 'test-token']);
    $id = Skill::where('name', 'Front-end')->sole()->id;

    $this->getJson('/api/skills')->assertUnauthorized();
    $this->getJson("/api/skills/{$id}")->assertUnauthorized();
    $this->withToken('test-token')->getJson('/api/skills')->assertOk()
        ->assertJsonMissingPath('0.instructions');
    $this->getJson("/api/skills/{$id}")->assertOk()
        ->assertJsonPath('name', 'Front-end')
        ->assertJsonStructure(['instructions']);
});

it('preserves long skill instructions up to the catalog limit', function () {
    $skill = ['name' => 'Longa', 'description' => 'Teste', 'instructions' => str_repeat('á', 100_000)];
    $this->post(route('skills.store'), $skill)->assertSessionHasNoErrors();
    $saved = Skill::where('name', 'Longa')->sole();
    expect($saved->instructions)->toBe($skill['instructions']);

    $skill['instructions'] .= 'x';
    $this->put(route('skills.update', $saved), $skill)->assertSessionHasErrors('instructions');
});
