<?php

use App\Models\Project;
use App\Models\WorkspacePane;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Process::fake();
});

function project(string $slug): Project
{
    return Project::create(['name' => $slug, 'slug' => $slug, 'path' => "/tmp/{$slug}"]);
}

it('renderiza a tela com os quadros na ordem da fila', function () {
    $a = WorkspacePane::create(['project_id' => project('a')->id, 'position' => 1, 'x' => 6, 'y' => 0, 'width' => 6, 'height' => 4]);
    $b = WorkspacePane::create(['project_id' => project('b')->id, 'position' => 0, 'x' => 0, 'y' => 0, 'width' => 6, 'height' => 4]);

    $this->get(route('workspace'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Workspace')
        ->has('panes', 2)
        ->where('panes.0.id', $b->id)
        ->where('panes.1.x', 6)
        ->where('panes.1.agentSession', null));
});

it('salva o layout inteiro: cria, atualiza, reordena e tira quem não veio', function () {
    [$a, $b, $c] = [project('a'), project('b'), project('c')];
    WorkspacePane::create(['project_id' => $a->id, 'position' => 0]);
    WorkspacePane::create(['project_id' => $c->id, 'position' => 1]);

    $this->put(route('workspace.update'), ['panes' => [
        ['project_id' => $b->id, 'x' => 0, 'y' => 0, 'w' => 8, 'h' => 4, 'pinned' => true],
        ['project_id' => $a->id, 'x' => 8, 'y' => 0, 'w' => 4, 'h' => 4],
    ]])->assertRedirect()->assertSessionHasNoErrors();

    $panes = WorkspacePane::orderBy('position')->get();
    expect($panes->pluck('project_id')->all())->toBe([$b->id, $a->id])
        ->and($panes[0]->only(['x', 'y', 'width', 'height', 'pinned']))->toBe(['x' => 0, 'y' => 0, 'width' => 8, 'height' => 4, 'pinned' => true])
        ->and($panes[1]->x)->toBe(8);
});

it('recusa quadro fora da grade', function () {
    $this->put(route('workspace.update'), ['panes' => [
        ['project_id' => project('a')->id, 'x' => 8, 'y' => 0, 'w' => 6, 'h' => 4],
    ]])->assertSessionHasErrors('panes.0');

    expect(WorkspacePane::count())->toBe(0);
});

it('esvazia o workspace com lista vazia', function () {
    WorkspacePane::create(['project_id' => project('a')->id]);

    $this->put(route('workspace.update'), ['panes' => []])->assertSessionHasNoErrors();

    expect(WorkspacePane::count())->toBe(0);
});

it('some do workspace quando o projeto é apagado', function () {
    $project = project('a');
    WorkspacePane::create(['project_id' => $project->id]);

    $project->delete();

    expect(WorkspacePane::count())->toBe(0);
});
