<?php

namespace App\Domain\Services;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * O que dá pra instalar como serviço. Cada tipo diz a imagem, versões,
 * porta interna, onde ficam os dados, as credenciais geradas e as
 * variáveis que um projeto recebe ao se ligar a ele.
 *
 * Pra acrescentar um tipo: uma entrada aqui. ServiceManager monta o
 * `docker run` e ServiceDatabases cuida dos bancos (engine mysql/pgsql).
 */
class ServiceCatalog
{
    public const CATEGORIES = [
        'database' => 'Bancos de dados',
        'cache' => 'Cache',
        'mail' => 'E-mail',
        'tool' => 'Ferramentas',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            'mysql' => [
                'label' => 'MySQL',
                'category' => 'database',
                'image' => 'mysql',
                'versions' => ['8.4', '8.0'],
                'port' => 3306,
                'volume' => '/var/lib/mysql',
                'engine' => 'mysql',
                'client' => 'mysql',
                'connection' => 'mysql',
                'credentials' => ['root_password'],
                'env' => fn (array $c) => ['MYSQL_ROOT_PASSWORD' => $c['root_password']],
            ],
            'mariadb' => [
                'label' => 'MariaDB',
                'category' => 'database',
                'image' => 'mariadb',
                'versions' => ['11.4', '10.11'],
                'port' => 3306,
                'volume' => '/var/lib/mysql',
                'engine' => 'mysql',
                'client' => 'mariadb',
                'connection' => 'mariadb',
                'credentials' => ['root_password'],
                'env' => fn (array $c) => ['MARIADB_ROOT_PASSWORD' => $c['root_password']],
            ],
            'postgres' => [
                'label' => 'PostgreSQL',
                'category' => 'database',
                'image' => 'postgres',
                'versions' => ['17-alpine', '16-alpine', '15-alpine'],
                'port' => 5432,
                'volume' => '/var/lib/postgresql/data',
                'engine' => 'pgsql',
                'connection' => 'pgsql',
                'credentials' => ['root_password'],
                'env' => fn (array $c) => ['POSTGRES_PASSWORD' => $c['root_password']],
            ],
            'redis' => [
                'label' => 'Redis',
                'category' => 'cache',
                'image' => 'redis',
                'versions' => ['7-alpine', '8-alpine'],
                'port' => 6379,
                'volume' => '/data',
            ],
            'mailpit' => [
                'label' => 'Mailpit',
                'category' => 'mail',
                'image' => 'axllent/mailpit',
                'versions' => ['latest'],
                'port' => 1025,
                'ui' => 8025,
                'volume' => '/data',
                'env' => fn () => ['MP_DATABASE' => '/data/mailpit.db'],
            ],
            'mailhog' => [
                'label' => 'MailHog',
                'category' => 'mail',
                'image' => 'mailhog/mailhog',
                'versions' => ['latest'],
                'port' => 1025,
                'ui' => 8025,
                'adoptOnly' => true,
            ],
            'phpmyadmin' => [
                'label' => 'phpMyAdmin',
                'category' => 'tool',
                'image' => 'phpmyadmin',
                'versions' => ['5'],
                'ui' => 80,
                // Escolhe o servidor no login (qualquer MySQL/MariaDB da rede).
                'env' => fn () => ['PMA_ARBITRARY' => '1', 'UPLOAD_LIMIT' => '512M'],
            ],
            'pgadmin' => [
                'label' => 'pgAdmin',
                'category' => 'tool',
                'image' => 'dpage/pgadmin4',
                'versions' => ['latest'],
                'ui' => 80,
                'volume' => '/var/lib/pgadmin',
                'credentials' => ['email', 'password'],
                'env' => fn (array $c) => [
                    'PGADMIN_DEFAULT_EMAIL' => $c['email'],
                    'PGADMIN_DEFAULT_PASSWORD' => $c['password'],
                    'PGADMIN_CONFIG_SERVER_MODE' => 'False',
                ],
            ],
        ];
    }

    /** @return array<int, string> tipos da categoria */
    public static function ofCategory(string $category): array
    {
        return array_keys(array_filter(self::all(), fn ($d) => $d['category'] === $category));
    }

    /** @return array<string, mixed> */
    public static function get(string $type): array
    {
        return self::all()[$type] ?? throw new RuntimeException("Tipo de serviço desconhecido: {$type}");
    }

    /**
     * Credenciais novas pro tipo (senhas aleatórias, sem símbolos — vão
     * pro .env dos projetos sem precisar de aspas).
     *
     * @return array<string, string>
     */
    public static function generateCredentials(string $type): array
    {
        return collect(self::get($type)['credentials'] ?? [])
            ->mapWithKeys(fn ($key) => [$key => $key === 'email' ? 'admin@cockpit.local' : Str::password(24, symbols: false)])
            ->all();
    }

    /**
     * Pro formulário de "Novo serviço" (sem closures).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forUi(): array
    {
        return collect(self::all())
            ->reject(fn ($d) => $d['adoptOnly'] ?? false)
            ->map(fn ($d, $type) => [
                'type' => $type,
                'label' => $d['label'],
                'category' => $d['category'],
                'image' => $d['image'],
                'versions' => $d['versions'],
                'port' => $d['port'] ?? null,
                'ui' => isset($d['ui']),
            ])
            ->values()
            ->all();
    }
}
