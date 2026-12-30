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
| `.mcp.json` | servidor MCP `projects` (`agent-runner/src/mcp/projects.mjs`); outros servidores que você adicionar ficam |
| `.claude/settings.json` | `allow: mcp__projects` (+ o que você liberar a mais), `deny` em toda ferramenta de arquivo/shell e no MCP `cockpit` de setup (que toda sessão recebe e aqui agiria na pasta do próprio assistente), `enableAllProjectMcpServers`, hooks do Cockpit |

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
  no aviso pro assistente executar. Pra repassar a resposta a outro
  projeto, ele usa `send_instruction` com `com_resposta_da_tarefa`: o
  servidor anexa a resposta inteira (ele não copia pela própria saída).
- Resposta até 2500 caracteres (`NotifyAssistant::INLINE`) vai colada no
  aviso; maior, o aviso manda ler com `get_task`
  (`GET /api/assistant/tasks/{id}?offset=`, partes de 12 mil,
  `AssistantTasks::PART`), só o que precisa. O hook guarda até 200 mil
  (`last_message` é MEDIUMTEXT).
- Projeto que não seguir o pedido (sem a marca) não avisa — dá pra ver
  com `get_project`.
- `tarefas_abertas` (`GET /api/assistant/tasks`, `?project=`) lista as que
  não voltaram; `fechar_tarefas` (`POST /api/assistant/tasks/close`
  `{ids}`) fecha as que o usuário mandar (`cancelled`,
  `AssistantTasks::close`). Fechar não interrompe o projeto: a tarefa sai da
  faixa do dock, uma marca de concluída atrasada não a reabre, e plano
  fechado libera a fila daquele projeto (`advance`).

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
  `interrupt` (o runner interrompe o turno: no chat, pelo SDK; no
  terminal, Esc. Como o Stop não roda numa interrupção, a sessão volta pra
  `idle` ali mesmo, e o runner avisa em `/agent-sessions/{id}/interrupted`
  quando o Parar vem do painel), `state` (o estado real, pro dock
  ressincronizar) e `tasks` (diretas pendentes e as de plano em qualquer
  etapa, com o que o projeto está fazendo agora).
- `AssistantSteps` — passo do assistente em português pro dock
  ("Mandando instrução pro TechRios", com a instrução como detalhe).
- `ElevenLabsSpeech` — TTS opcional (integração `elevenlabs`, chave fica
  no servidor). Voz/modelo: `COCKPIT_ELEVENLABS_VOICE_ID`,
  `COCKPIT_ELEVENLABS_MODEL`.
- `resources/js/assistant/` — microfone na topbar, Ctrl+Espaço (segurar),
  painel com o chat do assistente (o mesmo `Components/chat/ChatView`
  dos projetos), fala das respostas (uma aba só).
  Quem transcreve, em ordem: o reconhecimento do Claude
  (`useClaudeDictation` + `agent-runner/src/dictate.mjs`) e o do
  navegador. O do Claude é o que a extensão do VS Code faz: microfone
  do navegador → PCM 16 kHz → runner → `wss://api.anthropic.com/api/ws/
  speech_to_text/voice_stream` com o login OAuth da conta do terminal do
  assistente; volta `TranscriptText` (parcial, mostrado ao vivo no balão e
  no painel) e `TranscriptEndpoint` (fixa o trecho). O áudio que junta
  antes de a conexão abrir vai em blocos de até 1 s: em rajada de
  pedacinhos o serviço descarta o começo da fala. O endpoint não é
  documentado — se recusar (login vencido, mudou), o dock avisa e cai pros
  outros até ser ligado de novo.
  Clique rápido no microfone = ditado: grava sem segurar, com Cancelar e
  Enviar (Enter envia, Esc cancela).
  Na voz do navegador há também Pausar/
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
pendentes, com modo, modelo e esforço no topo), `sessao` (vê e muda
modelo, esforço, thinking e modo rápido, direto no chat da sessão), `teclar` (enter, esc, setas, ctrl-c, 1-9…), `reiniciar`
(`--resume`), `containers` (up/stop/recreate), `logs`, `abrir_pr` e
`trocar_conta` (Claude ou GitHub) e `modo` (diz ou troca plano, auto,
editar, padrão: no chat, pelo runner na hora; no terminal, reabrindo
naquele modo). Assim ele destrava menus e terminais
mortos sem mandar o usuário abrir nada. Quando um projeto bate no limite
de uso, recebe um aviso `[Cockpit]` (AccountFailover).

