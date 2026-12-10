<?php

namespace App\Domain\Projects\Services;

/**
 * Every service here shells out to `docker compose` inside a TARGET
 * project's folder — but that subprocess still inherits Cockpit's own
 * process environment (there's no way to suppress that through Laravel's
 * Process facade; Symfony Process always merges the parent's env in for
 * any key you don't explicitly set — see Process::start()). Real
 * incident: a project's own docker-compose.yml did
 * `DB_USERNAME: ${DB_USERNAME:-sail}` — ambient DB_USERNAME=cockpit_user
 * (Cockpit's OWN .env) shadowed the `:-sail` default, got baked into the
 * app container's env, didn't match the user in that project's persisted
 * Postgres volume — "password authentication failed for user
 * cockpit_user".
 *
 * First attempt at a fix (wrong, worth recording): overriding each of
 * Cockpit's own key NAMES to an empty string via ->env(). That's NOT
 * the same as unset — Compose still sees the variable as "present" and
 * uses ITS OWN literal `:-default` from the compose file, same as
 * before, just a different wrong value (the project's REAL
 * DB_USERNAME=app_user in its own .env never got a look in —
 * "sail" the compose file's hardcoded fallback did). An ambient env var
 * present-but-empty still outranks the project's own .env file in
 * Compose's own resolution order; there's no way to represent "truly
 * absent" as a value in a PHP array, which is all Process::env() merges.
 *
 * Real fix: wrap the command in `env -i PATH=... HOME=... <command>`.
 * `env -i` clears the ENTIRE inherited environment at the OS level
 * before exec'ing — Compose then has nothing ambient to find for ANY
 * variable name, Cockpit's or not, and correctly falls through to
 * reading the target project's own .env file, exactly like running the
 * same command from a bare interactive shell would.
 */
class SafeSubprocessEnv
{
    /**
     * @param  array<int, string>  $command
     * @return array<int, string>
     */
    public static function wrap(array $command): array
    {
        $home = '/tmp';

        if ($command[0] === 'docker' && function_exists('posix_geteuid')) {
            // The CLI and Apache can run as different users. Docker
            // writes private config files that the other user can't read.
            $uid = posix_geteuid();
            $home = "/tmp/cockpit-docker-{$uid}";
            if (! is_dir($home)) {
                @mkdir($home, 0700);
            }

            if (is_link($home) || ! is_dir($home) || fileowner($home) !== $uid || ! is_writable($home)) {
                throw new \RuntimeException('Não foi possível preparar o diretório de configuração do Docker.');
            }
        }

        return [
            'env', '-i',
            'PATH='.(getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
            'HOME='.$home,
            ...$command,
        ];
    }
}
