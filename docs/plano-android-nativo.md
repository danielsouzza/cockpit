# Plano — projetos Android nativo no Cockpit

Status: v1 implementada (2026-12-03). Ver §10 (o que mudou em relação a
este plano, medições e pendências).

## 1. Objetivo

Um projeto Android nativo (Gradle, Kotlin/Java) entra no Cockpit como
qualquer outro:

- aparece na sidebar, com terminal do Claude, status e aprovações;
- **preview**: a tela de um emulador Android, ao vivo, no painel de preview,
  clicável e com teclado;
- ciclo de trabalho: o Claude edita → build + instala (`gradlew installDebug`)
  → o app reabre no emulador. Não há hot reload: cada mudança é rebuild
  incremental (~10–40 s com cache quente);
- o Claude **vê e usa o app sozinho** (ferramentas `android_*`, equivalentes
  às `preview_*` da web): ler a tela como texto, tocar, digitar, voltar,
  print, logcat.

Fora do escopo da v1: iOS, dispositivo físico (USB/Wi-Fi), Play Store /
Google Play Services, testes instrumentados em massa, worktree com
emulador próprio (ver §8, R9).

## 2. Princípios (não negociáveis)

1. **Override, não editar.** Nada versionado do projeto muda. Tudo vai em
   `docker-compose.override.yml` + `.env` da raiz, listados em
   `.git/info/exclude` (igual a `NodeStack`/`ComposeStack`). Nem
   `local.properties`: o SDK chega por `ANDROID_HOME` no container.
2. **Imagens são do Cockpit, não do projeto.** Dockerfiles em
   `docker/android/`, construídos uma vez e compartilhados por todos os
   projetos Android (`cockpit/android-build`, `cockpit/android-emulator`).
   Nada de SDK de 8 GB por projeto.
3. **Um lugar decide o stack.** Hoje a detecção está repetida em 4 pontos
   (ProjectProvisioner, RepoInspector, SetupTools::status, New.jsx). Antes
   de somar Android, isso vira um registro único (Fase 0).
4. **Ferramentas por tipo de projeto.** Projeto Android não recebe
   `preview_*` (agiriam na página do visualizador, não no app); recebe
   `android_*`. Nunca as duas.
5. **Testável sem emulador.** Lógica pura (detecção, geração do compose,
   parser da árvore de UI, mapeamento de toque) em classes sem I/O, com
   teste unitário. Só o adaptador `adb` fala com processo.

## 3. Arquitetura proposta

```
projeto Android (pasta)            imagens do Cockpit (docker/android/)
 └─ docker-compose.override.yml    ├─ build.Dockerfile     JDK + SDK + Gradle
     ├─ build     (rede default)   └─ emulator.Dockerfile  emulador + AVD
     ├─ emulator  (rede default, /dev/kvm)
     └─ screen    (rede default + proxy, Traefik → slug.localhost)
                       │ ws-scrcpy: vídeo H.264 + toque/teclado via WebSocket
                       ▼
               painel de preview (iframe, modo "dispositivo")

Claude do projeto ─ MCP cockpit android_* ─► /api/setup/android/*
   └─ AndroidDevice (PHP) ─► docker compose exec emulator adb …
```

### Serviços do override

| Serviço | Imagem | Faz | Rede | Notas |
| --- | --- | --- | --- | --- |
| `build` | `cockpit/android-build:<jdk>` | `./gradlew`; `adb` cliente (instala no `emulator`) | default | projeto em `/app`, uid:gid do dono da pasta, cache Gradle em volume **externo** compartilhado `cockpit-gradle` (sobrevive ao `down -v`) |
| `emulator` | `cockpit/android-emulator:<api>` | emulador headless (`-no-window -gpu swiftshader_indirect -no-audio -no-boot-anim`), adb em 5555 | default (**nunca** `proxy`) | `devices: /dev/kvm`, `group_add: <gid kvm>`, `mem_limit`/`cpus` de `config/cockpit.php`, AVD em volume do projeto (snapshot de boot rápido) |
| `screen` | ws-scrcpy (na imagem do emulador ou própria) | página web com a tela | default + `proxy` | único com label Traefik (`Host(slug.localhost)`, roteador com nome do slug → `previewHost()` funciona sem mudança) |

