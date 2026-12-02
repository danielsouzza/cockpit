<?php

namespace App\Domain\Assistant\WhatsApp;

/**
 * De onde veio o turno do assistente, pelo prompt dele (o summary que o
 * UserPromptSubmit grava e o Stop não troca). Pro WhatsApp vai só a
 * resposta ao que veio de lá e a resposta aos avisos dos projetos; o que
 * foi digitado no Cockpit fica no Cockpit.
 */
final class WhatsAppTurn
{
    /** Marca do texto que chega do WhatsApp. */
    public const TEXT = '(WhatsApp) ';

    /** Marca da nota de voz transcrita (o assistente releva erro de transcrição). */
    public const AUDIO = '(WhatsApp, áudio transcrito) ';

    /** Avisos dos projetos digitados pelo NotifyAssistant. */
    private const NOTICE = '[Cockpit]';

    /**
     * 'reply' (veio do WhatsApp), 'notice' (aviso de projeto) ou null (não vai).
     */
    public static function kind(?string $prompt): ?string
    {
        $prompt = (string) $prompt;

        if (str_starts_with($prompt, self::TEXT) || str_starts_with($prompt, self::AUDIO)) {
            return 'reply';
        }

        return str_starts_with($prompt, self::NOTICE) ? 'notice' : null;
    }
}
