<?php

// Home do usuário NO HOST (não o $HOME do container — /var/www no `app`).
// Todo path montado do host nos containers usa os mesmos paths absolutos
// dos dois lados, então isso vale igual dentro e fora. Gravado no .env
// pelo bin/cockpit install.
$hostHome = rtrim((string) env('COCKPIT_HOST_HOME', '/home/'.get_current_user()), '/');
$projectsDir = rtrim((string) env('COCKPIT_PROJECTS_DIR', $hostHome.'/projects'), '/');

return [

    /*
    |--------------------------------------------------------------------
    | Paths do host
    |--------------------------------------------------------------------
    |
    | host_home: ~ do usuário no host. projects_dir: pasta raiz onde
    | projetos novos (template/clone) são criados por padrão — a mesma
    | montada em agent-runner/code-server/app com o mesmo path absoluto.
    |
    */
    'host_home' => $hostHome,
    'projects_dir' => $projectsDir,

    /*
    |--------------------------------------------------------------------
    | Hook token
    |--------------------------------------------------------------------
    |
    | Shared secret used for every local service-to-service call in this
    | system: the hook script posting to POST /api/agent-events, Laravel
    | asking agent-runner to spawn a session, and — since the terminal's
    | WebSocket connects browser-straight-to-agent-runner, bypassing
    | Laravel entirely — this token is also handed to the browser (see
    | 'agent_runner_ws_url' below) so it can authenticate that connection
    | itself. One secret, read from the same file everywhere
    | (~/.cockpit/hook_token). Fine for a single-user local tool; would
    | need a scoped per-session token instead of the master secret if
    | this ever stopped being single-user local.
    |
    */
    'hook_token' => env('COCKPIT_HOOK_TOKEN'),

    /*
    |--------------------------------------------------------------------
    | Agent runner URL (server-side)
    |--------------------------------------------------------------------
    |
    | Base URL Laravel uses to ask agent-runner to spawn a terminal
    | process. agent-runner is a normal `docker compose` service now
    | (see docker-compose.yaml) with the host's `~/.claude` and
    | `~/projects` bind-mounted in — so from inside the `app` container
    | this default is overridden to the Docker Compose service DNS name
    | (http://agent-runner:8090, see docker-compose.override.yml). The
    | bare default here only matters for a host PHP process (`php
    | artisan tinker`, etc.). See agent-runner/README.md.
    |
    */
    'agent_runner_url' => env('COCKPIT_AGENT_RUNNER_URL', 'http://127.0.0.1:8090'),

    /*
    |--------------------------------------------------------------------
    | Agent runner WebSocket URL (browser-side)
    |--------------------------------------------------------------------
    |
    | What the browser connects to directly for the terminal's byte
    | stream — never proxied through Laravel/Reverb. Always the
    | machine's own address from the browser's point of view, regardless
    | of whether Laravel itself is answering from inside a container.
    |
    */
    'agent_runner_ws_url' => env('COCKPIT_AGENT_RUNNER_WS_URL', 'ws://localhost:8090'),

    /*
    |--------------------------------------------------------------------
    | Cockpit's own host path
    |--------------------------------------------------------------------
    |
    | The absolute path to THIS repo on the HOST — same one that goes
    | into the hook command Cockpit writes into every onboarded
    | project's .claude/settings.json ("php {host_path}/scripts/
    | cockpit-hook.php"). Also just a host path, not base_path() (always
    | /var/www inside any container) — see
    | ProjectOnboardingService.
    |
    */
    'host_path' => env('COCKPIT_HOST_PATH', $projectsDir.'/cockpit'),

    /*
    |--------------------------------------------------------------------
    | code-server URL (browser-side)
    |--------------------------------------------------------------------
    |
    | Fase 7's embedded editor — one shared code-server container (see
    | docker-compose.yaml), not one per project. Browser connects
    | directly, same reasoning as agent_runner_ws_url — Laravel is
    | never in this path, just needs to know the machine's own address
    | to build the iframe src (`?folder=` picks the project per visit).
    |
    */
    'code_server_url' => env('COCKPIT_CODE_SERVER_URL', 'http://localhost:8092'),

    /*
    |--------------------------------------------------------------------
    | GitHub dentro do code-server
    |--------------------------------------------------------------------
    |
    | Integrações → GitHub grava o token em {github_token_dir}/token
    | (montado no `app` e no `code-server`, mesmo diretório do host) e
    | reinicia o container abaixo pra ele subir com GITHUB_TOKEN — ver
    | GitHubEditorAuthService.
    |
    */
    'github_token_dir' => env('COCKPIT_GITHUB_TOKEN_DIR', $hostHome.'/.cockpit/github'),
    'code_server_container' => env('COCKPIT_CODE_SERVER_CONTAINER', 'cockpit-code-server-1'),

    /*
    |--------------------------------------------------------------------
    | Traefik — sessões de preview isoladas
    |--------------------------------------------------------------------
    |
    | Diretório que o Traefik de infra/docker-compose.yml lê via file provider
    | (`--providers.file.directory`), montado no container `app` no mesmo
    | caminho — ver PreviewRouteService. A API (`--api.insecure`) é usada
    | só pra descobrir o service de cada projeto; `traefik` é o nome do
    | container na rede `proxy`.
    |
    */
    'traefik_dynamic_dir' => env('COCKPIT_TRAEFIK_DYNAMIC_DIR', $hostHome.'/.cockpit/traefik'),
    'traefik_api_url' => env('COCKPIT_TRAEFIK_API_URL', 'http://traefik:8080'),

    /*
    |--------------------------------------------------------------------
    | Infra
    |--------------------------------------------------------------------
    |
    | Docker network shared by Traefik, the projects' web containers and
    | the service containers (Services page). `legacy` holds the root
    | credentials of the old fixed infra (infra-mysql, infra-postgres,
    | infra-pgadmin) so `php artisan services:adopt` can register them.
    |
    */
    /*
    | Projeto parado no limite de uso volta sozinho ("continue") quando uma
    | conta libera, mas só se parou há menos destes minutos. Mais que isso, o
    | cache do prompt (1h) já venceu: a volta regravaria a conversa inteira e
    | continuaria um trabalho que o usuário pode nem querer mais, então o
    | assistente pergunta. O assistente sempre volta sozinho.
    */
    'resume_auto_within' => (int) env('COCKPIT_RESUME_AUTO_WITHIN', 60),

    'infra' => [
        'network' => env('COCKPIT_INFRA_NETWORK', 'proxy'),
        'legacy' => [
            'mysql' => env('INFRA_MYSQL_ROOT_PASSWORD', 'password'),
            'postgres' => env('INFRA_POSTGRES_PASSWORD', 'password'),
            'pgadmin_email' => env('INFRA_PGADMIN_EMAIL', 'admin@admin.com'),
            'pgadmin_password' => env('INFRA_PGADMIN_PASSWORD', 'password'),
        ],
    ],

    /*
    |--------------------------------------------------------------------
    | Delegar edições (Configurações → Projetos)
    |--------------------------------------------------------------------
    |
    | Modelo do subagente "editor" (App\Domain\Agents\EditorDelegation):
    | a família ("sonnet" acompanha a versão nova) ou um id completo.
    |
    */
    'delegation' => [
        'model' => env('COCKPIT_EDITOR_MODEL', 'sonnet'),
    ],

    /*
    |--------------------------------------------------------------------
    | Android nativo
    |--------------------------------------------------------------------
    |
    | Imagens do Cockpit (docker/android/), construídas uma vez na máquina
    | e usadas por todos os projetos Android — ver AndroidStack e
    | docs/plano-android-nativo.md. `jdk` mapeia a versão maior do Android
    | Gradle Plugin pra JDK (a 1ª chave <= AGP vence); a imagem de build
    | de cada JDK é construída quando um projeto precisa dela.
    | Limites do emulador: renderização é por CPU (sem GPU no WSL).
    |
    */
    'android' => [
        // API padrão do emulador (o formulário sugere a compileSdk do app).
        'api_level' => (int) env('COCKPIT_ANDROID_API', 34),
        // APIs que o emulador oferece (system image google_apis x86_64
        // existente; não há 27). Baixada sob demanda pro volume do SDK.
        'api_levels' => [
            36 => 'Android 16', 35 => 'Android 15', 34 => 'Android 14', 33 => 'Android 13',
            32 => 'Android 12L', 31 => 'Android 12', 30 => 'Android 11', 29 => 'Android 10',
            28 => 'Android 9', 26 => 'Android 8.0', 25 => 'Android 7.1', 24 => 'Android 7.0',
        ],
        'system_image' => env('COCKPIT_ANDROID_SYSTEM_IMAGE', 'google_apis'),
        'build_tools' => env('COCKPIT_ANDROID_BUILD_TOOLS', '34.0.0'),
        'cmdline_tools' => env('COCKPIT_ANDROID_CMDLINE_TOOLS', '11076708'),
        'ws_scrcpy_ref' => env('COCKPIT_ANDROID_WS_SCRCPY', 'v0.8.1'),
        'jdk' => [8 => 17, 7 => 11, 0 => 11],
        'default_jdk' => 17,
        'emulator' => [
            'cpus' => (int) env('COCKPIT_ANDROID_EMULATOR_CPUS', 4),
            'ram_mb' => (int) env('COCKPIT_ANDROID_EMULATOR_RAM_MB', 3072),
            // Teto do container (emulador + ws-scrcpy + overhead do QEMU).
            'mem_limit' => env('COCKPIT_ANDROID_EMULATOR_MEM_LIMIT', '6g'),
        ],
        // Volumes externos compartilhados entre projetos: sobrevivem ao
        // `down -v` do rollback.
        'volumes' => [
            'sdk' => 'cockpit-android-sdk',
            'gradle' => 'cockpit-gradle',
        ],
        'boot_timeout' => (int) env('COCKPIT_ANDROID_BOOT_TIMEOUT', 300),
        'build_timeout' => (int) env('COCKPIT_ANDROID_BUILD_TIMEOUT', 1800),
    ],

    /*
    |--------------------------------------------------------------------
    | Voice assistant (nome configurável em Configurações)
    |--------------------------------------------------------------------
    |
    | A real `claude` session in its own folder that delegates spoken
    | instructions to the right project through the `projects` MCP server
    | (agent-runner/src/mcp/projects.mjs). `dir` is mounted at the same
    | path in app and agent-runner. `mcp_command` runs inside
    | agent-runner. See app/Domain/Assistant/README.md.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Tamanho da conversa (gasto de tokens)
    |--------------------------------------------------------------------------
    |
    | Cada turno relê a conversa inteira (do cache, 0,1x; cache frio regrava
    | tudo, 2x com TTL de 1h), então o tamanho multiplica o gasto. O próprio
    | Claude Code compacta, ajustado por variáveis de ambiente no spawn
    | (agent-runner/src/contextBudget.mjs):
    |   window      CLAUDE_CODE_AUTO_COMPACT_WINDOW (mínimo 100 mil)
    |   pct         CLAUDE_AUTOCOMPACT_PCT_OVERRIDE (% da janela; null = padrão)
    |   sleep       CLAUDE_CODE_SLEEP_COMPACT: ociosa, resume antes de o cache vencer
    |   min_tokens  CLAUDE_CODE_IDLE_COMPACT_MIN_TOKENS (abaixo disso não compacta)
    | O assistente só precisa do fio recente (o estado vive no Cockpit); o
    | projeto guarda o trabalho, compactando com resumo.
    |
    */
    'context' => [
        'assistant' => [
            'window' => (int) env('COCKPIT_ASSISTANT_CONTEXT_WINDOW', 100000),
            'pct' => 60,
            'sleep' => true,
            'min_tokens' => 30000,
            // Ferramentas do MCP carregadas na abertura (ENABLE_TOOL_SEARCH=false):
            // adiadas, cada sessão nova ou compactação gastava um turno a mais
            // só pra achá-las (65 ToolSearch em 3 dias). No prefixo, ficam em cache.
            'tool_search' => false,
        ],
        'project' => [
            'window' => (int) env('COCKPIT_PROJECT_CONTEXT_WINDOW', 200000),
            'pct' => null,
            'sleep' => true,
            'min_tokens' => 60000,
        ],
        // Passou da janela nesta proporção: a compactação não está agindo, o assistente avisa.
        'warn_ratio' => 1.25,
        // Trocar de conta regrava a conversa inteira na conta nova (o cache
        // é por conta). Quando a conta passa desta fração de uso (5h ou
        // semana, do rate_limit_event), as conversas com pelo menos
        // precompact_min tokens compactam nela, com o cache ainda quente:
        // na troca sobra o resumo. Uma vez por sessão e janela.
        'precompact_at' => (float) env('COCKPIT_PRECOMPACT_AT', 0.85),
        'precompact_min' => (int) env('COCKPIT_PRECOMPACT_MIN', 60000),
    ],

    'assistant' => [
        // Padrão; o nome de verdade se troca em Configurações (Setting assistant.name).
        'name' => env('COCKPIT_ASSISTANT_NAME', 'Assistente'),
        // ~/.cockpit/jarvis era o nome antigo: segue valendo até o bin/cockpit renomear.
        'dir' => env('COCKPIT_ASSISTANT_DIR', ! is_dir($hostHome.'/.cockpit/assistant') && is_dir($hostHome.'/.cockpit/jarvis') ? $hostHome.'/.cockpit/jarvis' : $hostHome.'/.cockpit/assistant'),
        'mcp_command' => ['node', '/app/src/mcp/projects.mjs'],
        'elevenlabs' => [
            'model' => env('COCKPIT_ELEVENLABS_MODEL', 'eleven_flash_v2_5'),
            // "Adam" — a stock multilingual voice; override per integration.
            'voice_id' => env('COCKPIT_ELEVENLABS_VOICE_ID', 'pNInz6obpgDQGcFmaJgB'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Canal WhatsApp do assistente
    |--------------------------------------------------------------------------
    |
    | O container `whatsapp` (whatsapp/ na raiz). Vazio desliga o canal: o
    | dock não mostra o botão e nenhuma resposta é repassada. Ver
    | app/Domain/Assistant/README.md, "Canal WhatsApp".
    |
    */
    'whatsapp' => [
        'url' => env('COCKPIT_WHATSAPP_URL', 'http://whatsapp:8093'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Canal Telegram do assistente
    |--------------------------------------------------------------------------
    |
    | Bot da Bot API, por long polling (telegram:poll no supervisord): não
    | precisa de URL pública. O token e o chat pareado ficam no banco
    | (Configurações). Ver app/Domain/Assistant/README.md, "Canal Telegram".
    |
    */
    'telegram' => [
        'api_url' => env('COCKPIT_TELEGRAM_API_URL', 'https://api.telegram.org'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Manter o computador acordado
    |--------------------------------------------------------------------------
    |
    | Pasta compartilhada com o ajudante do host (bin/cockpit-awake): aqui
    | se grava o pedido, lá se segura o computador acordado. Montada no
    | container do app no mesmo caminho do host. Ver app/Domain/Host/KeepAwake.php.
    |
    */
    'awake' => [
        'dir' => env('COCKPIT_AWAKE_DIR', $hostHome.'/.cockpit/awake'),
    ],

];
