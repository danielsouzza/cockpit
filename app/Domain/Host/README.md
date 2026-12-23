# Domain/Host

O que precisa acontecer **no computador**, fora dos containers.

## Manter o computador acordado

Para os agentes seguirem rodando (e o assistente respondendo pelo
WhatsApp) com o usuário longe. Liga e desliga em **Configurações →
Manter o computador acordado**, ou pedindo ao assistente ("mantenha-se
acordado", "pode dormir"), que usa a ferramenta `keep_awake` do MCP
`projects`.

Um container não impede o host de dormir (no macOS o Docker roda numa
VM), então quem segura é um ajudante no host, `bin/cockpit-awake`,
instalado como serviço de login por `bin/cockpit awake install` (o
`bin/cockpit install` já chama):

| Sistema | Serviço | Comando (sistema e tela) |
| --- | --- | --- |
| macOS | LaunchAgent `com.cockpit.awake` | `caffeinate -dims` |
| Linux | `systemctl --user` `cockpit-awake` | `systemd-inhibit --what=idle:sleep … sleep infinity` |
| Windows (WSL2) | sem systemd: `bin/cockpit up` sobe em segundo plano | `powershell.exe` com `SetThreadExecutionState` |

```
assistente (keep_awake) ou Configurações ─► KeepAwake::set() grava ~/.cockpit/awake/want
bin/cockpit-awake (host), a cada 2 s: want=on ─► sobe o comando; off ─► derruba
  └─ grava ~/.cockpit/awake/status.json ─► KeepAwake::status() (vivo se tem menos de 10 s)
```

- **Uma ligação só:** a pasta `~/.cockpit/awake`. O ajudante não abre
  porta nem fala com o Docker.
- **O pedido fica salvo:** depois de reiniciar o computador, o ajudante
  volta a obedecer o `want` que estava valendo.
- **Ajudante parado:** derruba o comando, e o computador volta a poder
  dormir (`status.json` com `helper: stopped`).
- **Remover:** `bin/cockpit awake uninstall`. O status do ajudante sai
  em `bin/cockpit awake status`.
- **Testado** no macOS (`pmset -g assertions` mostra o `caffeinate`) e
  com um comando de teste em Linux. Os comandos de Linux e do Windows
  saíram da documentação de cada sistema e não foram testados aqui.

## Contas do `gh` do host (Sincronizar)

**Configurações → Contas do GitHub → Sincronizar com o gh do Mac** traz
pro Cockpit as contas que o `gh` do computador tem. O container não lê o
keychain do host, então o mesmo ajudante (`bin/cockpit-awake`) roda o
`gh`, conversando pela pasta `~/.cockpit/github/sync`:

```
Configurações ─► GitHubSync grava sync/request e espera até ~15 s
bin/cockpit-awake (host), a cada volta: request ─► gh auth status --json hosts --show-token
  └─ grava sync/accounts.json (só do dono) e depois sync/status ("ok" ou "erro: ...")
GitHubSync lê, apaga os três e conecta cada conta (GitHubAccounts::connect)
```

- O `PATH` do ajudante ganha `/opt/homebrew/bin` e `/usr/local/bin`: o
  serviço de login não tem o `PATH` do shell.
- O `accounts.json` tem os tokens: sai do disco logo depois de lido.
- Ajudante instalado antes disso: `launchctl kickstart -k
  gui/$UID/com.cockpit.awake` (o bash lê o script enquanto roda).
- `COCKPIT_GH_COMMAND` troca o `gh` nos testes.
