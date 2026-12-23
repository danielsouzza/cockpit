<p align="center">
  <img src="public/favicon.svg" width="96" height="96" alt="Cockpit logo">
</p>

<h1 align="center">Cockpit</h1>

A local control panel for running many projects side by side with
[Claude Code](https://docs.anthropic.com/en/docs/claude-code). Every
project gets its own URL, its own containers and an embedded Claude Code
terminal. Shared services like databases, Redis and mail are created once
and reused across projects.

Everything runs in Docker on your machine. You install it with one
command and open `http://cockpit.localhost`.

> The interface is currently in Brazilian Portuguese. Translations are
> welcome; see [CONTRIBUTING.md](CONTRIBUTING.md).

## What you get

- **Workspaces.** Each project shows an embedded Claude Code terminal
  (the real CLI in a PTY, not a chat clone), a VS Code editor
  (code-server), a live preview and container logs in one screen. Status
  badges show which agents are running, done or waiting for you.
- **Monorepo spaces.** Register a folder that is not a git repository
  itself but holds several repositories (for example an API and a front
  end side by side, with a shared `CLAUDE.md` at the top). Claude works
  from that top folder and sees every repository. Cockpit lists the
  repositories inside with their branch and pending changes, opens a pull
  request for the one you pick, and nests the projects registered inside
  that folder under it in the space list. Work fronts (worktrees) stay in
  each repository's own space.
- **Multi-agent view.** Put the Claude terminals of several projects side
  by side and watch them work at the same time. Drag a project in from
  the list. The grid always fills the screen: when you make one terminal
  bigger, the others shrink to fit. When there is no more room, the last
  one in line leaves the view, but its session keeps running. You can pin
  terminals so they never leave, and double-click one to zoom it.
- **Parallel work fronts.** Run a project on several branches at once.
  Each one is a `git worktree` with its own containers and subdomain.
- **New projects in a few clicks.** You can:
  - start from a Laravel template (React, Vue, Livewire, API);
  - clone any GitHub repository;
  - bring any `docker compose` stack: pick the compose file, the entry
    service and the variables, and Cockpit generates a local override;
  - run a front-end or Node repo without Docker files (Vue, React,
    Next, plain HTML…): Cockpit detects the install and dev commands,
    lets you edit them and runs the dev server in a container with hot
    reload.

  Nothing tracked in the repository is changed.
- **Services, EasyPanel-style.** Install MySQL, MariaDB, PostgreSQL,
  Redis, Mailpit, phpMyAdmin or pgAdmin from the UI. You can then:
  - create databases with their own user and password;
  - see credentials;
  - link services to projects, so the `.env` is filled in for you.
- **Environment editor.** Edit a project's `.env` files as plain text and
  connect services without opening the files. You can also recreate the
  containers to apply changes.
- **Preview that behaves.** Logins work inside the preview iframe,
  because a Traefik plugin rewrites cookies to `SameSite=None`. Links
  that would open a new tab stay inside the preview. There is an address
  bar and you can have several isolated sessions, for example admin and
  customer at the same time.
- **Voice assistant (optional).** Turn on the microphone in the top
  bar, hold Ctrl+Space (or the microphone) and talk; release to send.
  Or click the microphone to dictate without holding, then send (Enter)
  or cancel (Esc). The assistant is a Claude
  Code session of its own that knows every project: it sends your
  instruction to the right project's Claude and tells you, out loud,
  when that project finishes or needs you. It never edits code itself.
  Voice output uses ElevenLabs if you connect it under Integrations,
  otherwise the browser's own voice. Speech recognition needs Chrome or
  Edge. See [app/Domain/Assistant/README.md](app/Domain/Assistant/README.md).
- **Installable app.** In Chrome or Edge (Linux, Windows, macOS), the
  install button in the top bar (or the browser's own install icon)
  turns Cockpit into an app with its own window and icon.
  `http://cockpit.localhost` already counts as a secure origin, so no
  HTTPS is needed. On macOS Safari, use File > Add to Dock. The app icon
  shows how many notifications are unread. With notifications turned on
  (bell menu), clicking one focuses the app and opens the project. When
  the containers are down, the app shows a page with the command to
  start them and reloads by itself once they are back.
- **Telegram (optional).** Talk to the assistant through your own bot,
  and approve the agents' requests with buttons. Create a bot with
  @BotFather, paste the token in **Settings → Telegram do assistente**
  and open the pairing link. Official Bot API over long polling, so
  Cockpit does not need a public URL. See the "Canal Telegram" section in
  [`app/Domain/Assistant/README.md`](app/Domain/Assistant/README.md).
- **WhatsApp (optional).** Talk to the assistant from your phone, in
  your own "Message yourself" chat. In **Settings → WhatsApp do
  assistente**, click **Conectar** and scan the QR code (WhatsApp →
  Linked devices). Then turn the conversation on there, or send
  `/cockpit-start` in that chat. Write, or send a voice note: voice
  notes are transcribed by Claude's own speech recognition (the same as
  dictation), and the reply starts with `Ouvi: "…"`, the exact
  transcript. Replies come back prefixed with `*Cockpit:*`, along with
  the assistant's notices about your projects (they have their own
  switch). What you type in Cockpit's chat is answered only in Cockpit.
  `/cockpit-stop` ends it, and you can also ask the assistant to turn
  the conversation or the notices off. You can also ask it to message
  someone else ("manda pro João que eu chego às 8"): it looks up your
  WhatsApp contacts and sends the text as you asked, typing first.
  Only that chat is read: text and voice notes up to 5 minutes. It
  uses an unofficial WhatsApp API (Baileys), so your number may be
  banned. See the "Canal WhatsApp" section in
  [app/Domain/Assistant/README.md](app/Domain/Assistant/README.md).