## Conta e modelo do assistente

- **Conta:** calculada sempre (`ClaudeAccounts::forAssistant`), nunca fixa.
  É a principal; se ela estiver no limite (com a troca automática ligada),
  a primeira conta logada e livre. Trocar a principal leva o assistente
  junto (e os projetos sem conta fixa): ocioso reabre na hora, no meio de
  uma resposta reabre quando o turno acaba (`restart_pending`).
- **Limite sem conta livre:** a sessão fica esperando (`limited_at`), o
  assistente avisa pelo canal de onde veio a mensagem quando volta, e
  voltam sozinhos, continuando, quando uma conta libera: o horário
  passa (`cockpit:resume-limited`, a cada minuto) ou o usuário usa
  "Liberar" em Configurações → Contas do Claude (limite resetado, créditos).
  O assistente volta sempre. Projeto parado há mais de
  `cockpit.resume_auto_within` (60 min) não volta sozinho: o cache já
  venceu, a volta regravaria a conversa inteira (em 03/12, um "continue"
  automático regravou 813 mil tokens) e seguiria um trabalho talvez
  abandonado. O assistente pergunta ao usuário, uma vez; um prompt novo
  (`UserPromptSubmit`) tira a sessão da espera.
- **Modelo:** Configurações → Assistente (`AssistantModel`). A lista vem do
  próprio Claude Code (o `init.models` do chat do assistente, `GET
  /sessions/:id/models` no runner), com a versão de hoje ("Sonnet 5.5",
  "Fable 5.2"), e fica guardada pra quando ele estiver fechado. Guarda-se a
  família: ela acompanha a versão mais nova quando o Claude Code do
  container é atualizado, e família nova aparece sozinha; família que sumir
  volta pro padrão da conta. Vai em todo spawn dele; aberto, troca na hora
  no chat (`POST /sessions/:id/model`) ou reabre no terminal.

## Decisões ficam com o usuário

Permissão, pergunta (AskUserQuestion) e plano (ExitPlanMode) de qualquer
projeto viram um pedido no **modal do Cockpit** (`Approvals`, hook
bloqueante em `scripts/cockpit-hook.php`, só dentro do agent-runner).
`teclar` é recusado com pedido aberto, e `send_instruction` também (o
texto cairia em cima do prompt).

**Responder pelo assistente** (chave em Configurações → Assistente,
`ApprovalRelay`, desligada por padrão): com ela ligada, o aviso de "projeto
esperando o usuário" (`NotifyAssistant`) traz os números dos pedidos, e o
assistente os repassa ao usuário, no Cockpit ou no WhatsApp. Quando o usuário
manda ("aprova", "pode rodar", "escolhe Postgres", "recusa, falta o teste"),
ele responde com as ferramentas `pedidos_pendentes` e `responder_pedido` do
MCP `projects` (`/api/assistant/approvals`), pelo mesmo `Approvals::answer`
do modal: o plano aprovado reabre no modo auto, a permissão aceita "permitir
sempre", e o modal fecha sozinho. Ele nunca decide por conta própria; com a
chave desligada, a API recusa (403) e ele só avisa.

**Avisos dos projetos** (sino no dock, `ProjectNotices`, ligado por padrão).
Desligado, `NotifyAssistant` descarta o que o assistente não pediu (projeto
esperando decisão, limite de conta); resultado de tarefa que ele mandou
chega sempre.

