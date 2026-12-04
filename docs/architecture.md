# Architecture

Cockpit is a Laravel 12 app with an Inertia/React UI. It drives Docker
and git on the host through the mounted Docker socket and a projects
folder that is mounted at the same absolute path. A few containers do
the work:

| Container | Role |
| --- | --- |
| `app` | Laravel (web, queue workers, Reverb). Runs `docker`, `docker compose` and `git` for projects and services. |
| `node` | Vite dev server for Cockpit's own UI. |
| `agent-runner` | Node + `node-pty`. Spawns the real `claude` CLI per project and streams the PTY to the browser over WebSocket. |
| `code-server` | VS Code in the browser; opens any project folder via `?folder=`. |
| `traefik` (infra) | Routes `*.localhost` to Cockpit, projects and service UIs. |
| `cockpit-<name>` | Service containers created from the Services page. |

Host paths (`~/.claude`, `~/.ssh`, the projects folder) are mounted at
the **same absolute path** inside `app`, `agent-runner` and
`code-server`. A path stored in the database is valid everywhere
without translation.

## Code layout

```
app/Domain/
  Agents/        terminal sessions, hook ingestion (status badges)
  Assistant/     voice assistant: a master Claude session that delegates to projects
  Host/          things that must run on the host itself (keep the computer awake)
  Integrations/  ClickUp boards, GitHub client (clone, PRs, editor login)
  Projects/      onboarding, worktrees, docker, previews
    Provisioning/  "new project" pipeline (templates, clone, compose)
  Services/      service catalog, containers, databases, adoption

whatsapp/        optional WhatsApp channel for the assistant (Node, Baileys),
                 its own container; talks to the app over HTTP
```

Each module has its own README with the details that don't fit here.

## Projects

A project is a folder in `COCKPIT_PROJECTS_DIR` with a compose stack.
Cockpit never edits tracked files. Everything it needs is written to
files that stay out of git (listed in `.git/info/exclude`):

- `docker-compose.override.yml`:
  - Traefik labels for `<slug>.localhost`;
  - host ports removed, so projects never clash;
  - the web service joined to the `proxy` network;
  - any variables chosen in the form.
- The root `.env`. It holds `COMPOSE_FILE` / `COMPOSE_PROFILES`, so a
  plain `docker compose up` uses the right files.
- For Laravel projects with Vite running inside the web container: a
  small `vite.config.cockpit.*` wrapper, mounted only inside the
  container, that moves Vite to a free port.

Native Android projects (`AndroidStack`) follow the same rule: the
override runs a Gradle `build` container and an `emulator` container
(KVM + ws-scrcpy) whose screen is the preview at `<slug>.localhost`. Images
live in `docker/android/` and are shared by every Android project. See
`Provisioning/README.md` and `docs/plano-android-nativo.md`.

`Provisioning/ProjectProvisioner` runs the whole pipeline in a queued
job and logs every command to the screen. If a step fails, it undoes
only what that run created.

- `LaravelStack` handles Laravel apps: the default Dockerfile/compose
  when the repository has none, `.env`, override, composer/npm and
  migrations.
- `ComposeStack` handles any other compose stack: it uses the file,
  entry service and port chosen in the form.
- `NodeStack` handles front-end/Node repos with no dev compose (Vite,
  Next, Nuxt, Vue CLI, CRA, plain Node, static HTML). It detects the
  package manager, Node version (`.nvmrc`, `engines`, `FROM node:X`),
  dev command and port; the form lets you edit them. It writes a local
  compose that runs the project's dev server in the official Node image
  with the folder mounted (hot reload), or nginx for plain HTML.

### Work fronts (worktrees)

`WorktreeInstanceService` creates a sibling folder with `git worktree
add`. It copies the parent's local files (`.env`, override, Claude
settings), rewrites the host and Vite port, and starts the containers.
Each front is a `Project` row with `parent_project_id`.

### Preview

The preview is an iframe on `<slug>.localhost` inside
`cockpit.localhost`. A local Traefik plugin
(`infra/traefik/plugins-local/.../samesitenone`) does two things:

- Rewrites `Set-Cookie` to `SameSite=None; Secure`, so logins work in
  the iframe.
- For HTML requested *by an iframe* (`Sec-Fetch-Dest: iframe`), injects
  a small script. The script keeps `target=_blank` links and
  `window.open` inside the preview and reports the current URL to the
  address bar.

Extra preview sessions use `s<n>.<slug>.localhost`, so each one has its
own cookies and login.

## Services

`Services/ServiceCatalog` lists what can be installed: image, versions,
internal port, data volume, generated credentials and, for UIs, the
port Traefik exposes on `<name>.localhost`.

`ServiceManager` creates each service with `docker run`:

- container `cockpit-<name>`, attached to the `proxy` network;
- volume `cockpit-svc-<name>`;
- `--restart unless-stopped`;
- secrets passed through `--env-file /dev/stdin`, never in argv.

`ServiceDatabases` creates databases and users inside MySQL, MariaDB or
Postgres with `docker exec`.

Projects connect to services by container name on the `proxy` network
(`DB_HOST=cockpit-mysql`). `ServiceManager::connectionEnv()` gives the
Laravel-style variables. The New Project form and the Environment tab
write them into the project's `.env`.

`ServiceAdoption` (`php artisan services:adopt`) registers containers
from the old fixed infra (`infra-mysql`, `infra-redis`…) without
recreating them, and links projects by reading their `.env`.

### Adding a service type

Add an entry to `ServiceCatalog::all()`:

```php
'mongo' => [
    'label' => 'MongoDB',
    'category' => 'database',      // database | cache | mail | tool
    'image' => 'mongo',
    'versions' => ['7'],
    'port' => 27017,
    'volume' => '/data/db',
    'credentials' => ['root_password'],
    'env' => fn (array $c) => ['MONGO_INITDB_ROOT_USERNAME' => 'root', 'MONGO_INITDB_ROOT_PASSWORD' => $c['root_password']],
],
```

`engine` (`mysql` / `pgsql`) enables database creation. `ui` (port)
exposes a web UI through Traefik.

## Project templates

Templates live in `templates/<slug>/template.json`; see
`templates/README.md`. Today the only stack is `laravel`, and its Docker
stubs are in `templates/_stacks/laravel/`.

## Agent status

`scripts/cockpit-hook.php` is registered as a Claude Code hook in each
project's `.claude/settings.json`. Cockpit installs it automatically
when a terminal opens. The hook posts `UserPromptSubmit`, `PostToolUse`,
`Stop` and `SessionEnd` to `/api/agent-events`, authenticated with the
shared token in `~/.cockpit/hook_token`. Status changes are broadcast
through Reverb to the sidebar and the notifications.

`Stop` also carries the turn's last message (`agent_sessions.last_message`).
The voice assistant reads it through its MCP server and speaks its own;
see `app/Domain/Assistant/README.md`.

## Tests

Pest, always against in-memory SQLite. `tests/TestCase.php` refuses any
other database, so a cached config can never point the suite at real
data. Shell commands go through Laravel's `Process` facade and are faked
in tests.
