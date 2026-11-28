<?php

namespace App\Console\Commands;

use App\Domain\Services\ServiceAdoption;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('services:adopt')]
#[Description('Registra containers de serviço que já existem (infra-mysql, infra-redis…) e liga os projetos a eles pelo .env.')]
class AdoptServices extends Command
{
    public function handle(ServiceAdoption $adoption): int
    {
        $result = $adoption->run();

        $this->info($result['adopted'] ? 'Adotados: '.implode(', ', $result['adopted']) : 'Nenhum container novo pra adotar.');
        $this->info("Ligações projeto → serviço: {$result['linked']}");

        return self::SUCCESS;
    }
}
