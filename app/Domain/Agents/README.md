# Domain/Agents

Responsabilidade: transformar eventos de hooks do Claude Code em linhas
de `agent_sessions`, e pedir pro `agent-runner` que garanta a existência
de um processo de terminal por sessão. É isso — o terminal em si (bytes
entrando e saindo) nunca passa por aqui.

## Hooks — única fonte de status/arquivos tocados

Um único script (`scripts/cockpit-hook.php`) cobre quatro hooks, e
decide o que fazer olhando `hook_event_name` no payload que recebe via
stdin. Roda igual não importa como a sessão foi iniciada — pelo painel
(`agent-runner` spawna `claude` de verdade) ou direto no terminal do
sistema operacional — porque em ambos os casos é o mesmo binário
`claude` lendo o mesmo `.claude/settings.json` do projeto:

| Hook               | Quando dispara                | Efeito             |
|---------------------|--------------------------------|-----------------------------|
| `UserPromptSubmit`  | você manda um prompt (início de turno) | status → `running`            |
| `PostToolUse`       | uma tool termina de rodar     | se for `Write`/`Edit`/`MultiEdit`/`NotebookEdit`, adiciona o arquivo em `files_changed` (**merge**, não sobrescreve — cada evento só sabe de um arquivo); outras tools (`Read`, `Bash`, etc.) não postam nada |
| `Stop`              | agente termina de responder (fim de turno) | status → `awaiting_review` ou `needs_input` (heurística: última mensagem termina com `?`) |
| `SessionEnd`        | sessão realmente fecha (`/exit`, etc.) | status → `idle`                |

1. Script faz `POST /api/agent-events` para o Cockpit.
2. `AgentEventController` valida e delega para `IngestAgentEventService`.
3. `firstOrNew` por `(project_id, claude_session_id)` — todos os eventos
   da mesma sessão atualizam a mesma linha `agent_sessions`.
4. `AgentSessionUpdated::broadcastFor()` — canal público `projects`,
   evento `agent-session.updated`, é isso que atualiza o dashboard e o
   painel de arquivos tocados na tela do projeto, ao vivo.

Todo evento leva `hook_event` (o `hook_event_name` que o gerou; o
broadcast repassa). Só no terminal do assistente (pasta com o arquivo
`.cockpit-assistant`), o `PreToolUse` leva também `step`: a ferramenta,
a entrada cortada e a última narração/raciocínio do turno, lidos do fim
do transcript. O `step` não vai pro banco: o broadcast o descreve em
português (`AssistantSteps`) pro dock do assistente.

## Disparo pelo painel — "Iniciar terminal" / "Reconectar"

