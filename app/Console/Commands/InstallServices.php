<?php

namespace App\Console\Commands;

use App\Domain\Services\ServiceCatalog;
use App\Domain\Services\ServiceManager;
use App\Models\Service;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('services:install {types* : tipos do catálogo, ex. mysql redis mailpit}')]
#[Description('Instala serviços padrão — pula a categoria que já tem um (ex. MailHog adotado conta como e-mail).')]
class InstallServices extends Command
{
    public function handle(ServiceManager $manager): int
    {
        foreach ($this->argument('types') as $type) {
            $category = ServiceCatalog::get($type)['category'];

            if (Service::whereIn('type', ServiceCatalog::ofCategory($category))->exists()) {
                $this->line("{$type}: já tem um serviço de {$category}, pulando.");

                continue;
            }

            try {
                $service = $manager->create($type, $type);
                $this->info("{$type}: {$service->container} no ar.");
            } catch (RuntimeException $e) {
                $this->error("{$type}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
