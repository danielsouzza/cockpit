# agent-runner

Satélite Node que spawna processos reais do `claude` CLI (via
`node-pty`, um pseudo-terminal de verdade) e transmite os bytes pro
navegador via WebSocket. Não é chat reconstruído — é o próprio terminal.

## Por que existe um serviço separado

O `claude` autenticado (`claude login`) e as pastas reais dos projetos
(`~/projects/...`) são coisas do usuário do sistema operacional
— não algo que "instala" isolado numa imagem genérica. Este serviço faz
a ponte: container próprio (`Dockerfile` aqui do lado), mas com
`~/.claude`, `~/.claude.json`, `~/.cockpit` e `~/projects` inteiro
montados por dentro no MESMO caminho absoluto que têm no host (`user:
"1000:1000"` no compose, igual ao host) — `claude` autentica sozinho,
reaproveitando a sessão `claude login` do usuário (sem
`ANTHROPIC_API_KEY`, confirmado rodando de verdade sob `node-pty` e
vendo o TUI renderizar dentro do container), e `projects.path` no banco
não precisa de nenhuma tradução de caminho. O navegador conecta direto
nele por WebSocket — **sem passar pelo Laravel**. Status/arquivos
tocados continuam vindo dos hooks (Fase 1), que já rodam independente de
como a sessão foi iniciada.

`node-pty` é compilado **dentro da imagem** (`Dockerfile` roda `npm
install` no build, não reaproveita `node_modules` do host) — é addon
nativo, compilado pro ambiente onde vai rodar de verdade, não portável
entre host e container só porque o caminho existe nos dois.

## Rodando

```bash
docker compose up -d --build agent-runner   # ou só `docker compose up -d`, sobe junto
```

`restart: unless-stopped` no compose — não precisa lembrar de manter
vivo, sobrevive reboot. Pra debugar fora do Docker (mais lento pra
iterar em algumas coisas, mais rápido pra outras):

```bash
cd agent-runner
npm install   # compila node-pty pro SEU ambiente, não o do container
npm start     # escuta em 0.0.0.0:8090 — não deixe os dois de pé, mesma porta
```

Sem o `agent-runner` rodando (nem containerizado nem manual), "Nova
sessão" cria a linha no banco mas o `POST /spawn` falha (logado, não
quebra o Cockpit) e o terminal no navegador mostra que não conseguiu
conectar.

Token de autenticação: mesmo `~/.cockpit/hook_token` usado em todo o
resto do sistema. Usado em dois lugares diferentes aqui:
- `POST /sessions/:id/spawn` — header `Authorization: Bearer`, mesma
  convenção HTTP do resto do sistema
- WebSocket (`/ws/sessions/:id?token=...`) — query param, porque o
  navegador não consegue mandar headers customizados no handshake de
  WebSocket. O Cockpit expõe esse token pro frontend via prop Inertia
  (`hookToken`) só na página da sessão — ok pra ferramenta local de um
  usuário só; se isso um dia deixar de ser local/single-user, precisa
  virar um token por sessão, não o secret mestre.

## Contrato HTTP + WS

### `POST /sessions/:id/spawn` (Laravel → aqui)

```json
{
  "project_path": "/home/you/projects/shop",
  "resume_session_id": "uuid-ou-null",
  "permission_mode": "plan-ou-null"
}
```

Idempotente na prática: se a sessão já tem um processo vivo, é no-op
(`status: "already_running"`) — o cliente só precisa abrir o WebSocket.
Se a pasta do projeto já está ocupada por *outra* sessão, responde `409`
— um processo `claude` vivo por pasta de trabalho, ponto (ver
`PtyRegistry.spawnSession`). Resposta de sucesso inclui `transcript_path`
(log bruto da sessão, salvo em `~/.cockpit/transcripts/session-{id}.log`).

### `GET /ws/sessions/:id?token=...` (navegador → aqui, direto)

Mensagens do agent-runner pro navegador:
```json
{"type": "data", "data": "<bytes brutos do terminal>"}
{"type": "exit", "exitCode": 0}
{"type": "not_running"}
```

Mensagens do navegador pro agent-runner:
```json
{"type": "input", "data": "<o que foi digitado>"}
{"type": "resize", "cols": 100, "rows": 30}
```

Ao conectar numa sessão com processo vivo, o buffer em memória (até
~200KB) é reenviado na hora — reidrata a tela sem precisar ler o log do
disco. Se não tem processo vivo (`not_running`), o frontend mostra
"reconectar", que chama `POST /agent-sessions/{id}/spawn` no Laravel de
novo — spawna com `--resume <claude_session_id>` se a sessão já tinha
um, senão do zero.

## Notas de implementação

- `permission_mode` só é aplicado **na criação** do processo (flag
  `--permission-mode` passada ao spawnar) — trocar de modo depois é
  nativo do próprio CLI (`Shift+Tab` dentro do terminal), o Cockpit não
  se envolve nisso.
- Concorrência por pasta é decidida aqui (`pathOwners` em
  `ptyRegistry.mjs`), não no Laravel — mesma pasta física nunca tem dois
  processos `claude` vivos ao mesmo tempo; sessões (processos) de pastas
  diferentes correm livres em paralelo.
- Este serviço **não fala com o Laravel depois do spawn** — diferente da
  versão anterior (Agent SDK, um POST por mensagem), aqui os hooks já
  existentes (`scripts/cockpit-hook.php`, Fase 1) são a única fonte de
  status/arquivos tocados, porque o processo spawnado é um `claude` de
  verdade e dispara os mesmos hooks que uma sessão de terminal manual.

## MCP `backend-api` (Fase 4)

`src/mcp/backendApi.mjs` — servidor MCP stdio, duas tools:
`list_endpoints` (via `artisan route:list --json`) e
`get_endpoint_details(route)` (rota + middleware + regras de validação
reais, lidas de uma FormRequest de verdade via `ReflectionMethod`, não
adivinhadas por regex).

Sem argumento de path do projeto — roda como filho do `claude` (mesmo
mecanismo do node-pty), herda o `cwd` da sessão que o spawnou, então o
mesmo comando de registro serve pra qualquer projeto. Fala com o
container do projeto ALVO via `docker compose exec app ...` — este
processo roda dentro do agent-runner, que não tem PHP/Laravel de
nenhum projeto instalado.

Registro (uma vez por projeto que precisa consultar outro sistema — ex.:
um projeto frontend perguntando como o backend expõe um endpoint):

```
docker compose exec agent-runner sh -c "cd ~/projects/<projeto> && claude mcp add backend-api -- node /app/src/mcp/backendApi.mjs"
```

Grava em `~/.claude.json` (escopo `local`, por usuário — não versionado
no repo do projeto). Uma sessão `claude` já aberta não pega o registro
novo sozinha — precisa reconectar/reiniciar o terminal depois de
registrar.
