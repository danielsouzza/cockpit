<?php

namespace App\Domain\Assistant\Telegram;

use App\Domain\Assistant\Channels\Contracts\AssistantChannel;
use App\Domain\Assistant\Channels\Contracts\HandlesApprovals;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Models\Approval;

/**
 * O bot do Telegram como canal do assistente. Só fala com o chat pareado;
 * resposta precisa da conversa ligada, aviso e pedido com botões precisam
 * também dos avisos ligados.
 */
class TelegramChannel implements AssistantChannel, HandlesApprovals
{
    /** Limite da Bot API por mensagem. */
    public const MAX_MESSAGE = 4096;

    public function __construct(private readonly TelegramSettings $settings) {}

    public function key(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public function deliver(string $text, string $kind): void
    {
        $allowed = $kind === TurnOrigin::NOTICE ? $this->settings->noticesOn() : $this->settings->conversationOn();
        $api = $this->settings->api();

        if (! $allowed || $api === null || trim($text) === '') {
            return;
        }

        foreach (self::chunks($text) as $chunk) {
            $api->sendMessage($this->settings->chat()['id'], $chunk);
        }
    }

    public function toggle(?bool $conversation, ?bool $notices): bool
    {
        if (! $this->settings->paired()) {
            return false;
        }

        if ($conversation !== null) {
            $this->settings->setConversation($conversation);
        }

        if ($notices !== null) {
            $this->settings->setNotices($notices);
        }

        return true;
    }

    public function summary(): array
    {
        return [
            'connected' => $this->settings->paired(),
            'conversation' => $this->settings->conversationOn(),
            'notices' => $this->settings->noticesOn(),
        ];
    }

    public function sendApproval(Approval $approval): void
    {
        $api = $this->settings->api();

        if ($api === null || ! $this->settings->noticesOn() || $this->settings->approvalMessage($approval->id) !== null) {
            return;
        }

        $message = TelegramApprovalMessage::for($approval);
        $sent = $api->sendMessage($this->settings->chat()['id'], $message->text(), $message->buttons(), app(TelegramTopics::class)->thread($approval->project_id));

        $this->settings->rememberApproval($approval->id, (int) $sent['message_id']);
    }

    public function closeApproval(Approval $approval): void
    {
        $messageId = $this->settings->approvalMessage($approval->id);
        $api = $this->settings->api();

        if ($messageId === null || $api === null || ! $this->settings->paired()) {
            return;
        }

        $this->settings->forgetApproval($approval->id);
        $api->editMessageText($this->settings->chat()['id'], $messageId, TelegramApprovalMessage::for($approval)->closedText());
    }

    /**
     * Texto em pedaços de até 4096 caracteres, cortando de preferência em
     * quebra de linha.
     *
     * @return array<int, string>
     */
    public static function chunks(string $text): array
    {
        $chunks = [];

        while (mb_strlen($text) > self::MAX_MESSAGE) {
            $slice = mb_substr($text, 0, self::MAX_MESSAGE);
            $cut = mb_strrpos($slice, "\n");
            $cut = $cut !== false && $cut > self::MAX_MESSAGE / 2 ? $cut : self::MAX_MESSAGE;

            $chunks[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut), "\n");
        }

        return [...$chunks, $text];
    }
}
