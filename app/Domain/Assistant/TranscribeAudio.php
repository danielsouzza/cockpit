<?php

namespace App\Domain\Assistant;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Nota de voz (OGG/Opus, a do WhatsApp e a do Telegram) → texto, pelo
 * reconhecimento do Claude no agent-runner (agent-runner/src/transcribe.mjs),
 * com a conta da sessão do assistente.
 */
class TranscribeAudio
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly AssistantWorkspace $assistant) {}

    /**
     * @throws RuntimeException com a causa, pronta pra mostrar a quem mandou
     */
    public function transcribe(string $ogg): string
    {
        $session = $this->assistant->session();

        try {
            $response = Http::withToken((string) config('cockpit.hook_token'))
                ->withBody($ogg, 'audio/ogg')
                ->acceptJson()
                ->timeout(200)
                ->post(config('cockpit.agent_runner_url')."/transcribe?session={$session->id}&language=pt");
        } catch (Throwable) {
            throw new RuntimeException('agent-runner fora do ar.');
        }

        if ($response->failed()) {
            throw new RuntimeException($response->json('message')
                ?? "O agent-runner não transcreveu (HTTP {$response->status()}). Se ele é de uma versão antiga, reinicie: docker compose up -d --renew-anon-volumes agent-runner.");
        }

        return trim((string) $response->json('text'));
    }
}
