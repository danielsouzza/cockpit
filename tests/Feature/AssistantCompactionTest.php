<?php

use App\Domain\Agents\ContextCompaction;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use App\Jobs\CompactSession;

it('persists the automatic compaction setting for assistant and project sessions', function () {
    expect(ContextCompaction::enabled())->toBeTrue();

    $this->put(route('settings.assistant.update'), [
        'name' => AssistantWorkspace::name(),
        'auto_compaction' => false,
    ])->assertRedirect();

    $this->get(route('settings.index'))
        ->assertInertia(fn ($page) => $page->where('assistant.auto_compaction', false));

    expect(ContextCompaction::forSession(true)['enabled'])->toBeFalse()
        ->and(ContextCompaction::forSession(false)['enabled'])->toBeFalse();

    $this->put(route('settings.assistant.update'), [
        'name' => AssistantWorkspace::name(),
        'auto_compaction' => true,
    ])->assertRedirect();

    expect(ContextCompaction::enabled())->toBeTrue();
});

it('skips a queued automatic compaction when the setting is disabled', function () {
    ContextCompaction::setEnabled(false);

    $dispatcher = Mockery::mock(DispatchSessionService::class);
    $dispatcher->shouldNotReceive('type');

    (new CompactSession(1))->handle($dispatcher);
});
