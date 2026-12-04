<?php

namespace App\Domain\Assistant\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
     * Resposta do assistente; $kind 'reply' ou 'notice'. O bridge descarta
     * com a conversa (ou, no aviso, os avisos) desligada.
     */
    public function reply(string $text, string $kind): void
    {
        // Uma segunda tentativa (o bridge reiniciando); sem ela e sem registro,
        // a resposta sumia sem rastro.
        if ($this->command('reply', ['text' => $text, 'kind' => $kind]) || $this->command('reply', ['text' => $text, 'kind' => $kind])) {
            return;
        }

        Log::warning('WhatsApp: resposta não entregue ao bridge.', ['kind' => $kind, 'chars' => mb_strlen($text)]);
    }

    /**
     * Contatos salvos (nomes que o WhatsApp sincronizou), pelo nome ou número.
     *
     * @return ?array<int, array{name: ?string, number: string, jid: string}> null = bridge fora do ar
     */
    public function contacts(string $query): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $response = $this->http()->get('/contacts', ['q' => $query]);
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? (array) $response->json('contacts') : null;
    }

    /**
     * Mensagem pra outra pessoa (o bridge digita antes e manda sem prefixo).
     *
     * @return ?array{sent: bool, error?: string, jid?: string, number?: string, name?: ?string} null = bridge fora do ar
     */
    public function send(string $to, string $text): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            // A fila do bridge pode ter mensagens antes desta, cada uma com a digitação.
            $response = $this->http()->timeout(60)->post('/send', ['to' => $to, 'text' => $text]);
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? $response->json() : null;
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
