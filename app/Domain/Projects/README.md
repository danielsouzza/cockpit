# Domain/Projects

Responsabilidade: representar projetos monitorados pelo Cockpit e suas
instâncias paralelas (git worktrees).

`Project` é auto-referenciado (`parent_project_id`) — uma instância de
worktree é uma linha `projects` normal com `parent_project_id` apontando
para o projeto principal, `is_worktree = true`, `branch` e `vite_port`
preenchidos.

## `WorktreeInstanceService` — a única exceção a "Cockpit não configura nada sozinho"

Fase 1 estabeleceu: Cockpit só *observa* projetos, nunca escreve neles.
`WorktreeInstanceService` é a exceção deliberada — só age quando você
clica "Nova instância"/"Encerrar instância", e replica exatamente o
padrão de override que você já validou manualmente pro projeto
principal, não inventa configuração nova.

Roda de dentro do container `app` — que por isso tem `git` e o CLI do
`docker` (+ plugin `compose`) instalados, e monta `/var/run/docker.sock`
e `~/projects` inteiro do host (ver `docker-compose.override.yml`),
igual ao `agent-runner`.

**`create()`** (testado contra um projeto real, não só repo
descartável — três bugs reais só apareceram nesse teste, ver abaixo):
1. `git worktree add {pasta-irmã} -b feature/{nome} [{base}]` a partir do
   projeto principal — pasta nova, mesmo histórico Git, branch nova.
   `{base}` vem do campo "Branch base" do form (`baseBranches()`: locais
   + remotas, sem `fetch`; pré-selecionada a branch atual do principal).
   Sem base, sai do HEAD atual do principal — não necessariamente `main`.
   Com "Usar branch existente" marcado não cria branch: `git worktree add
   {pasta} {branch}` (remota sem local correspondente → `--track -b`).
   Git não deixa a mesma branch em dois worktrees, então a atual do
   principal e as de outras instâncias aparecem desabilitadas; nome da
   instância vira opcional (padrão: nome da branch).
2. Aloca a próxima porta livre em 5180–5199 (`projects.vite_port`,
   evita colisão entre instâncias já existentes).
3. Copia `docker-compose.override.yml` **e `.env`** do principal (ambos
   gitignored — `git worktree add` nunca traz nenhum dos dois sozinho).
   Sem o `.env`, o build do `docker-compose.yaml` da instância falha
   liso (build args tipo `WWWUSER` vêm de lá, ficam em branco).
4. Reescreve o override por **substituição de string direcionada, não
   parse de YAML**:
   - Nome do router/service Traefik: extraído dinamicamente da primeira
     label `traefik.http.routers.<nome>.rule=` — não assume que é igual
     ao slug do projeto (pode ser `web` num projeto `shop`)
   - `Host(...)`: vira `{slug-da-instância}.localhost`
   - Porta do Vite: o bloco `node` do override do principal é trocado
     por um gerado — `"{vite_port}:{vite_port}"` (mesmo número dos dois
     lados), `VITE_HOST_PORT={vite_port}` no environment e
     `command: npm run dev -- --port {vite_port} --strictPort` (flag de
     CLI ganha do `server.port` do vite.config). Mapear só o lado HOST
     (`5185:5174`) parecia certo mas nunca funcionou: o
     laravel-vite-plugin escreve o `public/hot` com a porta em que o vite
     ESCUTA, e o `clientPort` do HMR também cai nela — o browser ia pra
     `localhost:5174` (nada lá, ou o vite do PRINCIPAL)
   - Override com CRLF é normalizado pra LF antes de tudo — senão os
     padrões ancorados em `\n` não casam nada, em silêncio
5. `docker compose up -d --build` na pasta nova.
6. `composer install` (no `app`) + `npm install` (`run --rm` no `node`,
   que na hora daqui já morreu com "vite: not found" — sem isso a
   instância sobe mas não funciona: `app` serve fatal de
   `vendor/autoload.php`, `node` sai fora com exit 127)
7. `chmod -R 777 storage bootstrap/cache` — achado testando contra
   um projeto real pelo navegador (não só via `tinker`): o Apache
   DENTRO do container da instância roda como o `www-data` **daquele
   projeto**, que não é necessariamente alinhado ao uid do host do jeito
   que o Dockerfile do Cockpit alinha (projetos que não foram criados
   pelo Cockpit em geral não fazem isso). Resultado: arquivo do `git worktree`
   fica uid do host, arquivo do `composer install` fica uid root/do
   container, e o `www-data` de verdade (uid 33 numa imagem Apache padrão) não
   é nenhum dos dois — não conseguia escrever sessão/cache/log
   NENHUMA. E como nem o log conseguia escrever, o erro sumia: 500 com
   corpo vazio, nada em lugar nenhum — só apareceu despachando a
   request direto pelo kernel do Laravel via `tinker` (bypassa o
   Apache) e vendo que aí sim rendia 200 normal. `chmod 777` é grosso,
   mas é diretório local, gitignored, descartável — combina com o
   nível de risco.