Nomes fixos de serviço (`build`, `emulator`, `screen`) num lugar só
(constantes do `AndroidStack`). Sem `container_name` (colide em worktree).
Sem porta publicada no host.

### Visualizador da tela: ws-scrcpy vs noVNC

| | ws-scrcpy | noVNC (ex.: `budtmo/docker-android`) |
| --- | --- | --- |
| Fluidez | vídeo H.264, baixa latência | frames VNC, perceptivelmente travado |
| Toque/teclado | nativo (scrcpy) | via mouse VNC |
| Manutenção | projeto menos ativo, deps nativas Node | imagem pronta e madura |

Decisão: **ws-scrcpy**, validado no spike (Fase 1). Se o spike falhar,
noVNC como plano B — o resto do plano não muda (só a imagem do `screen`).

## 4. Fases

Cada fase termina com testes verdes e algo utilizável. Ordem pensada pra
o risco maior (infra) ser provado antes do código que depende dele.

### Fase 0 — Refatoração: registro de stacks (sem Android ainda)

Por quê: somar um 4º stack em 4 cadeias `if/elseif` duplicadas é o que
torna a manutenção cara. Comportamento atual **não muda**.

- `App\Domain\Projects\Stacks\ProjectStack` (interface):
  `key()`, `label()`, `detect(string $path): ?StackDetection`,
  `configure(Project|path, options, replace)`, `readiness()`,
  `setupHint()` (texto pro prompt do SetupSession), `agentTools()`
  (`web` | `android`).
- `StackRegistry` com ordem explícita e documentada
  (Laravel → Android → Node; compose é escolha do formulário, não detecção).
- Adaptar `LaravelStack` e `NodeStack` à interface (wrappers finos no
  começo; sem reescrever a lógica deles).
- Trocar as 4 detecções por `StackRegistry::detect()`:
  `ProjectProvisioner` (:92/:163), `RepoInspector::inspect`,
  `SetupTools::status`, e o JSON que alimenta `New.jsx`.
- `projects.stack` (string, nullable): gravado quando o Cockpit configura
  o projeto; `null` = detecta pelo arquivo (projetos antigos). É o que
  painel, MCP e agent-runner consultam — sem reler arquivos a cada request.
- Corrigir de passagem a inconsistência slug × `previewHost()`
  (`healthCheck`, `SetupTools::check/status`, prompts do SetupSession,
  saída do provisioner usam `{slug}.localhost` fixo).
- Testes: teste de caracterização da escolha de stack no
  `ProjectProvisioner` (hoje **não existe**) escrito **antes** da troca;
  `NodeStackTest`/`ComposeStackTest`/`ProjectSetupApiTest` continuam verdes.

### Fase 1 — Spike de infra (descartável, fora do código do Cockpit)

Já verificado: `/dev/kvm` existe no WSL e abre dentro de container
(`docker run --device /dev/kvm` → ok); 31 GB RAM, 16 CPUs, ~800 GB livres.

Validar, num compose solto em `~/scratch`:
1. emulador API 34 x86_64 sobe com KVM em < 60 s (frio) e < 15 s (snapshot);
2. ws-scrcpy atrás do Traefik, **com o middleware `cockpit-cookies`
   global** (plugin `samesitenone`), dentro de iframe: vídeo + toque +
   teclado funcionam;
3. `gradlew installDebug` a partir de outro container instala no emulador
   pela rede do compose;
4. consumo real de RAM/CPU parado e em uso (swiftshader é CPU).

Saída: números medidos + decisão ws-scrcpy/noVNC registrada neste doc.
**Se 1 ou 2 falharem, parar e rever o plano antes da Fase 2.**

### Fase 2 — Imagens do Cockpit

