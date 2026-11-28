<?php

namespace App\Domain\Services;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Banco + usuário dentro de um serviço de banco (MySQL/MariaDB/Postgres),
 * via `docker exec` com o root do serviço. SQL por stdin; a senha do
 * root vai como variável de ambiente, nunca no argv do cliente.
 */
class ServiceDatabases
{
    /**
     * Cria (ou reaproveita) o banco e garante o usuário com a senha dada.
     * Devolve o registro e se o banco foi criado agora.
     *
     * @return array{0: ServiceDatabase, 1: bool}
     */
    public function create(Service $service, string $name, ?string $username = null, ?string $password = null): array
    {
        $engine = $service->definition()['engine'] ?? throw new RuntimeException("{$service->name} não é um banco de dados.");

        $name = self::identifier($name);
        $username = self::identifier($username ?: "{$name}_user");
        $password = $password ?: Str::password(24, symbols: false);

        if (! preg_match('/^[A-Za-z0-9_.@#%+=:-]+$/', $password)) {
            throw new RuntimeException('Senha: use letras, números e _ . @ # % + = : -');
        }

        $created = $engine === 'mysql'
            ? $this->mysql($service, $name, substr($username, 0, 32), $password)
            : $this->postgres($service, $name, $username, $password);

        $database = ServiceDatabase::updateOrCreate(
            ['service_id' => $service->id, 'name' => $name],
            ['username' => $engine === 'mysql' ? substr($username, 0, 32) : $username, 'password' => $password],
        );

        return [$database, $created];
    }

    public function drop(ServiceDatabase $database): void
    {
        $service = $database->service;
        $sql = $service->definition()['engine'] === 'mysql'
            ? "DROP DATABASE IF EXISTS `{$database->name}`; DROP USER IF EXISTS '{$database->username}'@'%';"
            : "DROP DATABASE IF EXISTS \"{$database->name}\"; DROP ROLE IF EXISTS \"{$database->username}\";";

        $this->exec($service, $sql, allowFailure: true);
        $database->delete();
    }

    /**
     * Bancos que já existem no servidor (fora os de sistema) — pra adotar.
     *
     * @return array<int, string>
     */
    public function list(Service $service): array
    {
        $sql = $service->definition()['engine'] === 'mysql'
            ? "SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('mysql','information_schema','performance_schema','sys');"
            : 'SELECT datname FROM pg_database WHERE NOT datistemplate AND datname <> \'postgres\';';

        return array_values(array_filter(preg_split('/\R/', trim($this->exec($service, $sql)))));
    }

    /**
     * Identificador SQL seguro: [a-z0-9_], até 63 chars (limite do Postgres).
     */
    public static function identifier(string $value): string
    {
        $id = trim(preg_replace('/[^a-z0-9_]+/', '_', strtolower($value)), '_');

        return substr($id !== '' ? $id : 'app', 0, 63);
    }

    private function mysql(Service $service, string $database, string $username, string $password): bool
    {
        $exists = trim($this->exec($service, "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '{$database}';")) === '1';

        // ALTER USER além do CREATE: usuário que já existia fica com a senha nova.
        $this->exec($service, <<<SQL
            CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            CREATE USER IF NOT EXISTS '{$username}'@'%' IDENTIFIED BY '{$password}';
            ALTER USER '{$username}'@'%' IDENTIFIED BY '{$password}';
            GRANT ALL PRIVILEGES ON `{$database}`.* TO '{$username}'@'%';
            GRANT ALL PRIVILEGES ON `{$database}\\_testing`.* TO '{$username}'@'%';
            FLUSH PRIVILEGES;
            SQL);

        return ! $exists;
    }

    private function postgres(Service $service, string $database, string $username, string $password): bool
    {
        $exists = trim($this->exec($service, "SELECT 1 FROM pg_database WHERE datname = '{$database}';")) === '1';

        $this->exec($service, <<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = '{$username}') THEN
                ALTER ROLE "{$username}" WITH LOGIN PASSWORD '{$password}';
              ELSE
                CREATE ROLE "{$username}" WITH LOGIN PASSWORD '{$password}';
              END IF;
            END \$\$;
            SQL);

        if (! $exists) {
            // CREATE DATABASE não roda dentro de bloco/transação — separado.
            $this->exec($service, "CREATE DATABASE \"{$database}\" OWNER \"{$username}\";");
        }

        $this->exec($service, "GRANT ALL PRIVILEGES ON DATABASE \"{$database}\" TO \"{$username}\";");

        return ! $exists;
    }

    private function exec(Service $service, string $sql, bool $allowFailure = false): string
    {
        $definition = $service->definition();

        $command = $definition['engine'] === 'mysql'
            // MYSQL_PWD só no ambiente do processo dentro do container.
            ? ['MYSQL_PWD='.$service->credential('root_password'), 'docker', 'exec', '-i', '-e', 'MYSQL_PWD', $service->container, $definition['client'], '-uroot', '-N', '-B']
            : ['docker', 'exec', '-i', $service->container, 'psql', '-U', 'postgres', '-v', 'ON_ERROR_STOP=1', '-tA'];

        $result = Process::timeout(60)->input($sql)->run(SafeSubprocessEnv::wrap($command));

        if (! $result->successful() && ! $allowFailure) {
            throw new RuntimeException("{$service->name}: ".(trim($result->errorOutput()) ?: 'comando SQL falhou.'));
        }

        return $result->output();
    }
}