8. Registra a linha `projects` — na verdade logo depois do `git worktree
   add` (passo 1), não no fim: a linha é o que reserva a porta (alocação +
   insert sob `Cache::lock`). Antes ela só aparecia no fim, e uma segunda
   "Nova instância" disparada no meio (página recarregou durante os
   minutos de `composer`/`npm install`) pegava a mesma porta → `port is
   already allocated`. A alocação também pula portas publicadas por
   qualquer container rodando (`docker ps`), não só as do banco.

**Falha no meio → rollback**: qualquer exceção depois do `git worktree
add` desfaz tudo — `docker compose down -v --remove-orphans`, chown,
`git worktree remove --force` + `prune`, `git branch -D` (só se foi o
`create()` que criou a branch) e apaga a linha. Antes sobrava pasta,
branch e container meio-subido, e a nova tentativa tropeçava neles.
`ignore_user_abort(true)`: recarregar a página não mata o processo no
meio do caminho.

Por quê string em vez de YAML de verdade: `!reset`/`!override` do Docker
Compose são tags customizadas que a maioria das libs YAML rejeita sem
configuração especial, e o objetivo aqui é só trocar 2-3 valores
conhecidos, não reestruturar o arquivo — menos superfície pra quebrar um
formato que já foi validado à mão.

**`destroy()`**: `git branch --merged main | grep <branch>` antes de
qualquer coisa destrutiva — se a branch não foi mergeada, lança exceção
com mensagem pra confirmar (`confirmed=false` por padrão); o controller
mostra isso como aviso, você decide. Confirmado (ou já mergeada):
`docker compose down -v --remove-orphans` (tolera falha; volumes são os
da própria instância, nomeados pela pasta dela) → **chown de volta pro uid do host**
via container descartável (`composer`/`npm install` rodam dentro dos
containers da PRÓPRIA instância — se o Dockerfile daquele projeto não
alinha uid como o do Cockpit, sobra arquivo dono de root, e nem
`git worktree remove --force` resolve isso, é permissão de SO, não
trava do git) → `git worktree remove --force` (esse `--force` é outra
coisa: git recusa remover por causa de `vendor/`/`node_modules`
untracked, rotina depois de instalar dependência, não risco de perder
trabalho — quem já gate isso é o check de merge acima) → `git worktree
prune` → apaga a linha `projects`. A branch fica (é onde mora o trabalho
não mergeado).

Ambos os métodos lançam `RuntimeException` em qualquer falha real de
git/docker — nada é engolido silenciosamente, o controller repassa a
mensagem.

## `MonorepoService` — espaço que é uma pasta com repositórios dentro

Projeto cuja pasta **não tem `.git`** na raiz (ex.: `novo_mentor/` com
`mento_app_2/` e `mentor-frontend/`). O Claude do espaço trabalha na raiz,
com o `CLAUDE.md` dela, e enxerga todos os repositórios.

- **Repositórios do espaço**: subpastas de 1º nível com `.git` (diretório
  ou arquivo de worktree), sem ocultas, `node_modules` e `vendor`. A tela
  mostra cada um com branch e alterações (`repos`), no lugar do seletor
  de branch.
- **Git só roda dentro de pasta com `.git`**: `git -C` sobe pras pastas
  acima e responderia por um repositório de fora.
- **PR**: `projects.pull-request.*` exige `repo` no monorepo; o
  `PullRequestService` recebe `Project::forRepo()` (cópia não salva com a
  pasta do repositório e a conta do GitHub do projeto cadastrado nela, ou
  a do espaço).
- **Frente de monorepo** (`MonorepoInstanceService`): pasta nova
  `{slug}-{nome}` ao lado da raiz com um `git worktree` de cada
  repositório marcado no formulário (só os de `.git` diretório,
  `sourceRepos()`), todos em `feature/{nome}` saindo do padrão do remoto
  (`origin/HEAD`, depois de um `fetch`; sem remoto, o HEAD do repositório).
  Leva os `.env*` fora do git e o `vendor/` de cada um, e da raiz os
  arquivos soltos e o `.claude/` inteiro, com os hooks do Cockpit; o
  `node_modules/` e as outras pastas da raiz não. Sem container nem porta.
  Falha no meio desfaz tudo. A frente também é monorepo (pasta sem `.git`),
  então mostra os repositórios e abre PR por repositório. Encerrar confere
  o merge em cada repositório (pede confirmação listando os pendentes),
  remove os worktrees e a pasta; a branch fica. Branch existente ainda não.