- `docker/android/build.Dockerfile`: Temurin JDK (17 e 21 como tags),
  `cmdline-tools`, `platform-tools`, `build-tools`/`platforms` da API
  alvo; `ANDROID_HOME`; usuário não-root.
- `docker/android/emulator.Dockerfile`: emulator + system image
  `google_apis;x86_64` (sem Play Store), AVD criado no build; entrypoint
  que sobe o emulador e o ws-scrcpy, com healthcheck `sys.boot_completed`.
- `App\Domain\Projects\Android\AndroidImages`: garante as imagens
  (`docker image inspect` → senão `docker build`, com log no
  `ProvisionRun`). Versões em `config/cockpit.php` (`android.*`), nunca
  espalhadas no código.
- Licenças do SDK aceitas no build (`sdkmanager --licenses`) — ver R7.

### Fase 3 — `AndroidStack`

- `detect()`: `settings.gradle(.kts)` + algum `build.gradle(.kts)` com
  plugin `com.android.application`. Extrai (melhor esforço, regex, sem
  executar Gradle): `applicationId`, `compileSdk`, `minSdk`, versão do AGP
  → escolhe JDK (AGP ≥ 8 → 17; tabela em config). Projeto com
  `package.json` + Android (Capacitor/RN) **não** é Android nativo:
  regra explícita + teste.
- `compose()` (pura, testável): gera o override da tabela §3.
- `configure()`: escreve override + `.env` (`COMPOSE_FILE`,
  `COMPOSE_PROFILES`), `LocalFiles::exclude`, grava `projects.stack`.
  Mesma regra do NodeStack: override existente e versionado → recusa.
- `readiness()`: `adb wait-for-device` + `getprop sys.boot_completed` =
  1, **depois** o check HTTP do `screen` pelo Traefik (o HTTP sozinho dá
  200 antes do Android bootar).
