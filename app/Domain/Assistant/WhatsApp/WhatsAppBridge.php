<?php

namespace App\Domain\Assistant\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cliente do container `whatsapp` (whatsapp/ na raiz). O estado da
 * conversa (ligada ou não) e a sessão do WhatsApp moram lá; aqui só se
 * pergunta e se repassa. Sem `cockpit.whatsapp.url`, o canal não existe.
 */
class WhatsAppBridge
{
    public function enabled(): bool
    {
        return filled(config('cockpit.whatsapp.url'));
    }

    /**
     * @return array{state: string, qr?: ?string, number?: ?string, active?: bool}
     */
    public function status(): array
    {
        if (! $this->enabled()) {
            return ['state' => 'unavailable'];
        }

        try {
            $response = $this->http()->get('/status');
        } catch (Throwable) {
            return ['state' => 'unavailable'];
        }

        return $response->successful() ? $response->json() : ['state' => 'unavailable'];
    }

    /**
     * connect, logout, conversation: true se o bridge aceitou.
     *
     * @param  array<string, mixed>  $body
     */
    public function command(string $command, array $body = []): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        try {
            return $this->http()->post("/{$command}", $body)->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Resposta do assistente; o bridge descarta se a conversa estiver desligada.
     */
    public function reply(string $text): void
    {
        $this->command('reply', ['text' => $text]);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('cockpit.whatsapp.url'), '/'))
            ->withToken((string) config('cockpit.hook_token'))
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout(10);
    }
}