- **Criar e encerrar frente** passam pelo `FrontService`, igual pela tela
  e pelo assistente (ferramenta `frente`): ele escolhe entre o serviço do
  monorepo e o do worktree. Encerrar também fecha o `claude` da frente no
  agent-runner, já que a pasta sumiu; se o encerrar recusar (branch não
  mergeada sem confirmação), o `claude` continua aberto.
- **Agrupamento**: projetos cadastrados dentro da pasta saem do nível de
  cima do `SpaceTree` e vêm em `members` (pelo caminho, sem coluna nova);
  cada um fica com o monorepo mais próximo, e monorepo nunca é membro.

## Estender

Sem interface/contrato aqui — só um service concreto porque só existe um
jeito de "instância paralela" (git worktree + Docker Compose) no momento.
Se isso mudar (ex.: instância remota, não-Docker), aí sim vale extrair
uma interface `InstanceProvisioner` e mover pra um Manager, seguindo o
mesmo padrão de `Integrations`/`Routines`.

## `PreviewRouteService` — sessões de preview isoladas

O painel de preview tem abas: "Padrão" (`slug.localhost`, a sessão de
sempre) e quantas sessões extras quiser (`s1.slug.localhost`,
`s2.slug.localhost`...). Cookie é por hostname, então cada aba é um login
independente — admin numa, cliente noutra, sem aba anônima.

- Abrir uma aba faz `POST /projects/{id}/preview-sessions`, que escreve
  `~/.cockpit/traefik/preview-{slug}.yml`: um router
  `HostRegexp(^[a-z0-9-]+\.slug\.localhost$)` apontando pro service que
  o docker provider já registrou pro projeto (descoberto pela API do
  Traefik — não necessariamente igual ao slug).
- Exige o file provider ligado no Traefik de `~/infra/traefik`
  (`--providers.file.directory=/etc/traefik/dynamic`, montando
  `~/.cockpit/traefik`) e os containers do projeto de pé.
- Só isola se o projeto usa `SESSION_DOMAIN=null` (cookie host-only).
  Projeto SPA com Sanctum stateful precisa aceitar `*.slug.localhost` em
  `SANCTUM_STATEFUL_DOMAINS`.
- Abas ficam no `localStorage` por projeto. Números nunca são
  reaproveitados — `s1` fechada ainda tem os cookies dela no navegador.

## Agente do preview — o Claude navega e age na página

O Claude do projeto ganha tools `preview_*` (MCP `cockpit`) que agem na
página aberta no preview: ler (`preview_snapshot`, texto com `[ref=N]`,
sem imagem), clicar, passar o mouse, preencher, digitar, teclas, rolar,
arrastar, esperar, navegar, console, rede e JS. Um cursor próprio (não o
mouse de verdade) anda até o alvo e uma borda azul mostra que ele está
trabalhando — dá pra usar o resto do computador ao mesmo tempo.

```
Claude ─ MCP cockpit preview_* ─► agent-runner POST /preview/command
  └─ WS /ws/preview?path=… ─► aba do Cockpit (usePreviewAgentBridge, Terminal.jsx)
       ├─ navigate: barra de endereço/histórico do Cockpit
       └─ resto: postMessage ─► iframe ─► public/preview-agent.js ─► resposta
```

- `preview-agent.js` é carregado pelo script que o Traefik injeta
  (plugin samesitenone, `AgentScript`); fica no Cockpit, então mudar o
  agente não exige reiniciar o Traefik (cache de 1 min).
- Só aceita comando do pai com origem `cockpit.localhost`.
- Eventos sintéticos (`isTrusted = false`): diálogos nativos
  (`alert`/`confirm`) e seletor de arquivo não funcionam.
- Precisa do Cockpit aberto no navegador. Se o preview do projeto não
  estiver aberto (usuário em outra tela, preview recolhido), toda página
  do Cockpit fica ligada em `/ws/cockpit` (`useCockpitRemote`): a usada
  por último vai pra `/projects/open?path=…` → projeto com `?preview=1`
  e o comando espera o preview conectar (até 20s). Várias abas: vale a
  usada por último.
- Conteúdo da página é dado, não instrução (as descrições das tools
  dizem isso ao Claude) — prompt injection numa página do próprio
  projeto é pouco provável, mas o texto entra no contexto.
