<?php

namespace App\Domain\Assistant;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Text → speech pela Azure (Speech service). Integração `azure`: a chave
 * fica em credentials (criptografado) e a região em external_user_id.
 * Só o servidor fala com a Azure — o browser recebe o MP3.
 */
class AzureSpeech
{
    public const DEFAULT_VOICE = 'pt-BR-FranciscaNeural';

    public function configured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Vozes de um idioma (padrão: português). Também valida chave+região
     * na hora de conectar.
     *
     * @return array<int, array{id: string, name: string, locale: string, gender: ?string}>
     */
    public function voices(?string $key = null, ?string $region = null, string $locale = 'pt-'): array
    {
        [$key, $region] = $key && $region ? [$key, $region] : ($this->credentials() ?? throw new RuntimeException('Azure não conectada.'));

        $list = Http::withHeaders(['Ocp-Apim-Subscription-Key' => $key])
            ->timeout(15)
            ->get("https://{$region}.tts.speech.microsoft.com/cognitiveservices/voices/list")
            ->throw()
            ->json();

        return collect($list)
            ->filter(fn ($v) => str_starts_with((string) ($v['Locale'] ?? ''), $locale))
            ->map(fn ($v) => [
                'id' => (string) $v['ShortName'],
                'name' => (string) ($v['LocalName'] ?? $v['DisplayName'] ?? $v['ShortName']),
                'locale' => (string) $v['Locale'],
                'gender' => $v['Gender'] ?? null,
            ])
            ->sortBy(fn ($v) => [$v['locale'] !== 'pt-BR', $v['name']])
            ->values()
            ->all();
    }

    /** MP3 da fala. */
    public function synthesize(string $text, ?string $voice = null): string
    {
        [$key, $region] = $this->credentials() ?? throw new RuntimeException('Azure não conectada.');
        $voice = $voice ?: self::DEFAULT_VOICE;

        if (! preg_match('/^[a-z]{2,3}-[A-Z]{2}-[A-Za-z0-9:]+$/', $voice)) {
            throw new RuntimeException("Voz inválida: {$voice}");
        }

        $locale = implode('-', array_slice(explode('-', $voice), 0, 2));
        $ssml = '<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="'.$locale.'">'
            .'<voice name="'.$voice.'">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES).'</voice></speak>';

        return Http::withHeaders([
            'Ocp-Apim-Subscription-Key' => $key,
            'X-Microsoft-OutputFormat' => 'audio-24khz-48kbitrate-mono-mp3',
            'User-Agent' => 'cockpit',
        ])
            ->withBody($ssml, 'application/ssml+xml')
            ->timeout(30)
            ->post("https://{$region}.tts.speech.microsoft.com/cognitiveservices/v1")
            ->throw()
            ->body();
    }

    /** @return array{0: string, 1: string}|null [chave, região] */
    private function credentials(): ?array
    {
        $integration = Integration::query()->where('driver', 'azure')->first();
        $key = $integration?->credentials;
        $region = $integration?->external_user_id;

        return is_string($key) && $key !== '' && is_string($region) && $region !== '' ? [$key, $region] : null;
    }
}