- **Keep the computer awake.** Ask the assistant ("mantenha-se
  acordado", "pode dormir") or use **Settings → Manter o computador
  acordado**. A small helper on the host holds it awake: `caffeinate`
  on macOS, `systemd-inhibit` on Linux, `SetThreadExecutionState` on
  Windows (WSL). `bin/cockpit install` sets it up as a login service;
  on its own, `bin/cockpit awake install`. See
  [app/Domain/Host/README.md](app/Domain/Host/README.md).
- **Integrations.** ClickUp boards as a task list per project. You can
  create GitHub pull requests from the workspace. Claude gets your
  GitHub accounts in the `gh` CLI, so you can ask it to create a
  repository and push, or open a PR.
  You can connect several GitHub accounts (personal and work, for
  example). See [Several GitHub accounts](#several-github-accounts).

### Several GitHub accounts

- Each project uses one account: the one you pick in its terminal, or
  the default. When you connect a second account, projects whose
  `origin` only that account can see switch to it automatically.
- Inside the project's terminal, `gh` has every connected account,
  with the project's one active: `gh auth status` lists them,
  `gh auth switch -u <login>` switches for that session only, and
  `gh auth token -u <login>` works. The active account is also the
  credential for `git` over HTTPS.
- **Settings → Contas do GitHub → Sincronizar com o gh do Mac** brings
  in the accounts of the host's `gh` (the host helper runs `gh`, since
  the containers can't read the keychain). New logins are added,
  existing ones get the new token, and projects are pinned to the
  account that can see their repository. A monorepo folder (no `.git`
  at the root) is pinned by its first GitHub repository inside. `git` over SSH still
  uses your host's SSH keys, so per-account SSH needs host aliases in
  `~/.ssh/config` (`git@github.com-work:org/repo`). Repos that Cockpit
  clones or creates for a non-default account get an HTTPS `origin`.
- The embedded editor is one process for every folder, so it always
  uses the default account.
- Commit author comes from your `~/.gitconfig`. To commit as a
  different person per account, set `user.email` in the repo or use
  `includeIf` (paths are the same inside the containers).
- The per-project account is a convenience, not a security boundary:
  agent-runner has the Docker socket and `~/.cockpit`.

From the terminal (for scripts and agents), with the token in an
environment variable so it never shows up in argv:

```bash
# connect an account (same login again = replace its token)
GH_TOK="$(gh auth token -u my-login)" docker compose exec -T -e GH_TOK app php artisan tinker --execute '
app(App\Domain\Integrations\Services\GitHubAccounts::class)->connect("GitHub work", getenv("GH_TOK"));'

# pin an account to a project, make one the default, re-run the match by origin
docker compose exec -T app php artisan tinker --execute '
$gh = app(App\Domain\Integrations\Services\GitHubAccounts::class);
$work = App\Models\Integration::query()->github()->where("external_user_id", "my-work-login")->first();
$gh->assign(App\Models\Project::where("slug", "api")->first(), $work);
// $gh->makeDefault($work);
echo $gh->pinFromRemotes(), " projects pinned\n";'
```

- Linux, Windows with WSL2, or macOS with Docker Desktop or OrbStack
  (see [macOS](#macos)).
- Docker Engine with the `docker compose` plugin.
- 8 GB of RAM at least; 16 GB is comfortable. Cockpit itself uses
  about 600 MB. Each running project and each open Claude Code session
  adds a few hundred MB.
- Port 80 free on the host. Traefik serves every `*.localhost` there.
- A Claude account for Claude Code. You log in from the embedded
  terminal the first time.

`*.localhost` resolves to your machine in every modern browser, so you
don't need to edit `/etc/hosts`.

## Install

```bash
git clone https://github.com/danielsouzza/cockpit.git
cd cockpit
bin/cockpit install            # Traefik + Cockpit + MySQL, Redis, Mailpit
# or
bin/cockpit install --minimal  # Traefik + Cockpit only
```

The installer asks where your projects live (default `~/projects`).
Then open <http://cockpit.localhost> and add a project with
**+ Novo espaço** (new space). There is no login: Cockpit only listens
on `127.0.0.1`.

The installer is idempotent, so running it again is safe. It does the
following:

1. Creates `~/.cockpit` (hook token, Traefik dynamic config, GitHub
   token folder) and fills `.env` / `infra/.env` with your paths, your
   uid/gid, the docker socket group and random secrets. Values you already set are
   never overwritten.
2. Starts Traefik on the `proxy` docker network.
3. Builds and starts Cockpit and runs the migrations. Cockpit's own
   database is SQLite by default.
4. Registers any existing service containers from an older install, then
   installs the default services unless you passed `--minimal`.

To skip the question, set `COCKPIT_PROJECTS_DIR` before installing.
The folder is mounted into the containers, so changing it later means
editing `.env` and running `bin/cockpit up` again.

### macOS

The same command works on macOS with Docker Desktop or OrbStack. A few
things differ from Linux:

- The installer reads the Docker socket's group from inside a container
  (it pulls `alpine` once). There the socket belongs to `root`, so the
  app and agent-runner join group 0.
- Claude Code keeps its macOS login in the Keychain, which the
  containers can't read. Log in once in the embedded terminal; the
  login is saved in `~/.claude/.credentials.json`.
- `UseKeychain` in `~/.ssh/config` is ignored inside the containers, so
  git over SSH works with your usual config.
- Projects you add get a status hook (`php …/cockpit-hook.php`) in
  `.claude/settings.json`. If you also run Claude Code on the Mac in
  those projects, install PHP on the host (`brew install php`).

## Everyday commands

```bash
bin/cockpit up | down          # Cockpit itself
bin/cockpit infra up|down|ps   # Traefik
docker compose exec app php artisan services:adopt   # register existing service containers
docker compose exec app php artisan projects:add <folder> --name="My app"   # add a folder you already have
```

Services are plain containers named `cockpit-<name>`, with data in the
`cockpit-svc-<name>` volume. Stopping or removing Cockpit never touches
them.

To set Cockpit up from a terminal or let an agent do it (add existing
folders, services, Claude accounts, agent instructions), see
[docs/headless.md](docs/headless.md).

## How it fits together

```
browser ──► Traefik (:80) ──┬─► cockpit.localhost       Laravel + Inertia/React (app)
                            ├─► cockpit-ws.localhost    Reverb (live status)
                            ├─► <project>.localhost     each project's web container
                            └─► <service>.localhost     service UIs (Mailpit, pgAdmin…)

browser ══ WebSocket ══► agent-runner (:8090)  node-pty running the real `claude` CLI
browser ──► code-server (:8092)                VS Code for any project folder
app ◄──► whatsapp (:8093)                     optional WhatsApp channel for the assistant

Claude Code hooks ──► POST /api/agent-events ──► status badges
```

See [docs/architecture.md](docs/architecture.md) for the details:
domain modules, how projects are provisioned and how to add a service
type or a project template.

## Configuration

Most things work without configuration. These are the keys you might
change in `.env`:

| Key | Default | What it does |
| --- | --- | --- |
| `COCKPIT_PROJECTS_DIR` | `~/projects` | Where projects are created |
| `COCKPIT_INFRA_NETWORK` | `proxy` | Docker network shared by Traefik, projects and services |
| `DB_CONNECTION` | `sqlite` | Cockpit's own database. Point it at a service if you prefer |
| `COCKPIT_CODE_SERVER_URL` | `http://localhost:8092` | Embedded editor |
| `COCKPIT_TELEGRAM_API_URL` | `https://api.telegram.org` | Bot API base URL of the assistant's Telegram channel |
| `COCKPIT_WHATSAPP_URL` | `http://whatsapp:8093` | WhatsApp channel of the assistant. Empty turns it off |
| `COCKPIT_WHATSAPP_PREFIX` | `*Cockpit:*` | Prefix of the assistant's WhatsApp replies (set on the `whatsapp` container) |

For machine-specific changes, use `docker-compose.override.yml`, which
is git-ignored. Examples are extra mounts or WSLg audio for Claude Code
voice input.

## Security

Cockpit is a **single-user local tool** with no login:

- Every port (Traefik, agent-runner, code-server, Vite, services) is
  bound to `127.0.0.1`, so other machines on your network can't reach
  it. On WSL2 the Windows browser still can.
- The app and agent-runner mount the Docker socket, which gives root
  access to the host.
- The agent-runner mounts your `~/.claude`, `~/.ssh` and projects
  folder.

Don't change the port bindings to `0.0.0.0` or put Cockpit behind a
public proxy: anyone who reaches it controls your machine.

## Development

```bash
docker compose exec app php artisan test   # Pest; always SQLite in-memory
docker compose exec app ./vendor/bin/pint
docker compose exec node npm run build
```

Tests refuse to run against anything other than an in-memory SQLite
database (`tests/TestCase.php`). That protects the database you use
day to day. External commands (`docker`, `git`) are faked with
`Process::fake()`.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[MIT](LICENSE)
