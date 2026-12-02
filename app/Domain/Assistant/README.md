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
- `VoiceAssistantController` — `start`, `message`, `speech` (navegador),
  `interrupt` (Esc no terminal dele; como o Stop não roda quando o
  usuário interrompe, a sessão volta pra `idle` ali mesmo) e `tasks`
  (tarefas pendentes com o que o projeto está fazendo agora).
- `AssistantSteps` — passo do assistente em português pro dock
  ("Mandando instrução pro TechRios", com a instrução como detalhe).
- `ElevenLabsSpeech` — TTS opcional (integração `elevenlabs`, chave fica
  no servidor). Voz/modelo: `COCKPIT_ELEVENLABS_VOICE_ID`,
  `COCKPIT_ELEVENLABS_MODEL`.
- `resources/js/assistant/` — microfone na topbar, Ctrl+Espaço (segurar),
  painel com o terminal do assistente, fala das respostas (uma aba só).
  Quem transcreve, em ordem: o reconhecimento do Claude
  (`useClaudeDictation` + `agent-runner/src/dictate.mjs`), o ditado do
  `claude` no terminal (`useNativeVoice`, só com microfone no runner) e o
  do navegador. O do Claude é o que a extensão do VS Code faz: microfone
  do navegador → PCM 16 kHz → runner → `wss://api.anthropic.com/api/ws/
  speech_to_text/voice_stream` com o login OAuth da conta do terminal do
  assistente; volta `TranscriptText` (parcial, mostrado ao vivo no balão e
  no painel) e `TranscriptEndpoint` (fixa o trecho). O áudio que junta
  antes de a conexão abrir vai em blocos de até 1 s: em rajada de
  pedacinhos o serviço descarta o começo da fala. O endpoint não é
  documentado — se recusar (login vencido, mudou), o dock avisa e cai pros
  outros até ser ligado de novo.
  Clique rápido no microfone = ditado: grava sem segurar, com Cancelar e
  Enviar (Enter envia, Esc cancela). No ditado nativo (`useNativeVoice`)
  Ctrl+Espaço envia: o /voice em tap não pausa — parar já transcreve.
  Na voz do navegador (agent-runner sem microfone) há também Pausar/
  Retomar (Ctrl+Espaço pausa): a Web Speech API não pausa, então
  `useSpeechInput` encerra e reabre o reconhecedor guardando o texto — e
  reabre sozinho quando o Chrome encerra por silêncio, em vez de mandar o
  texto pela metade.
  Enquanto ele trabalha, balão e painel mostram uma linha com o passo
  atual e o tempo; "ver mais" abre os passos (detalhe, narração,
  raciocínio). O painel é a conversa (o terminal cru fica no botão
  "Terminal"), com caixa de texto e a faixa "Em andamento" das tarefas.
  A fala (`speak.js`) tem Pausar/Retomar, Parar, barra (clicável no
  áudio do provedor), "Ouvir de novo" (reusa o último MP3) e Mutar; vale
  entre abas por `BroadcastChannel` (`useSpeech.js`). A conversa
  terminada fica no localStorage (30 turnos).
  A narração vem das `instructions` do MCP `projects` (frase curta antes
  de cada ferramenta): sem ela o assistente não escreve nada entre as
  ferramentas. O raciocínio (`thinking`) só aparece se o transcript
  trouxer o texto; hoje o Claude Code grava só a assinatura.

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
