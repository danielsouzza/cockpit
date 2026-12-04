<?php

namespace App\Console\Commands;

use App\Domain\Agents\Accounts\AccountFailover;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cockpit:resume-limited')]
#[Description('Sessões paradas por limite de conta voltam na conta que liberou, continuando de onde pararam.')]
class ResumeLimitedSessions extends Command
{
    public function handle(AccountFailover $failover): int
    {
        $resumed = $failover->resumeWaiting();

        if ($resumed > 0) {
            $this->info("{$resumed} sessão(ões) voltaram.");
        }

        return self::SUCCESS;
    }
}
