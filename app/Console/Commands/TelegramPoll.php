<?php

namespace App\Console\Commands;

use App\Domain\Assistant\Telegram\TelegramPoller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('telegram:poll')]
#[Description('Escuta o bot do Telegram do assistente (long polling). Roda pelo supervisord; sem bot configurado, só espera.')]
class TelegramPoll extends Command
{
    public function handle(TelegramPoller $poller): int
    {
        $running = true;
        $this->trap([SIGTERM, SIGINT], function () use (&$running) {
            $running = false;
        });

        // Processo longo segura o código de quando subiu: código velho já
        // reescreveu a config do assistente com a versão antiga. Igual ao
        // queue:work, sai no `queue:restart` e o supervisord sobe de novo.
        $restartedAt = Cache::get('illuminate:queue:restart');

        // Por referência: arrow function copiaria o valor e nunca pararia.
        $poller->run(function () use (&$running, $restartedAt) {
            return $running && Cache::get('illuminate:queue:restart') === $restartedAt;
        });

        return self::SUCCESS;
    }
}
