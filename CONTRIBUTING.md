# Contributing

Thanks for helping! Cockpit is a small codebase. Read
[docs/architecture.md](docs/architecture.md) first; it covers where
things live. [docs/headless.md](docs/headless.md) covers doing from a
terminal what the UI does (useful when an agent sets Cockpit up).

## Setup

```bash
bin/cockpit install --minimal
docker compose exec app php artisan test
```

## Guidelines

- **Never edit a project's tracked files.** Cockpit adapts projects only
  through files that stay out of git (`docker-compose.override.yml`, the
  root `.env`, `.git/info/exclude`). Keep it that way.
- **Shell out through `Process` + `SafeSubprocessEnv::wrap()`.** That
  keeps Cockpit's own environment out of the commands it runs, and it
  lets tests fake every command.
- **Secrets never go in argv.** Use stdin (`--env-file /dev/stdin`, SQL
  through stdin) or the environment.
- **Keep UI text short.** Use labels and one-line hints, not paragraphs.
- Run `./vendor/bin/pint` and `npm run build` before opening a PR. Add
  a Pest test for new behaviour.

## Good first contributions

- Translating the UI (currently Brazilian Portuguese) with Laravel/React
  i18n.
- New service types in `app/Domain/Services/ServiceCatalog.php`.
- New project templates in `templates/`.

## Reporting bugs

Include your OS, Docker version, the step that failed and the log from
the provisioning screen or `docker compose logs app`.
