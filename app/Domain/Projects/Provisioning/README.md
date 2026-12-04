# Domain/Projects/Provisioning — "Novo projeto"

Dashboard → **+ Novo projeto** (`/projects/new`). Duas origens, mesmo pipeline:

- **Template** — pastas em `templates/` (ver `templates/README.md`).
  `composer create-project --no-install --no-scripts` num container
  `composer:2` descartável (sem PHP no host), depois instala de verdade
  dentro do container do próprio projeto.
- **Clonar do GitHub** — lista os repos do token de Integrações → GitHub
  (ou URL colada). Clona por HTTPS com o token (o `app` não tem chave
  SSH) e deixa o `origin` em SSH, igual aos outros projetos.

## Pipeline (`ProjectProvisioner`, job `ProvisionProject`)

1. Pasta: precisa ficar **direto** em `COCKPIT_PROJECTS_DIR` — é o único
   diretório montado com o mesmo path em `app`/`agent-runner`/`code-server`.
2. Qual stack:
   - Laravel (`artisan` + `composer.json`) → `LaravelStack` (passos 3–6);
   - senão, compose escolhido no formulário → `ComposeStack` (abaixo);
   - senão só registra.
3. `LaravelStack`:
   - sem compose → `templates/_stacks/laravel/` (Dockerfile php:8.3-apache
     com www-data = uid 1000, compose base com `database`/`mailhog` que
     rodam sozinhos via `--profile standalone`)
   - `vite.config` sem `server:` (só template) → host 0.0.0.0, porta de
     `VITE_PORT`, HMR em localhost
   - `.env` a partir do `.env.example`: APP_URL `{slug}.localhost` +
     variáveis dos serviços escolhidos (banco, redis, mail — ver
     `app/Domain/Services`; descomenta as `# DB_*` dos starter kits)
   - `docker-compose.override.yml` (gitignored) gerado lendo `docker
     compose config`: web (`app`/`laravel.test`/…) sem portas, na rede
     `proxy`, label Traefik; Vite na porta reservada (5200–5299, mesmo
     número dos dois lados); serviços locais de infra em `standalone`.
     Override que já existe não é tocado.
4. `ServiceDatabases`: banco + usuário no serviço de banco escolhido
   (root do serviço, SQL por stdin); o projeto fica ligado ao serviço.
5. Template: `git init -b main` + commit inicial com o seu
   `~/.gitconfig` (montado read-only no `app`).
6. `up --build`, `composer install`, `key:generate`, `npm install`,
   `migrate` (opcional), `up -d`, e confere `{slug}.localhost` pelo Traefik.
7. `ProjectOnboardingService::register()` — hooks + linha `projects`.
8. Opcional (template): cria repo no GitHub e faz push. Falha aqui só avisa.

Falhou → desfaz só o que **este** run criou: containers (`down -v`),
banco (se foi ele que criou) e a pasta.

Roda no worker `provision-worker` (supervisord, conexão de fila
`provisioning`, como `www-data` = uid do host) — separado do worker
normal pra um build de minutos não travar sync de tarefas etc. Log vai
pra `project_provisions.log`; a tela `/provisions/{id}` faz poll.

## Qualquer stack com compose (`ComposeStack`)

Modelo do Dokploy: o formulário pergunta, o Cockpit aplica por cima sem
tocar em arquivo versionado.

- Ao escolher repo/branch, `GET /github/inspect` (`RepoInspector`) faz
  clone raso descartável e roda `docker compose -f X --profile '*'
  config` em cada `*compose*.y*ml` da raiz → serviços, entrada sugerida
  (quem publica a 80 / `frontend`/`web`/…), porta interna e variáveis
  sugeridas: `localhost`/`127.0.0.1` ou o host usado com a porta
  publicada da entrada → `{host}`; `*PORT*` = porta publicada → `80`.
- Provisionamento: `docker-compose.override.yml` (portas do host
  `!reset`, Traefik + rede `proxy` na entrada, variáveis em
  `environment:` com `{host}` = `{slug}.localhost`) e `.env` da raiz com
  `COMPOSE_FILE=<arquivo>:docker-compose.override.yml` (nome fora do
  padrão) / `COMPOSE_PROFILES`. Tudo em `.git/info/exclude`.
- Banco/redis do próprio compose continuam ligados (não publicam porta
  no host depois do override). `up -d --build` e health check pelo
  Traefik com espera maior (primeiro start costuma migrar/seedar).

Laravel clonado também usa `.git/info/exclude` (não o `.gitignore`
deles); Vite dentro do container web com porta fixa no config →
`vite.config.cockpit.*` montado só no container (ver `LaravelStack`).

## Android nativo (`AndroidStack`)

Repo com `settings.gradle(.kts)` + módulo com `com.android.application`
(sem `react-native`/`expo`/`@capacitor/core` no `package.json` — esses são
híbridos). Detecção em `StackDetector` (ordem: Laravel → Android → Node),
o mesmo usado pelo formulário (`RepoInspector`), pelo provisionador e pelo
`status` do MCP. Plano e riscos: `docs/plano-android-nativo.md`.

- Override local com dois serviços:
  - `build` — `cockpit/android-build:<jdk>` parado; `./gradlew` roda por
    `docker compose exec build`. SDK e cache do Gradle em volumes
    **externos** compartilhados (`cockpit-android-sdk`, `cockpit-gradle`):
    sobrevivem ao `down -v` do rollback.
  - `emulator` — `cockpit/android-emulator:<api>-<imagem>`: emulador
    headless com `/dev/kvm` + ws-scrcpy (porta 8000, único no Traefik →
    `slug.localhost` é a tela). Monta o projeto só leitura e instala o APK
    com o adb de dentro: adb nunca vai pra rede.
- Imagens em `docker/android/`, construídas uma vez por máquina
  (`AndroidImages`, passo próprio do job — baixam alguns GB). Versões e
  limites em `config/cockpit.php` (`android.*`). JDK pelo AGP detectado.
- Depois de registrar: primeiro build (aquece o cache do Gradle). Falha
  aí só avisa.
- `projects.stack = android` decide o resto: preview em modo aparelho
  (`AndroidPreview.jsx`) e as ferramentas `android_*` do MCP `cockpit` no
  lugar das `preview_*`. Operações no aparelho: `Domain/Projects/Android`
  (`AndroidDevice`, `UiHierarchy`, `GradleOutput`).
- Emulador por projeto, criado sob demanda: projeto Android nasce sem
  emulador (override só com `build`). O preview mostra um formulário
  (API + largura × altura px, dpi) — sem modelos prontos; salvar grava
  `projects.android_device` (`AndroidDeviceProfile`), refaz o override com
  o serviço `emulator` (tela em `EMULATOR_WIDTH/HEIGHT/DENSITY`, AVD no
  volume `avd` do projeto) e sobe. Mudar depois recria só o emulador; tela
  diferente descarta o snapshot (cold boot). Sem tela, ferramentas que
  usam o emulador recusam com aviso. `configurar_android(largura, altura,
  dpi, api)` faz o mesmo pelo Claude.
- API do emulador: lista em `cockpit.android.api_levels`, sugerida pela
  compileSdk do app; abaixo do minSdk é recusada. A imagem do emulador
  não traz system image: `AndroidImages::ensureSystemImage` baixa a da
  API (~1 GB, uma vez por máquina) pro volume `cockpit-android-sdk`, que
  o emulador monta só leitura. Um AVD por API; trocar apaga o anterior.
- Projeto existente: `configurar_android` (MCP) faz o mesmo sem clonar.
- Instância (worktree) de projeto Android: recusada por enquanto (um
  emulador por projeto).
