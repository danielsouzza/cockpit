<?php

use App\Models\Project;

it('renomeia só o nome de exibição do projeto', function () {
    $project = Project::create(['name' => 'acme-shop', 'slug' => 'acme-shop', 'path' => '/tmp/acme-shop']);

    $this
        ->patch(route('projects.update', $project), ['name' => '  Acme Shop  '])
        ->assertRedirect();

    expect($project->fresh())
        ->name->toBe('Acme Shop')
        ->slug->toBe('acme-shop')
        ->path->toBe('/tmp/acme-shop');
});

it('exige um nome', function () {
    $project = Project::create(['name' => 'crm', 'slug' => 'crm', 'path' => '/tmp/crm']);

    $this
        ->patch(route('projects.update', $project), ['name' => ''])
        ->assertSessionHasErrors('name');

    expect($project->fresh()->name)->toBe('crm');
});
