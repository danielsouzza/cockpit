# Domain/Assistant

Assistente de voz: um agente **mestre** que coordena os
projetos. Você fala, ele descobre pra qual projeto é a instrução e
repassa pro Claude daquele projeto; quando o projeto termina (ou precisa
de você), ele avisa por voz.

## Ideia central

O assistente é **uma sessão `claude` de verdade**, igual às dos
projetos, numa pasta só dele (`config('cockpit.assistant.dir')`,
`~/.cockpit/assistant`). Por isso reaproveita tudo: spawn pelo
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

## Modo plano

`send_instruction(..., modo: "plano")`, quando o usuário pede pra planejar:

1. O projeto reabre com `--permission-mode plan` e `--resume` (mesma
   conversa); o modo vale só pra esse processo, não fica gravado na sessão.
   A tarefa roda na sessão principal, sem subagente: o `ExitPlanMode`
   precisa acontecer ali pra o plano abrir no modal.
2. Projeto ocupado e sem `se_ocupado`: a API responde 409 com o que ele
   está fazendo, e o assistente pergunta "interrompo ou coloco na fila?".
   `fila` espera o fim do turno (job `AdvanceAssistantTask`); `interromper`
   reabre na hora (o restart já corta o turno).
3. Aprovar no modal nega o `ExitPlanMode` com "aprovado, encerre o turno"
   (`AssistantTasks::APPROVED_REASON`). No fim desse turno, o projeto reabre
   no modo `auto` e recebe "execute o plano". O allow direto sairia do plano
   pro modo padrão (sessões sem `defaultMode`), e cada edição viraria
   pedido no modal.
4. Rejeitar com comentário segue igual: ele revisa e reapresenta.
5. Status: `queued` → `planning` → `approved` → `executing` → `done`. A
   marca de concluída só fecha a tarefa em `pending`, `planning` ou
   `executing` (escrita logo depois de aprovar, não vale).

## Peças

- `scripts/cockpit-hook.php` — `Stop` manda `last_message`
  (`last_assistant_message` do payload; sem ele, último texto do
  assistente no transcript). Fica salvo em `agent_sessions.last_message`.
- `Api\AssistantController` — API do MCP (token compartilhado, igual aos hooks).
- `VoiceAssistantController` — `start`, `message`, `speech` (navegador).
- `ElevenLabsSpeech` — TTS opcional (integração `elevenlabs`, chave fica
  no servidor). Voz/modelo: `COCKPIT_ELEVENLABS_VOICE_ID`,
  `COCKPIT_ELEVENLABS_MODEL`.
- `resources/js/assistant/` — microfone na topbar, Ctrl+Espaço (segurar),
  painel com o terminal do assistente, fala das respostas (uma aba só).

## O que ele faz sozinho num projeto

Além de `send_instruction`, o MCP `projects` tem (API em
`Api/AssistantPowersController`): `ver_terminal` (texto da tela + pedidos
pendentes), `teclar` (enter, esc, setas, ctrl-c, 1-9…), `reiniciar`
(`--resume`), `containers` (up/stop/recreate), `logs`, `abrir_pr` e
`trocar_conta` (Claude ou GitHub). Assim ele destrava menus e terminais
mortos sem mandar o usuário abrir nada. Quando um projeto bate no limite
de uso, recebe um aviso `[Cockpit]` (AccountFailover).

## Decisões ficam com o usuário

Permissão, pergunta (AskUserQuestion) e plano (ExitPlanMode) de qualquer
projeto viram um pedido no **modal do Cockpit** (`Approvals`, hook
bloqueante em `scripts/cockpit-hook.php`, só dentro do agent-runner). O
assistente não responde por você: `teclar` é recusado com pedido aberto,
e `send_instruction` também (o texto cairia em cima do prompt).

A persona (`resources/assistant/CLAUDE.md`) é escrita uma vez; uma
persona igual a uma versão anterior sem edição (`CLAUDE.v1.md`) é trocada
pela atual, com cópia em `CLAUDE.md.bak`. Persona editada fica.

## Limites conhecidos

- Reconhecimento de voz só no Chrome/Edge, e o áudio é transcrito pelo
  serviço do navegador (Google/Microsoft).
- O assistente é mais uma sessão Claude: consome cota do plano e RAM.
- `ver_terminal` é o fim do buffer sem cores: um TUI redesenha por cima,
  então é aproximado — bom pra ler um menu ou erro, não pra tudo.
- Instrução mandada a um projeto *no meio* de um turno: o fim desse turno
  já conta como "terminou".