**Merge pelo assistente** (outra chave em Configurações → Assistente,
`MergePermission`, desligada por padrão). Pedido repassado pelo assistente
não foi digitado pelo usuário no terminal do projeto, então o modo auto do
Claude Code barra o `gh pr merge` (merge na main costuma publicar). Esse
bloqueio não abre pedido no modal, e por isso a chave de cima não alcança.
Com esta ligada, `ProjectOnboardingService::installHooks` põe
`Bash(gh pr merge:*)` no `permissions.allow` do `.claude/settings.json` de
cada projeto. Isso acontece ao salvar a chave e a cada terminal aberto, e a
regra vale antes da trava. Com ela desligada, a regra sai, inclusive se foi
posta à mão. A pasta do assistente fica de fora. A regra libera qualquer
merge que o terminal do projeto rodar, não só os pedidos pelo assistente.

A persona (`resources/assistant/CLAUDE.md`) é escrita uma vez; uma
persona igual a uma versão anterior sem edição (`CLAUDE.v0.md` a
`CLAUDE.v6.md`, toda versão que já esteve no repositório) é trocada pela
atual, com cópia em `CLAUDE.md.bak`. Persona editada fica. Ao mudar a
persona, a atual vira a próxima `CLAUDE.vN.md` em `PREVIOUS_PERSONAS`.
Trocar o nome do assistente troca o nome no arquivo; se o nome antigo é
uma palavra do próprio template ("Cockpit", "Claude"), só o título e o
"Você é …".

## Canal WhatsApp

Conversa com o assistente pelo WhatsApp, no chat da pessoa consigo mesma
("Mensagem para mim"). É a API **não oficial** (Baileys), então o número
corre risco de bloqueio pelo WhatsApp; use por sua conta.

A lib é a `libzapitu-rf`, o fork do Baileys que o Ticketz usa, na mesma versão
e com o mesmo `shouldIgnoreJid` (status, transmissão e canal ignorados). O
servidor manda o status dos contatos como `<status>` e segura toda a fila
(inclusive as mensagens do próprio chat) até ele ser confirmado; o Baileys
7.0.0-rc14 não tratava essa etiqueta, e o canal ficava "conectado" sem
receber nada. Ao trocar a lib, conferir que ela confirma o `<status>`.
A versão do WhatsApp Web também segue o Ticketz: a publicada em
`https://waversion.ticke.tz` ou a fixa (`WA_VERSION` em
`whatsapp/src/sessionRules.mjs`), a maior; versão velha o servidor recusa com
405, em loop.

### Como usar

1. Em **Configurações → WhatsApp do assistente**, clique em **Conectar**
   e leia o QR no celular (WhatsApp → Aparelhos conectados → Conectar um
   aparelho). O botão **WhatsApp** no cabeçalho do painel do assistente
   faz o mesmo.
2. No celular, abra o chat com você mesmo ("Mensagem para mim", o seu
   próprio número).
3. Ligue **Conversar pelo WhatsApp** em Configurações, ou mande
   `/cockpit-start` nesse chat. O assistente confirma.
4. Escreva como no chat do Cockpit, ou mande uma nota de voz. A
   mensagem aparece no painel do assistente, e a resposta volta no
   WhatsApp com `*Cockpit:*` na frente. A resposta a uma nota de voz
   começa com `Ouvi: "…"`: o texto exato que a transcrição devolveu, não
   a IA repetindo. Os avisos dos projetos (terminou, precisa de você)
   também chegam, com interruptor próprio em Configurações. O que você
   escreve no chat do Cockpit é respondido só no Cockpit.
