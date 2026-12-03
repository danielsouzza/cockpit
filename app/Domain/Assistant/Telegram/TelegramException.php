<?php

namespace App\Domain\Assistant\Telegram;

use RuntimeException;

/** Erro da Bot API (ok: false) ou da rede, com a descrição do Telegram. */
class TelegramException extends RuntimeException
{
    /** 401: token revogado ou errado. */
    public function unauthorized(): bool
    {
        return $this->getCode() === 401;
    }
}
