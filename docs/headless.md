# Setting up Cockpit without the UI

Everything here is what the web UI does, done from a terminal. It is
meant for scripts and for coding agents (Claude Code, Codex…) that set
Cockpit up for you. Run every command from the Cockpit folder; the app
runs in the `app` container, so commands go through
`docker compose exec app …`.

Two rules:

- **Secrets never go in argv.** Pass tokens through the environment
  (`docker compose exec -e NAME app …` copies `NAME` from your shell
  without putting its value on the command line), not as arguments.
- **Paths are the same on the host and in the containers.** Only the
  projects folder (`COCKPIT_PROJECTS_DIR`) is mounted, so a project must
  live inside it.

## Spaces (projects)

Add a folder that already exists, for example a repo you cloned yourself:

```bash
docker compose exec app php artisan projects:add ~/projects/shop --name="Shop"
```

It installs the status hooks in `<folder>/.claude/settings.json`. In a git
repo it also adds that file to `.git/info/exclude`, so `git status` stays
clean. Folders outside the projects folder, folders that don't exist and
folders that are already a space are refused. Without `--name`, the
space uses the folder name.

Rename or remove a space (removing only unregisters it and its hooks;
files, containers and git are untouched):

```bash
docker compose exec app php artisan tinker --execute '
$p = App\Models\Project::where("slug", "shop")->first();
$p->update(["name" => "Shop (legacy)"]);
// app(App\Domain\Projects\Services\ProjectOnboardingService::class)->offboard($p);
'
```

Creating a space from a template or by cloning goes through the UI
(**+ Novo espaço**) or `POST /projects/new`; it runs a provisioning job
with logs.

## Services

```bash
docker compose exec app php artisan services:install mysql redis mailpit   # skips a category that already has one
docker compose exec app php artisan services:adopt                         # register containers from an older install
```

Services are containers named `cockpit-<name>`, with data in the volume
`cockpit-svc-<name>`.

## Claude accounts

Logging in to Claude Code needs a browser, so it happens in a terminal:
the embedded one in the UI (Settings → Contas do Claude), or the login
terminal the API opens:

- `GET /settings/claude-accounts` lists accounts with login status.
- `POST /settings/claude-accounts` with `{name}` creates an account and
  opens its login terminal (`ws_url` in the response).
- `POST /settings/claude-accounts/{id}/primary` makes it the primary one.
- `PUT /settings/claude-accounts/auto` with `{enabled}` turns automatic
  switching on or off (switch accounts when one hits its usage limit).
- `PUT /projects/{id}/claude-account` with `{account_id}` pins an
  account to a space (`null` = follow the primary one).

These are web routes, so they need the session cookie and the
`X-XSRF-TOKEN` header; from a script, `tinker` is usually simpler.

## Agent instructions

Every agent reads the global `~/.claude/CLAUDE.md` (the same file your
own Claude Code uses) plus the `CLAUDE.md` / `CLAUDE.local.md` of its
folder and of every folder above it, up to the projects folder.

- Settings → **Instruções globais** edits the global file.
  `GET` / `PUT /settings/instructions` (`{content}`) do the same.
- A space's menu (⋯ → **Instruções do agente**) lists the files that
  space reads, in order, and the skills it sees.
  `GET /projects/{id}/instructions` returns the same list.

Skills load from `~/.claude/skills` and from the space's own
`.claude/skills`, but not from folders above the repository root. If a
parent folder holds shared skills (a workspace with several repos), add
that parent folder as a space of its own.

## Where things live

| Path | What |
| --- | --- |
| `~/.cockpit/hook_token` | Shared secret for hooks and the agent-runner API |
| `~/.cockpit/github/token` | GitHub token of the default account (embedded editor) |
| `~/.cockpit/accounts/<slug>` | Config folder of each extra Claude account |
| `.env` (Cockpit folder) | Paths, uid/gid, docker socket group, secrets |
| `database/database.sqlite` | Cockpit's own database (default) |

What Cockpit writes inside a project folder, all kept out of git:

- `.claude/settings.json`: status hooks (always);
- `docker-compose.override.yml` and keys in `.env`: only when Cockpit
  runs the project (template, clone, or "configure how it runs");
- entries in `.git/info/exclude` for the files above.
