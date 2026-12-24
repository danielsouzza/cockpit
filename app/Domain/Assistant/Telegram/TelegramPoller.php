<?php

namespace App\Domain\Assistant\Telegram;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Long polling da Bot API: pede os updates (o Telegram segura a conexão
 * até chegar um ou dar o timeout), entrega cada um ao handler e avança o
 * offset. Roda no comando telegram:poll (supervisord). A configuração é
 * relida a cada volta: bot trocado ou desconectado na tela vale na hora.
 */
class TelegramPoller
{
    public const LONG_POLL_SECONDS = 25;

    /** Marca de vida, pra tela saber se o poller está rodando. */
    public const HEARTBEAT = 'telegram:poller';

    private ?string $webhookClearedFor = null;

    private int $failures = 0;

    public function __construct(
        private readonly TelegramSettings $settings,
        private readonly TelegramUpdateHandler $handler,
        private readonly TelegramTopics $topics,
    ) {}

    /** @param  Closure(): bool  $running */
    public function run(Closure $running): void
    {
        while ($running()) {
            $this->tick();
        }
    }

    /** Uma volta. @return int updates tratados */
    public function tick(): int
    {
        Cache::put(self::HEARTBEAT, now()->timestamp, 120);

        $token = $this->settings->token();

        if ($token === null) {
            Sleep::for(5)->seconds();

            return 0;
        }

        $api = TelegramApi::make($token);

        try {
            if ($this->webhookClearedFor !== $token) {
                $api->deleteWebhook();
                $this->webhookClearedFor = $token;
            }

            $changed = $this->topics->sync($api);
            $updates = $api->getUpdates($this->settings->offset(), $changed ? 1 : self::LONG_POLL_SECONDS);
            $this->failures = 0;
        } catch (TelegramException $e) {
            $this->backoff($e);

            return 0;
        }

        foreach ($updates as $update) {
            if ($token !== $this->settings->token()) {
                return 0;
            }
            // Avança antes de tratar: um update que derruba o handler não
            // volta em loop.
            $this->settings->saveOffset($update['update_id'] + 1);

            try {
                $this->handler->handle($api, $update);
            } catch (Throwable $e) {
                Log::warning('Telegram: update não tratado.', ['update_id' => $update['update_id'], 'error' => $e->getMessage()]);
            }
        }

        return count($updates);
    }

    public static function alive(): bool
    {
        return now()->timestamp - (int) Cache::get(self::HEARTBEAT, 0) < 90;
    }

    private function backoff(TelegramException $e): void
    {
        $this->failures++;
        Log::warning('Telegram: getUpdates falhou.', ['error' => $e->getMessage()]);

        Sleep::for($e->unauthorized() ? 30 : min(30, 2 ** $this->failures))->seconds();
    }
}
