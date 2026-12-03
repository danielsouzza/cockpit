<?php

namespace App\Console\Commands;

use App\Domain\Assistant\Telegram\TelegramPoller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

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

        // Por referência: arrow function copiaria o valor e nunca pararia.
        $poller->run(function () use (&$running) {
            return $running;
        });

        return self::SUCCESS;
    }
}
