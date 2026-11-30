<?php

namespace App\Domain\Assistant;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;

/**
 * Text → speech for the voice assistant. Optional: with no `elevenlabs`
 * integration the browser falls back to its own speechSynthesis.
 * The key stays server-side — the browser only ever gets audio.
 */
class ElevenLabsSpeech
{
    private const BASE_URL = 'https://api.elevenlabs.io/v1';

    public function configured(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Validates a key — used when connecting it on the Integrations page.
     * Returns the account's user id.
     */
    public function currentUserId(string $apiKey): string
    {
        return (string) Http::withHeaders(['xi-api-key' => $apiKey])
            ->timeout(10)
            ->get(self::BASE_URL.'/user')
            ->throw()
            ->json('user_id', 'elevenlabs');
    }

    /**
     * Vozes da conta (as padrão e as adicionadas). No plano gratuito, vozes
     * da Voice Library não funcionam pela API — só as que vêm aqui.
     *
     * @return array<int, array{id: string, name: string, locale: ?string, gender: ?string}>
     */
    public function voices(): array
    {
        $apiKey = $this->apiKey() ?? throw new \RuntimeException('ElevenLabs não conectada.');

        return collect(Http::withHeaders(['xi-api-key' => $apiKey])->timeout(15)->get(self::BASE_URL.'/voices')->throw()->json('voices', []))
            ->map(fn ($v) => [
                'id' => (string) $v['voice_id'],
                'name' => (string) $v['name'],
                'locale' => $v['labels']['accent'] ?? null,
                'gender' => $v['labels']['gender'] ?? null,
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * MP3 bytes, or null when no key is configured.
     */
    public function synthesize(string $text, ?string $voice = null): ?string
    {
        $apiKey = $this->apiKey();

        if ($apiKey === null) {
            return null;
        }

        $voiceId = $voice ?: config('cockpit.assistant.elevenlabs.voice_id');

        if (! preg_match('/^[A-Za-z0-9]+$/', $voiceId)) {
            throw new \RuntimeException("Voz inválida: {$voiceId}");
        }

        return Http::withHeaders(['xi-api-key' => $apiKey, 'Accept' => 'audio/mpeg'])
            ->timeout(30)
            ->post(self::BASE_URL."/text-to-speech/{$voiceId}?output_format=mp3_44100_128", [
                'text' => $text,
                'model_id' => config('cockpit.assistant.elevenlabs.model'),
                'language_code' => 'pt',
            ])
            ->throw()
            ->body();
    }

    private function apiKey(): ?string
    {
        $key = Integration::query()->where('driver', 'elevenlabs')->first()?->credentials;

        return is_string($key) && $key !== '' ? $key : null;
    }
}
