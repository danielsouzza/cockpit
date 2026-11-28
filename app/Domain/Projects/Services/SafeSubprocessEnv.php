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
        return [
            'env', '-i',
            'PATH='.(getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
            // NOT getenv('HOME') — this runs from two very different
            // contexts (php artisan tinker vs a real Apache/mod_php
            // worker handling the actual "Iniciar" click) with
            // different real HOME values, and guessing wrong breaks
            // docker outright: it tried to read/write
            // $HOME/.docker/config.json, got "permission denied"
            // against a HOME the request's real user (www-data) can't
            // touch, and that failure cascaded into docker not finding
            // its OWN compose plugin at all — "unknown shorthand flag:
            // 'd'" is what THAT looks like, not related to the actual
            // fix here. /tmp is writable by any uid in any container,
            // and docker doesn't need this to persist anything real.
            'HOME=/tmp',
            ...$command,
        ];
    }
}
