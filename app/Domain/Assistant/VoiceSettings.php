<?php

namespace App\Domain\Assistant;

use App\Models\Setting;
use RuntimeException;

/**
 * Qual sintetizador o assistente usa (navegador, ElevenLabs, Azure) e
 * com qual voz. Navegador = o browser fala sozinho (a voz escolhida é
 * aplicada lá); os outros geram MP3 aqui no servidor.
 */
class VoiceSettings
{
    public const PROVIDERS = ['browser', 'elevenlabs', 'azure'];

    private const KEY = 'assistant.voice';

    public function __construct(private ElevenLabsSpeech $elevenLabs, private AzureSpeech $azure) {}

    /** @return array{provider: string, voice: ?string} */
    public function current(): array
    {
        $saved = (array) Setting::get(self::KEY, []);
        $provider = $saved['provider'] ?? ($this->elevenLabs->configured() ? 'elevenlabs' : 'browser');

        // Provedor desconectado depois de escolhido: volta pro navegador.
        if (! $this->available($provider)) {
            return ['provider' => 'browser', 'voice' => null];
        }

        return ['provider' => $provider, 'voice' => $saved['voice'] ?? null];
    }

    public function save(string $provider, ?string $voice): void
    {
        if (! $this->available($provider)) {
            throw new RuntimeException('Conecte esse provedor em Integrações antes de escolher.');
        }

        Setting::put(self::KEY, ['provider' => $provider, 'voice' => $voice ?: null]);
    }

    public function available(string $provider): bool
    {
        return match ($provider) {
            'browser' => true,
            'elevenlabs' => $this->elevenLabs->configured(),
            'azure' => $this->azure->configured(),
            default => false,
        };
    }

    /** @return array<int, array<string, mixed>> */
    public function voices(string $provider): array
    {
        return match ($provider) {
            'elevenlabs' => $this->elevenLabs->voices(),
            'azure' => $this->azure->voices(),
            default => [],
        };
    }

    /**
     * MP3 do texto, ou null quando quem fala é o navegador.
     */
    public function synthesize(string $text, ?string $provider = null, ?string $voice = null): ?string
    {
        $current = $this->current();
        $provider ??= $current['provider'];
        $voice ??= $provider === $current['provider'] ? $current['voice'] : null;

        return match ($provider) {
            'elevenlabs' => $this->elevenLabs->synthesize($text, $voice),
            'azure' => $this->azure->configured() ? $this->azure->synthesize($text, $voice) : null,
            default => null,
        };
    }
}
