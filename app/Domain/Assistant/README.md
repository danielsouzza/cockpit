# Domain/Assistant

Assistente de voz ("Jarvis"): um agente **mestre** que coordena os
projetos. Você fala, ele descobre pra qual projeto é a instrução e
repassa pro Claude daquele projeto; quando o projeto termina (ou precisa
de você), ele avisa por voz.

## Ideia central

O assistente é **uma sessão `claude` de verdade**, igual às dos
projetos, numa pasta só dele (`config('cockpit.assistant.dir')`,
`~/.cockpit/jarvis`). Por isso reaproveita tudo: spawn pelo
agent-runner, terminal no navegador, hooks de status, resume. A linha
`projects` dele tem `kind = assistant` e fica fora das listas
(`Project::scopeUserProjects()` — de propósito *não* é global scope:
hooks e relações precisam achar essa linha).

`AssistantWorkspace::ensure()` monta a pasta (idempotente):

| Arquivo | Conteúdo |
| --- | --- |
| `CLAUDE.md` | persona (de `resources/assistant/CLAUDE.md`; só escrito se faltar — edite à vontade) |
| `.mcp.json` | servidor MCP `projects` (`agent-runner/src/mcp/projects.mjs`) |
| `.claude/settings.json` | `allow: mcp__projects`, `deny` em toda ferramenta de arquivo/shell e no MCP `cockpit` de setup (que toda sessão recebe e aqui agiria na pasta do próprio assistente), `enableAllProjectMcpServers`, hooks do Cockpit |

O assistente **não consegue** editar código nem rodar comandos: só
delega.

## Fluxo

```
navegador (Web Speech pt-BR)
  └─ POST /assistant/message ─► DispatchSessionService::deliver() ─► terminal do assistente
assistente ─ MCP projects ─► /api/assistant/projects[/{id}[/instructions]]
  └─ instructions ─► AssistantTask (#id, `then`) ─► deliver() do texto embrulhado
       (subagente em segundo plano + responder com `[Cockpit #id concluída]`)
projeto termina um turno ─► hook Stop (last_message) ─► IngestAgentEventService
  └─ resposta com a marca de uma tarefa pendente, ou virou needs_input ─► job NotifyAssistant
       └─ só se o assistente estiver vivo: digita "[Cockpit] …" no terminal dele
assistente responde ─► hook Stop ─► AgentSessionUpdated (is_assistant + last_message)
  └─ navegador: POST /assistant/speech ─► ElevenLabs (mp3) | 204 ─► speechSynthesis
```

`deliver()` manda o texto e o Enter em duas escritas: o `claude` trata
uma rajada de input como colagem, e um `\n` dentro dela é quebra de
linha, não "enviar".

## Tarefas (subagente) e encadeamento

Cada `send_instruction` cria uma `AssistantTask` (`App\Domain\Assistant\AssistantTasks`).
O texto que vai pro terminal do projeto pede pra rodar num subagente em
segundo plano (o terminal fica livre pro usuário) e responder, no fim,
com `[Cockpit #id concluída]` + o resultado inteiro. Só o turno com essa
marca fecha a tarefa: o que o usuário faz no terminal no meio do caminho
não volta pro assistente.

- `then` ("depois manda pro front consumir") fica em `next_step` e volta
  no aviso pro assistente executar.
- Resposta até 6000 caracteres vai colada no aviso; maior, o aviso manda
  ler com `get_task` (`GET /api/assistant/tasks/{id}?offset=`, partes de
  40 mil). O hook guarda até 200 mil (`last_message` é MEDIUMTEXT).
- Projeto que não seguir o pedido (sem a marca) não avisa — dá pra ver
  com `get_project`.

## Peças

- `scripts/cockpit-hook.php` — `Stop` manda `last_message`
  (`last_assistant_message` do payload; sem ele, último texto do
  assistente no transcript). Fica salvo em `agent_sessions.last_message`.
- `Api\AssistantController` — API do MCP (token compartilhado, igual aos hooks).
- `VoiceAssistantController` — `start`, `message`, `speech` (navegador).
- `ElevenLabsSpeech` — TTS opcional (integração `elevenlabs`, chave fica
  no servidor). Voz/modelo: `COCKPIT_ELEVENLABS_VOICE_ID`,
  `COCKPIT_ELEVENLABS_MODEL`.
- `resources/js/jarvis/` — microfone na topbar, Ctrl+Espaço (segurar),
  painel com o terminal do assistente, fala das respostas (uma aba só).

## Limites conhecidos

- Reconhecimento de voz só no Chrome/Edge, e o áudio é transcrito pelo
  serviço do navegador (Google/Microsoft).
- O assistente é mais uma sessão Claude: consome cota do plano e RAM.
- Ele nunca aprova permissão de projeto — só avisa que o projeto precisa
  de você.
- Instrução mandada a um projeto *no meio* de um turno: o fim desse turno
  já conta como "terminou".
