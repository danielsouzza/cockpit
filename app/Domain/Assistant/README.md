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
  └─ instructions ─► deliver() no terminal do projeto + dispatched_by_assistant = true
projeto termina ─► hook Stop (last_message) ─► IngestAgentEventService
  └─ se dispatched_by_assistant (uma vez) ou virou needs_input ─► job NotifyAssistant
       └─ só se o assistente estiver vivo: digita "[Cockpit] …" no terminal dele
assistente responde ─► hook Stop ─► AgentSessionUpdated (is_assistant + last_message)
  └─ navegador: POST /assistant/speech ─► ElevenLabs (mp3) | 204 ─► speechSynthesis
```

`deliver()` manda o texto e o Enter em duas escritas: o `claude` trata
uma rajada de input como colagem, e um `\n` dentro dela é quebra de
linha, não "enviar".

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
