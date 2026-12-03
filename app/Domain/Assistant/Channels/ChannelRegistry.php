<?php

namespace App\Domain\Assistant\Channels;

use App\Domain\Assistant\Channels\Contracts\AssistantChannel;
use App\Domain\Assistant\Channels\Contracts\HandlesApprovals;

/**
 * Os canais do assistente, registrados com a tag `assistant.channels` no
 * AppServiceProvider. Quem precisa de "todos os canais" ou "o canal X"
 * pede aqui, sem conhecer nenhum.
 */
class ChannelRegistry
{
    public const TAG = 'assistant.channels';

    /** @var array<string, AssistantChannel> */
    private array $channels = [];

    /** @param  iterable<AssistantChannel>  $channels */
    public function __construct(iterable $channels)
    {
        foreach ($channels as $channel) {
            $this->channels[$channel->key()] = $channel;
        }
    }

    /** @return array<string, AssistantChannel> */
    public function all(): array
    {
        return $this->channels;
    }

    public function get(string $key): ?AssistantChannel
    {
        return $this->channels[$key] ?? null;
    }

    /** @return array<int, AssistantChannel&HandlesApprovals> */
    public function withApprovals(): array
    {
        return array_values(array_filter($this->channels, fn ($c) => $c instanceof HandlesApprovals));
    }
}