5. `/cockpit-stop` (ou desligar em Configurações) encerra. O chat volta
   a ser só seu: nada mais é lido nem repassado. Também dá para pedir
   ao assistente ("desliga os avisos do WhatsApp", "para de me mandar no
   WhatsApp"): ele usa a ferramenta `canal` do MCP `projects`.

Texto e nota de voz (até 5 min); foto, vídeo e figurinha são ignorados.
Outras conversas nunca são lidas. **Desconectar** em Configurações (ou tirar o
aparelho no celular) apaga o login.

### Como funciona

```
celular, chat consigo mesmo ─► container whatsapp (whatsapp/, libzapitu-rf)
  └─ conversa ligada ─► POST /api/assistant/inbound ─► "(WhatsApp) <texto>" no assistente
  └─ nota de voz ─► POST /api/assistant/inbound-audio (o OGG) ─► AssistantAudioController
       └─ agent-runner POST /transcribe ─► OGG/Opus → PCM 16 kHz ─► voice_stream do Claude (o do ditado)
       └─ "(WhatsApp, áudio transcrito) <texto>" pro assistente; o texto volta pro "Ouvi"
assistente responde ─► hook Stop ─► IngestAgentEventService ─► evento AssistantReplied
  └─ Channels\ForwardReplyToChannels (fila) ─► WhatsAppChannel ─► POST /reply no bridge ─► "*Cockpit:* resposta"
```

- **Pouco acoplamento:** o bridge é um container à parte. O Laravel só
  conhece `config('cockpit.whatsapp.url')` (vazio desliga o canal), o
  evento `AssistantReplied` e o `WhatsApp\WhatsAppBridge`, embrulhado
  no `WhatsApp\WhatsAppChannel` (ver "Canais" abaixo).
- **O que vai para o WhatsApp:** o `Stop` do assistente traz a resposta,
  e o prompt do turno (o `summary` que o `UserPromptSubmit` gravou) diz
  de onde veio a pergunta (`Channels\TurnOrigin`):
  - começa com `(WhatsApp) ` ou `(WhatsApp, áudio transcrito) ` → vai,
    como resposta;
  - começa com `[Cockpit]` (aviso de projeto) → vai, como aviso;
  - qualquer outro (o chat do Cockpit, a voz no dock) → não vai.
- **Quem decide o quê:** a conversa (ligada ou não), os avisos (ligados
  ou não) e a sessão do WhatsApp moram no bridge
  (`~/.cockpit/whatsapp/state.json`). O Laravel repassa a resposta com o
  tipo, e o bridge descarta a resposta com a conversa desligada e o aviso
  com a conversa ou os avisos desligados.
- **Ligar e desligar:** pelo botão WhatsApp no painel do assistente, ou
  mandando `/cockpit-start` e `/cockpit-stop` no próprio chat. Com a
  conversa desligada, o chat consigo mesmo volta a ser só seu.
- **Só o próprio chat conta:** conversa com outras pessoas, mensagem
  recebida e histórico sincronizado são ignorados
  (`whatsapp/src/selfChat.mjs`).
- **Sem loop:** o que o bridge mandou (prefixo `*Cockpit:*`, ou
  `COCKPIT_WHATSAPP_PREFIX`, e o id da mensagem) nunca volta como
  pergunta.
- **Nota de voz:** o Claude Code não ouve áudio, então ela vira texto
  antes, pelo mesmo reconhecimento do Claude do ditado
  (`agent-runner/src/transcribe.mjs`, sem chave nem custo extra; usa o
  login da conta da sessão do assistente, ou de outra conta logada se
  esse venceu). O áudio vai inteiro de uma vez depois que o serviço
  abre, e o prazo do final cresce com a duração: 66 s de fala levam uns
  15 s. O assistente recebe o texto com a marca
  `(WhatsApp, áudio transcrito)`, pra relevar erro de transcrição.
- **"Ouvi":** o texto transcrito espera a próxima resposta do assistente
  (aviso de projeto não conta) e vai no começo dela; sem resposta em
  3 min, sai sozinho.
- **"Digitando…":** toda mensagem do bridge sai com o "digitando…" antes
  (presença `composing`) e uma espera proporcional ao texto, de 0,8 s a
  4 s, uma mensagem de cada vez, pra não parecer robô. O `/reply` entra
  na fila e volta na hora. No chat consigo mesmo, o celular pode não
  mostrar o "digitando…" de um aparelho conectado; a espera vale igual.
- **Mandar mensagem pra outra pessoa:** quando o usuário pede ("manda
  pro João que eu chego às 8"), o assistente usa as ferramentas
  `whatsapp_contatos` e `whatsapp_enviar` do MCP `projects`
  (`/api/assistant/whatsapp/contacts` e `/send`).
  - Os contatos são os nomes salvos no celular, que o WhatsApp sincroniza
    (`contacts.upsert`); o bridge guarda em
    `~/.cockpit/whatsapp/contacts.json`, e na primeira conexão sem nenhum
    pede a sincronização de novo (`resyncAppState`).
  - Número ditado: `onWhatsApp` decide a forma certa, com e sem o nono
    dígito do Brasil (`contacts.mjs`, `phoneCandidates`).
  - A mensagem vai como o usuário pediu, sem o prefixo `*Cockpit:*`, com
    "digitando…" no chat da pessoa, na mesma fila das outras.
  - Nada que outras pessoas mandam é lido: a regra do chat consigo mesmo
    continua.
- **Avisos dos projetos também vão:** com a conversa e os avisos
  ligados, a resposta do assistente aos avisos `[Cockpit] …` vai pro
  WhatsApp, com o "digitando…" como as outras. É de propósito: saber dos
  agentes sem estar no computador.
- **Login:** `~/.cockpit/whatsapp/auth` equivale ao login do WhatsApp.
  Não compartilhe. Deslogar pelo celular apaga a pasta, e o QR volta a
  ser pedido pelo botão.

## Canais (WhatsApp, Telegram)

Os canais de fora do navegador seguem um contrato só,
`Channels\Contracts\AssistantChannel` (`deliver`, `toggle`, `summary`),
registrados no `AppServiceProvider` com a tag `assistant.channels` e
achados pelo `Channels\ChannelRegistry`. Um canal novo é implementar a
interface e pôr na lista.

- **Origem do turno** (`Channels\TurnOrigin`): a mensagem de um canal
  entra com a marca dele (`(Telegram) …`, `(Telegram, áudio transcrito) …`);
  a resposta volta só pra ele. Aviso de projeto (`[Cockpit] …`) vai pra
  todo canal (cada um descarta se os avisos estiverem desligados). O que
  foi digitado no Cockpit fica no Cockpit.
- **Repasse:** `ForwardReplyToChannels` (fila) ouve o `AssistantReplied`.
- **Pedidos com botões:** canal que também implementa
  `Contracts\HandlesApprovals` recebe os pedidos dos agentes. O
  `Approvals` dispara o `ApprovalChanged` (evento comum, além do broadcast
  `ApprovalUpdated`), e o `SendApprovalToChannels` (fila) abre ou fecha a
  mensagem.
- **Ligar e desligar pelo assistente:** a ferramenta `canal`
  (`{channel, conversation?, notices?}`) do MCP `projects` chama
  `POST /api/assistant/channels/{canal}`.

## Canal Telegram

Conversa com o assistente por um bot seu no Telegram. API oficial (Bot
API), sem QR nem sessão que cai, e com botões pra aprovar os pedidos dos
agentes do celular.

### Como usar

1. No Telegram, fale com o [@BotFather](https://t.me/BotFather): `/newbot`
   e copie o token.
2. Em **Configurações → Telegram do assistente**, cole o token e salve.
3. Clique em **Abrir no Telegram** e toque em **Iniciar**: o link leva um
   código que pareia o seu chat. Depois disso, só ele é ouvido.
4. Mande texto, nota de voz ou imagem (foto ou arquivo de imagem, até
   5 MB, com a legenda como pergunta). A resposta volta no mesmo chat
   (sem o `Ouvi: "…"` do WhatsApp: a nota de voz já fica visível no chat).
5. Pedidos dos agentes (permissão, pergunta de escolha única, plano)
   chegam com botões. Respondido em qualquer lugar (Telegram, modal do
   Cockpit, terminal), a mensagem fecha com o desfecho.
6. Comandos no chat: `/parar` e `/voltar` (conversa), `/avisos` (liga ou
   desliga avisos e pedidos).

### Como funciona

```
telegram:poll (supervisord, container app) ─► getUpdates (long polling, 25 s)
  └─ Telegram\TelegramPoller ─► Telegram\TelegramUpdateHandler
       ├─ tópico vinculado ─► sessão atual do projeto ─► SendTelegramProjectReply no mesmo tópico
       ├─ chat pareado sem tópico, texto ─► "(Telegram) <texto>" no assistente
       ├─ nota de voz ─► getFile ─► TranscribeAudio (o mesmo do WhatsApp) ─► "(Telegram, áudio transcrito) …"
       ├─ imagem ─► getFile ─► AssistantWorkspace::send(texto, anexo) ─► agent-runner POST /sessions/:id/prompt (só modo chat)
       ├─ botão "ap:<id>:<ação>" ─► Approvals::answer
       └─ outro chat ─► ignorado (só "/start <código>" pareia, e uma vez)
AssistantReplied ─► ForwardReplyToChannels ─► TelegramChannel ─► sendMessage (pedaços de 4096)
ApprovalChanged ─► SendApprovalToChannels ─► TelegramChannel ─► mensagem com botões / editMessageText
```

- **Tópicos por projeto** ficam em Configurações → Telegram do assistente.
  Marque os projetos e salve. O poller habilita os tópicos privados no bot,
  cria um por volta e acompanha mudanças de nome. A inclusão automática
  vale para projetos criados após salvar. O primeiro ciclo pode levar 25 s.
  Os vínculos ficam em `telegram.topics.<bot>.<chat>` no banco.
  Desmarcar mantém o histórico e permite reutilizar o tópico ao remarcar.
  Mensagens em tópicos sem vínculo ativo nunca seguem ao assistente.
  A sessão é compartilhada com a web. Só prompts marcados como vindos
  do Telegram retornam ao tópico. Aprovações seguem o controle de avisos.
- **Sem URL pública:** o long polling é a conexão saindo daqui; o
  Telegram segura a resposta até chegar mensagem. O offset fica no banco
  e avança antes de tratar cada mensagem (uma que derruba o handler não
  volta em loop); o preço é que um restart no meio do tratamento perde
  aquela mensagem.
- **Tudo no Laravel:** não há container à parte. Token (criptografado),
  bot, chat pareado e interruptores ficam em `Setting`
  (`Telegram\TelegramSettings`). O poller relê a cada volta: trocar ou
  desconectar o bot na tela vale na hora.
- **Segurança:** qualquer um acha um bot pelo @, e o bot executa coisas
  nesta máquina. Fora do chat pareado nada é respondido.
- **Botões:** `Telegram\TelegramApprovalMessage` monta o texto, os
  botões, a resposta de cada botão e o desfecho, no mesmo lugar.
  Pergunta com várias questões ou múltipla escolha fica pro Cockpit.
- **Limites da Bot API:** baixa arquivos até 20 MB (a nota de voz vai até
  5 MB, como no WhatsApp).

## Gasto de tokens

Em **Configurações → Assistente**, a opção **Compactação automática do Claude**
vale para o assistente e os projetos. Desmarcar a opção desativa o envio de
`/compact` antes da troca de conta. Encerre e reabra as sessões do Claude
para desligar a compactação automática e por ociosidade nelas. O comando
manual `/compact` continua disponível.

Cada turno relê a conversa inteira (do cache: 0,1x a entrada; cache frio,
depois de 1h parada ou ao trocar de conta, regrava tudo a 2x). O tamanho da
conversa multiplica o gasto: sem limite, o assistente chegou a 431 mil
tokens e um projeto a 847 mil, e cada aviso de uma linha custava isso.

- **Compactação pelo próprio Claude Code** (`config cockpit.context`, vira
  ambiente no spawn em `agent-runner/src/contextBudget.mjs`):
  - assistente: janela de 100 mil (o mínimo aceito) e limiar de 85%. O
    contexto de entrada pode continuar perto de 70 mil depois do resumo,
    então um limiar menor pode disparar várias compactações no mesmo turno;
  - projeto: janela de 200 mil, com compactação por ociosidade
    (`CLAUDE_CODE_SLEEP_COMPACT`) antes de o cache vencer.
- **Tamanho à vista:** o fim de turno manda `context_tokens` (o uso da última
  resposta, lido do transcript pelo hook). Vai em `list_projects` e
  `get_project`; passou 25% da janela, o assistente avisa, uma vez.
- **Um turno por leva de avisos:** avisos que chegam juntos vão numa
  mensagem só (`FlushAssistantNotices`, 4 s). O mesmo limite reportado de
  novo e o mesmo pedido esperando o usuário não avisam duas vezes.
- **Pouco texto na conversa dele:** resposta de tarefa colada até 2500
  caracteres; `get_task` em partes de 12 mil, lendo só o que precisa.

### Troca de conta

O cache do prompt é por conta: trocar de conta regrava a conversa inteira na
conta nova, sempre (a extensão do VSCode também: o login novo reabre o mesmo
transcript). O que dá pra controlar é o tamanho da conversa na hora da troca.

- **Uso de cada conta:** o Claude Code manda no `rate_limit_event` as janelas
  de 5h e semanal (fração usada, reset, status). O runner repassa quando muda
  (`agent-runner/src/usage.mjs`, `POST /api/agent-sessions/{id}/usage`) e a
  conta guarda (`claude_accounts.usage`). Aparece em Configurações, no menu de
  contas e em `claude_account_usage` do `list_projects`. Só sessão em chat
  manda (o terminal não tem esse evento).
- **Compactar antes, na conta velha** (`AccountUsage`): passou de
  `cockpit.context.precompact_at` (85%, ou o limiar de aviso do servidor),
  cada sessão viva da conta com `precompact_min` (60 mil) ou mais recebe
  `/compact`. Com o cache ainda quente, custa uma leitura a 0,1x mais o
  resumo; na troca, sobra o resumo. Ociosa, na hora; no meio de um turno, no
  fim dele. Uma vez por sessão e janela. O resumo perde detalhe, por isso o
  mínimo. O `/compact` não dispara `UserPromptSubmit` nem `Stop`, então o
  status não muda.
- **Pra onde troca:** a conta com folga antes da quase no fim (que logo
  obrigaria outra troca, outra regravação); entre as com folga, a principal,
  depois a de menos uso.
- **Avisos só de sessão do Cockpit:** "esperando o usuário" e "conversa
  grande" de uma sessão que o runner não abriu (Claude no VSCode na pasta do
  projeto, que os hooks globais também reportam) não viram turno do
  assistente.

## Limites conhecidos

- Reconhecimento de voz só no Chrome/Edge, e o áudio é transcrito pelo
  serviço do navegador (Google/Microsoft).
- O assistente é mais uma sessão Claude: consome cota do plano e RAM.
- `ver_terminal` é o fim do buffer sem cores: um TUI redesenha por cima,
  então é aproximado — bom pra ler um menu ou erro, não pra tudo.
- Instrução mandada a um projeto *no meio* de um turno: o fim desse turno
  já conta como "terminou".
- Tarefa direta roda num subagente: o turno principal do projeto termina
  logo. Até a resposta marcada chegar, a tarefa fica aberta (`open_task`)
  e o projeto conta como ocupado.
- Tarefa de plano que termina o turno sem apresentar plano fica em
  `planning` (voltar sozinha pra fila poderia replanejar em loop); fecha
  pelo assistente ou pelo usuário.
- Token compartilhado: os hooks, o runner, o bridge do WhatsApp e o MCP do
  assistente usam o mesmo `hook_token`, e os projetos rodam comandos no
  container do runner, que monta `~/.cockpit` e a pasta de projetos. Um
  projeto comprometido consegue falar com a API do assistente. As ações
  que só o usuário pede (mandar WhatsApp a um contato, aprovar pedido)
  são recusadas em turno aberto por aviso, mas isolar de verdade exige
  separar o runner.
