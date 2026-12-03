<?php

namespace App\Domain\Assistant\Channels;

/**
 * De onde veio o turno do assistente, pelo prompt dele (o summary que o
 * UserPromptSubmit grava e o Stop não troca). A mensagem que chega de um
 * canal entra com a marca dele, "(Telegram) …"; a resposta volta só pra
 * lá. Avisos dos projetos ("[Cockpit] …") vão pra todo canal com os
 * avisos ligados. O que foi digitado no Cockpit fica no Cockpit.
 */
final class TurnOrigin
{
    public const REPLY = 'reply';

    public const NOTICE = 'notice';

    /** Chave do canal → como aparece na marca. */
    public const CHANNELS = [
        'whatsapp' => 'WhatsApp',
        'telegram' => 'Telegram',
    ];

    /** Avisos dos projetos digitados pelo NotifyAssistant. */
    private const NOTICE_MARK = '[Cockpit]';

    private function __construct(public readonly string $kind, public readonly ?string $channel) {}

    /**
     * "(Telegram) " ou "(Telegram, áudio transcrito) " (o assistente releva
     * erro de transcrição).
     */
    public static function mark(string $channel, bool $audio = false): string
    {
        $label = self::CHANNELS[$channel] ?? throw new \InvalidArgumentException("Canal desconhecido: {$channel}");

        return $audio ? "({$label}, áudio transcrito) " : "({$label}) ";
    }

    /** null = turno do Cockpit, não vai pra canal nenhum. */
    public static function parse(?string $prompt): ?self
    {
        $prompt = (string) $prompt;

        foreach (array_keys(self::CHANNELS) as $channel) {
            if (str_starts_with($prompt, self::mark($channel)) || str_starts_with($prompt, self::mark($channel, audio: true))) {
                return new self(self::REPLY, $channel);
            }
        }

        return str_starts_with($prompt, self::NOTICE_MARK) ? new self(self::NOTICE, null) : null;
    }
}
