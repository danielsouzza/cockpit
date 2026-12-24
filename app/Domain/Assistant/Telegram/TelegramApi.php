<?php

namespace App\Domain\Assistant\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente fino da Bot API do Telegram (https://core.telegram.org/bots/api),
 * só com o que o canal usa. Uma instância por token: TelegramApi::make().
 */
class TelegramApi
{
    private function __construct(private readonly string $token) {}

    public static function make(string $token): self
    {
        return new self($token);
    }

    /** @return array{id: int, username: string, first_name: string} */
    public function getMe(): array
    {
        return $this->call('getMe');
    }

    /**
     * Long polling: o Telegram segura a resposta até chegar update ou dar
     * $timeout segundos. A conexão sai daqui, então não precisa de URL pública.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUpdates(int $offset, int $timeout): array
    {
        return $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query'],
        ], $timeout + 10);
    }

    /** getUpdates não funciona com webhook ativo (409). */
    public function deleteWebhook(): void
    {
        $this->call('deleteWebhook');
    }

    /**
     * @param  array<int, array<int, array{0: string, 1: string}>>|null  $buttons  linhas de [rótulo, callback_data]
     * @return array<string, mixed> a mensagem enviada
     */
    public function sendMessage(int|string $chatId, string $text, ?array $buttons = null, ?int $thread = null): array
    {
        return $this->call('sendMessage', array_filter([
            'message_thread_id' => $thread,
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => $buttons ? $this->keyboard($buttons) : null,
            'link_preview_options' => ['is_disabled' => true],
        ]));
    }

    /** @param  array<int, array<int, array{0: string, 1: string}>>|null  $buttons  null tira os botões */
    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $buttons = null): void
    {
        $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'reply_markup' => $this->keyboard($buttons ?? []),
            'link_preview_options' => ['is_disabled' => true],
        ]);
    }

    /** O botão para de girar; $text aparece como aviso rápido. */
    public function answerCallbackQuery(string $id, ?string $text = null): void
    {
        $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $id, 'text' => $text]));
    }

    /** "digitando…" por ~5 s ou até a próxima mensagem. */
    public function sendChatAction(int|string $chatId, string $action = 'typing'): void
    {
        $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => $action]);
    }

    /** @param  array<int, array{command: string, description: string}>  $commands */
    public function setMyCommands(array $commands): void
    {
        $this->call('setMyCommands', ['commands' => $commands]);
    }

    /** Conteúdo de um arquivo (nota de voz). A Bot API baixa até 20 MB. */
    public function downloadFile(string $fileId): string
    {
        $path = $this->call('getFile', ['file_id' => $fileId])['file_path'] ?? throw new TelegramException('Arquivo sem caminho.');

        try {
            $response = Http::timeout(60)->get("{$this->base()}/file/bot{$this->token}/{$path}");
        } catch (ConnectionException $e) {
            throw new TelegramException('Telegram fora do ar: '.$e->getMessage());
        }

        if ($response->failed()) {
            throw new TelegramException("Não baixei o arquivo (HTTP {$response->status()}).", $response->status());
        }

        return $response->body();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function call(string $method, array $params = [], int $timeout = 15): mixed
    {
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout($timeout)
                ->post("{$this->base()}/bot{$this->token}/{$method}", $params);
        } catch (ConnectionException $e) {
            throw new TelegramException('Telegram fora do ar: '.$e->getMessage());
        }

        return $this->result($response);
    }

    private function result(Response $response): mixed
    {
        if ($response->json('ok') !== true) {
            throw new TelegramException(
                (string) ($response->json('description') ?? "Telegram respondeu HTTP {$response->status()}."),
                (int) ($response->json('error_code') ?? $response->status()),
            );
        }

        return $response->json('result');
    }

    /**
     * @param  array<int, array<int, array{0: string, 1: string}>>  $buttons
     * @return array{inline_keyboard: array<int, array<int, array{text: string, callback_data: string}>>}
     */
    private function keyboard(array $buttons): array
    {
        return ['inline_keyboard' => array_map(
            fn (array $row) => array_map(fn (array $b) => ['text' => $b[0], 'callback_data' => $b[1]], $row),
            $buttons,
        )];
    }

    public function enableTopics(): void
    {
        $me = $this->getMe();
        if (empty($me['has_topics_enabled']) || ! empty($me['allows_users_to_create_topics'])) {
            $this->call('setMySettings', [
                'has_topics_enabled' => true,
                'has_topic_sidebar' => true,
                'allows_users_to_create_topics' => false,
            ]);
        }
    }

    public function createTopic(int $chat, string $name): int
    {
        return $this->call('createForumTopic', ['chat_id' => $chat, 'name' => $name])['message_thread_id'] ?? throw new TelegramException('Tópico sem identificador.');
    }

    public function renameTopic(int $chat, int $thread, string $name): void
    {
        $this->call('editForumTopic', ['chat_id' => $chat, 'message_thread_id' => $thread, 'name' => $name]);
    }

    private function base(): string
    {
        return rtrim((string) config('cockpit.telegram.api_url'), '/');
    }
}
