<?php

namespace App\Domain\Assistant\WhatsApp;

use App\Domain\Assistant\Channels\Contracts\AssistantChannel;

/**
 * O WhatsApp como canal do assistente. Os interruptores (conversa e
 * avisos) e a sessão moram no bridge (whatsapp/); aqui só se repassa.
 */
class WhatsAppChannel implements AssistantChannel
{
    public function __construct(private readonly WhatsAppBridge $bridge) {}

    public function key(): string
    {
        return 'whatsapp';
    }

    public function label(): string
    {
        return 'WhatsApp';
    }

    public function deliver(string $text, string $kind): void
    {
        if ($this->bridge->enabled()) {
            $this->bridge->reply($text, $kind);
        }
    }

    public function toggle(?bool $conversation, ?bool $notices): bool
    {
        if ($conversation !== null && ! $this->bridge->command('conversation', ['active' => $conversation])) {
            return false;
        }

        return $notices === null || $this->bridge->command('notices', ['on' => $notices]);
    }

    public function summary(): array
    {
        $status = $this->bridge->status();

        return [
            'connected' => ($status['state'] ?? null) === 'connected',
            'conversation' => (bool) ($status['active'] ?? false),
            'notices' => ($status['notices'] ?? true) !== false,
        ];
    }
}
