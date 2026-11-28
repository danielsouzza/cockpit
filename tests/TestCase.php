<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Trava: teste só roda contra SQLite em memória. Com config
     * cacheado (`config:cache`) o phpunit.xml é ignorado e o
     * RefreshDatabase apagaria o banco de trabalho.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException("Testes recusados: banco '{$connection}:{$database}' não é sqlite :memory:. Rode `php artisan config:clear`.");
        }

        return $app;
    }
}