Um projeto (ou instância — ver `app/Domain/Projects/README.md`) é uma
pasta física, e uma pasta física tem **um** `agent_session` "atual", não
uma lista pra escolher. Conversas da pasta são outra coisa: a linha
aponta pra uma (`claude_session_id`), e dá pra trocar (ver "Trocar de
conversa", abaixo).

```
Browser → SessionController → DispatchSessionService::spawn()
                                     │ HTTP POST /sessions/{id}/spawn
                                     ▼
                        agent-runner (Node + node-pty)
                                     │ spawna/garante o processo `claude`
                                     ▼
                         (hooks cuidam do resto, acima)

Browser ──────────── WebSocket direto ───────────→ agent-runner
         (bytes do terminal, não passa pelo Laravel)
```

1. `SessionController::show()` — busca o `agent_session` mais recente
   do projeto (`latest('id')->first()`), sem criar nada. Sem nenhum
   ainda, a tela mostra "Iniciar terminal".
2. `SessionController::start()` — reaproveita essa MESMA linha se já
   existe (respawna nela — é assim que "Reconectar" funciona: mesmo
   `agent_session`, `agent-runner` decide `--resume` sozinho a partir do
   `claude_session_id` já salvo); só cria uma nova na primeiríssima vez.
3. `DispatchSessionService::spawn()` faz `POST
   {agent_runner_url}/sessions/{id}/spawn` com `project_path`,
   `resume_session_id`, `permission_mode` (só usado na criação do
   processo, flag `--permission-mode`; depois disso trocar de modo é
   nativo do CLI, `Shift+Tab`, o Cockpit não se envolve).
4. `agent-runner` decide: sem processo vivo pra essa sessão → spawna;
   processo já vivo → no-op (`already_running`); pasta já ocupada por
   *outra* sessão → `409`, recusa. Ver `agent-runner/README.md`.
5. Resposta inclui `transcript_path` (log bruto salvo em
   `~/.cockpit/transcripts/`), gravado em `agent_sessions.transcript_path`.
6. O frontend (`resources/js/Components/Terminal.jsx`, xterm.js) conecta
   direto no WebSocket do `agent-runner` — **não** passa pelo Laravel,
   nem pelo Reverb. Auth via `?token=` na URL (o mesmo `hook_token`,
   exposto pro browser via prop Inertia só nessa tela).
7. "Aprovar" → `status=idle`. Não existe "Rejeitar" — o terminal é o
   próprio Claude Code, pedir ajuste é digitar, como sempre.

**Simplificação deliberada vs. o plano**: o plano descreve
`agent_sessions` como "histórico de execuções" (várias linhas ao longo
do tempo, uma por restart). Implementado como uma linha "atual"
reaproveitada em vez de uma nova a cada restart — histórico completo de
restarts não tinha nenhum consumidor na UI ainda, e complicava a lógica
de resume sem ganho imediato. Se precisar de histórico de execuções de
verdade depois, é trocar `start()` pra sempre criar uma linha nova
carregando `claude_session_id` da anterior.

## Trocar de conversa na mesma pasta

O chat tem, no topo à direita, **Conversas** (as desta pasta, lidas pelo
runner na RPC `list_sessions`) e **Nova conversa**; o menu "/" e o
`/clear` digitado vão pro mesmo caminho. Um processo por pasta, trocando
de conversa: chats em paralelo continuam sendo frentes.

`POST /projects/{project}/sessions/conversation` (`SessionController::
conversation()`, miolo em `SwitchConversationService`, o mesmo da
ferramenta `chat` do assistente), com `claude_session_id` (uuid, ou null
pra nova):

1. Grava o id na linha atual da pasta (cria se não houver) e zera
   `context_tokens` e `last_message`, que eram da conversa anterior.
2. `DispatchSessionService::ensureSpawned(restart: true)` — o mesmo
   restart da troca de conta: o runner encerra o `claude` e sobe de novo
   com `--resume` (ou do zero), e o navegador continua conectado e recebe
   o histórico da conversa nova. Runner recusou ou fora: 409; a linha fica
   gravada e o próximo "Iniciar" abre a escolhida.

Por que pelo Cockpit, e não só no runner: o hook só traz o id da conversa
no primeiro prompt. Trocando só no runner, qualquer reabertura antes disso
(troca de conta, plano aprovado, "Iniciar") voltava pra conversa antiga.
O assistente (sem projeto no chat) não tem esses botões; o `/clear` dele
segue direto no CLI.

## Por que terminal embutido, não chat customizado

Duas versões anteriores da Fase 2 reconstruíam a conversa por cima do
Agent SDK (primeiro com CLI `-p` one-shot, depois com `query()`
mensagem-a-mensagem). Trocado por um terminal de verdade
(`node-pty` + `xterm.js`) porque reconstruir plano, confirmações de
tool, `/model`, `Shift+Tab` etc. por cima do SDK significa reimplementar
tudo isso — o CLI já faz de graça. O preço: perde-se o dado estruturado
fino do SDK (bloco `tool_use` tipado por mensagem) — compensado pelos
hooks, que já existiam desde a Fase 1 e não se importam com *como* a
sessão foi iniciada.

Isso também elimina toda a superfície que a versão anterior tinha que
manter: sem `session_messages` (o log do terminal é o histórico), sem
seletor de modelo/modo na UI (nativo do CLI), sem endpoint de ingestão
de mensagem por mensagem (`agent-runner` não fala mais com o Laravel
depois do spawn), e sem lista de sessões pra escolher (uma pasta = um
terminal — múltiplas tarefas em paralelo viram instâncias, não abas).

## Estender

Trocar como sessões rodam (voltar a algo baseado em SDK, por exemplo) =
trocar o que `agent-runner` faz com `/sessions/:id/spawn` — o Laravel
não sabe (nem precisa saber) que existe um `node-pty` por trás; só sabe
que pediu pra "garantir uma sessão pra esse projeto" e recebeu de volta
onde está o transcript.
