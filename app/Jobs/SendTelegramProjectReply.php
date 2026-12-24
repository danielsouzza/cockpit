<?php

namespace App\Jobs;

use App\Domain\Assistant\Telegram\TelegramChannel;
use App\Domain\Assistant\Telegram\TelegramSettings;
use App\Domain\Assistant\Telegram\TelegramTopics;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendTelegramProjectReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $key, public int $project, public int $thread, public string $text) {}

    public function handle(TelegramSettings $settings, TelegramTopics $topics): void
    {
        if (! $settings->conversationOn() || $this->key !== $topics->key() || $topics->project($this->thread)?->id !== $this->project) {
            return;
        }

        $api = $settings->api();
        foreach (TelegramChannel::chunks($this->text) as $chunk) {
            $api->sendMessage($settings->chat()['id'], $chunk, thread: $this->thread);
        }
    }
}