- Preflight: sem `/dev/kvm` legível → erro claro ("habilite
  virtualização aninhada no WSL"), não um timeout genérico.
- Entradas:
  - **Novo projeto → Clonar do GitHub**: `RepoInspector` retorna
    `android`; `New.jsx` mostra "Android nativo" (sem campos de porta/
    comando); `StoreProvisionRequest` aceita `runtime=android`.
  - **Projeto existente**: ferramenta MCP `configurar_android` (mesmo
    padrão de `configurar_node`), e `status` mostra o Android detectado.
  - Provisionamento: build das imagens (1ª vez), `up`, primeiro
    `gradlew assembleDebug` (aquece cache), `installDebug`, readiness.
    Rollback já cobre (`$hasContainers`).
- Timeouts: build das imagens fora do `compose up` (passo próprio, até o
  limite do job de 3600 s); o `up` em si fica curto.
- Testes: `AndroidStackTest` (detecção com fixtures de projetos Kotlin
  DSL/Groovy/multi-módulo/Capacitor, YAML gerado), feature de
  provisionamento com `Process::fake`.

### Fase 4 — Preview em modo dispositivo

- `SessionController` manda `project.stack` pra página.
- `PreviewPanel` (`Terminal.jsx`, hoje ~250 linhas inline): extrair pra
  `resources/js/Components/preview/` (`PreviewPanel`, `WebToolbar`,
  `DeviceToolbar`) antes de ramificar — evita `if (android)` espalhado.
- Modo dispositivo: sem abas de sessão (`+` some: um emulador só), sem
  barra de URL; barra com Voltar, Home, Apps recentes, Girar, **Reinstalar**
  (build + install), **Reabrir app**, estado (iniciando / pronto / build
  rodando). iframe com URL direta do stream
  (`#!action=stream&udid=…`), sem a lista de dispositivos do ws-scrcpy.
- `PreviewRouteService`/sessões isoladas: desligado pra Android.
- Botões chamam as mesmas rotas que as ferramentas do Claude (Fase 5) —
  uma implementação, dois clientes.

### Fase 5 — Ferramentas `android_*` do Claude

- PHP: `App\Domain\Projects\Android\AndroidDevice` (adaptador: monta e
  roda `docker compose exec -T emulator adb …`), `UiHierarchy` (pura:
  XML do `uiautomator dump` → árvore de texto com `[ref=N]`, mesma cara
  do `preview_snapshot`; guarda ref → bounds), `AndroidController` em
  `/api/setup/android/*`.
- MCP `cockpit.mjs`: na inicialização consulta o stack do projeto e
  registra **ou** `preview_*` **ou** `android_*`. Ferramentas:

  | Ferramenta | adb |
  | --- | --- |
  | `android_snapshot` | `uiautomator dump` → texto com refs |
  | `android_tap` (ref ou x,y) | `input tap` no centro dos bounds |
  | `android_type` / `android_key` | `input text` / `input keyevent` (BACK, HOME, ENTER…) |
  | `android_swipe` / `android_scroll` | `input swipe` |
  | `android_screenshot` | `exec-out screencap -p` → conteúdo **imagem** do MCP (hoje só texto) |
  | `android_logcat` | `logcat -d` filtrado pelo pid do app / crash |
  | `android_instalar` | build + install + launch, saída resumida nos erros de compilação |
  | `android_abrir` / `android_reiniciar_app` | `am start` / `am force-stop` |
  | `android_wait` | espera texto aparecer/sumir na árvore |

- Não passa pelo navegador (diferente do `preview_*`): funciona com o
  preview fechado.
- Gradle longo: `android_instalar` com timeout próprio (não o de 900 s do
  `executar`) e saída cortada **no erro**, não nas primeiras 6000 chars.
- Instruções do servidor MCP e prompt do `SetupSession` ganham variante
  Android (`setupHint()` do stack).
- Testes: `UiHierarchyTest` com dumps reais salvos como fixture;
  controller com `Process::fake`.

### Fase 6 — Acabamento

- Sidebar/dashboard: status "iniciando emulador" (readiness), não só
  container de pé.
- Iniciar/parar o projeto no dashboard sobe/derruba o emulador (com
  snapshot salvo no stop gracioso).
- READMEs: `Domain/Projects/README.md`, `Provisioning/README.md`,
  `docs/architecture.md` (seção Android).

## 5. Partes impactadas

| Área | Arquivos | Mudança |
| --- | --- | --- |
| Provisionamento | `Provisioning/ProjectProvisioner.php`, `RepoInspector.php`, `LocalFiles.php`, `ProvisionRun.php` | registro de stacks, ramo Android, build de imagens |
| Stacks | `LaravelStack.php`, `NodeStack.php`, `ComposeStack.php` (`traefikYaml`), **novo** `Stacks/`, **novo** `Android/` | interface comum; AndroidStack |
| Setup/MCP | `Setup/SetupTools.php`, `Setup/SetupSession.php`, `Api/ProjectSetupController.php`, `routes/api.php`, `agent-runner/src/mcp/cockpit.mjs` | `configurar_android`, `android_*`, gating de ferramentas |
| Preview | `Pages/Projects/Terminal.jsx` (PreviewPanel, usePreviewAgentBridge), `SessionController.php`, `PreviewRouteService.php` | modo dispositivo, sem sessões isoladas |
| Formulário | `Pages/Projects/New.jsx`, `StoreProvisionRequest.php`, `NewProjectController.php` | runtime `android` |
| Modelo | migration `projects.stack`, `Project.php` | coluna + cast/helper |
| Docker | **novo** `docker/android/*.Dockerfile`, `config/cockpit.php` (`android.*`) | imagens e limites |
| Status | `ProjectDockerService.php`, `Presenters/SpaceTree.php` | readiness do emulador |
| Worktree | `WorktreeInstanceService.php` | v1: bloquear instância Android com mensagem clara |
| Docs | READMEs de domínio, `docs/architecture.md` | |

Não muda: agent-runner (PTY/chat), hooks, aprovações, assistente, plugin
Traefik (injeção do `preview-agent.js` na página do ws-scrcpy é inócua
quando `preview_*` não é registrado — ver R5).

## 6. Riscos

| # | Risco | Prob. | Impacto | Mitigação |
| --- | --- | --- | --- | --- |
| R1 | KVM indisponível (Windows atualiza, virtualização aninhada desligada) | baixa (testado ok hoje) | bloqueia tudo | preflight com mensagem clara; doc de `.wslconfig` (`nestedVirtualization=true`) |
| R2 | Sem GPU: emulador renderiza por CPU (swiftshader) → animações lentas, CPU alta | alta | UX | `cpus`/`mem_limit` por config; desligar animações do sistema no AVD (`settings put global *_animation_scale 0`); medir no spike |
| R3 | ws-scrcpy não funciona no iframe/Traefik/plugin de cookies | média | preview | spike Fase 1 antes de tudo; plano B noVNC |
| R4 | ws-scrcpy pouco mantido / deps nativas quebram no build | média | manutenção | versão fixada na imagem; imagem do `screen` isolada → trocar por noVNC sem mexer no resto |
| R5 | `preview-agent.js` injetado na página do stream; Claude usaria `preview_*` na UI errada | alta se não tratado | Claude confuso | gating por stack no MCP (princípio 4); opcional: excluir host do stream da injeção no plugin |
| R6 | Tempo do 1º build (imagens ~8–10 GB + dependências Gradle) estoura timeouts (exec 900 s, PHP 1200 s, `up` 2400 s) | alta na 1ª vez | provisionamento falha | build de imagem como passo próprio do job (3600 s), uma vez por máquina; cache Gradle externo compartilhado; `android_instalar` com timeout próprio |
| R7 | Licenças do Android SDK aceitas automaticamente | certa | jurídico/uso | aceitar só no build da imagem local, documentado; imagem não publicada |
| R8 | RAM: ~3–4 GB por emulador + Gradle daemon 1–2 GB | média | máquina pesa com vários projetos | `mem_limit`; emulador sobe só com o projeto "iniciado"; snapshot no stop |
| R9 | Worktree: instâncias reescrevem só o 1º router; emulador compartilhado = mesmo `applicationId` | certa se usar | conflito | v1 bloqueia worktree Android; v2: instância com emulador próprio (profile) |
| R10 | Detecção errada: projetos híbridos (Capacitor/RN com pasta `android/`) viram "nativo" | média | stack errado | regra explícita (raiz com `package.json` → não é nativo) + fixtures de teste |
| R11 | Snapshot do AVD corrompe em parada abrupta | baixa | boot lento | entrypoint cai pra cold boot se o snapshot falhar |
| R12 | adb exposto | baixa | segurança | `emulator` só na rede interna do compose; Traefik só em 127.0.0.1 |
| R13 | Versões variadas de AGP/JDK/compileSdk entre projetos | média | build falha | JDK escolhido pelo AGP detectado; tags de imagem por JDK; plataformas extras baixadas no 1º build pelo próprio Gradle (cache compartilhado) |
| R14 | Refatoração da Fase 0 quebra Laravel/Node | média | regressão em todos os projetos | teste de caracterização antes; wrappers finos; PR separado |

## 7. Boas práticas de código (como fica sustentável)

- **Extensão por registro, não por `if`**: novo stack futuro (Flutter, Python…)
  = uma classe que implementa `ProjectStack` + entrada no registro.
- **Lógica pura separada de I/O**: `AndroidStack::compose()`,
  `UiHierarchy`, detecção → testes unitários rápidos; `AndroidDevice` é o
  único que roda processo (mockável com `Process::fake`).
- **Configuração central**: versões de imagem, JDK por AGP, limites de
  RAM/CPU em `config/cockpit.php` → nada mágico no meio do código.
- **Uma implementação, vários clientes**: botões do preview e ferramentas
  do Claude chamam as mesmas rotas.
- **Componentes de UI extraídos** antes de ramificar (`PreviewPanel` sai do
  `Terminal.jsx`).
- **PR por fase**, cada um com testes e README do domínio atualizado.

## 8. Perguntas em aberto (preciso de você)

1. O app é Kotlin ou Java? Jetpack Compose ou XML? `minSdk`/`targetSdk`?
   (define API do emulador e JDK padrão)
2. Usa Google Play Services (Maps, login Google, Firebase)? Se sim, a
   imagem precisa ser `google_apis` (ok) — `google_apis_playstore` exige
   outro caminho.
3. O projeto está no GitHub (entra pelo "Clonar") ou só numa pasta local
   (entra por `projects:add` + `configurar_android`)?
4. Worktree com Android é necessário já na v1?

## 9. Estimativa

| Fase | Tamanho |
| --- | --- |
| 0 Registro de stacks | M |
| 1 Spike de infra | P |
| 2 Imagens | M |
| 3 AndroidStack + entradas | G |
| 4 Preview dispositivo | M |
| 5 Ferramentas `android_*` | G |
| 6 Acabamento | P |

## 10. Implementação (v1) — o que mudou e o que foi medido

**Medido nesta máquina (WSL2, 16 CPUs, 31 GB):**
- `/dev/kvm` dentro de container: ok.
- Emulador API 34 `google_apis` x86_64: cold boot ~30 s.
- ws-scrcpy atrás do Traefik + plugin `cockpit-cookies`: página 200,
  WebSocket do vídeo faz upgrade (101) e recebe dados do scrcpy-server.
  noVNC não foi necessário.
- App demo (Java, AGP 8.5.2): build + instala + abre em ~26 s com o cache
  do Gradle quente.
- Imagens: `android-build:17` 1,75 GB; `android-emulator` 2,08 GB.

**Diferenças em relação ao plano:**
- Fase 0 mais enxuta: em vez de uma interface `ProjectStack` envolvendo o
  Laravel (ramo único demais, ganho pequeno), um `StackDetector` central
  substitui as detecções duplicadas (provisionador, RepoInspector,
  `status` do MCP; o formulário consome o mesmo JSON). `projects.stack`
  criado como planejado.
- Dois serviços, não três: ws-scrcpy roda no container do emulador. O
  APK é instalado por `docker compose exec emulator adb install` com o
  projeto montado só leitura — adb não precisa sair do container.
- Ferramentas do Claude com nomes em português (`android_rodar`,
  `android_snapshot`, `android_tocar`, `android_digitar`, `android_tecla`,
  `android_arrastar`, `android_print`, `android_logcat`, `android_abrir`,
  `android_build`) + `configurar_android`. A troca entre `preview_*` e
  `android_*` acontece ao vivo (lista de ferramentas do MCP muda depois de
  `configurar_android`).
- Preview: componente próprio (`Components/preview/AndroidPreview.jsx`) em
  vez de ramificar o `PreviewPanel`.

**Pendências (não feitas na v1):**
- Sidebar mostra "rodando" pelo container, não "Android iniciando"
  (readiness só no preview).
- Sem teste automatizado do ramo Android do `ProjectProvisioner` (não há
  teste do provisionador em geral); o caminho foi validado ponta a ponta
  manualmente com o app demo.
- Worktree Android bloqueado (R9).
- Correção slug × `previewHost()` em `healthCheck`/`testar` não feita
  (fora do escopo Android; projetos Android usam o host padrão).

**Emulador sob demanda (sem modelos prontos):** projeto Android nasce só
com `build`; o preview pede largura × altura × dpi e então cria o serviço
`emulator` do projeto (`projects.android_device`). Modelos prontos
(celular/tablet/totem) foram tirados — não batiam com aparelhos reais
(ex.: totem). Sem tela definida, ações no emulador recusam com aviso e o
`android_rodar` para depois do build.

**API escolhida por projeto:** a imagem do emulador (`cockpit/android-emulator:r2`)
ficou sem system image; a da API pedida no formulário é baixada sob demanda
pro volume do SDK compartilhado e montada só leitura no emulador.
