import express from "express";
import fs from "node:fs";
import http from "node:http";
import { WebSocketServer } from "ws";
import { loadToken } from "./token.mjs";
import { accountDirs, accountStatus, ensureAccountDir, removeAccountDir } from "./accounts.mjs";
import { clearGhConfigs, removeGhConfig, writeGhConfig } from "./githubAccounts.mjs";
import { attachPage, attachPreview, sendPreviewCommand } from "./previewBridge.mjs";
import { attachDictation, readAccessToken } from "./dictate.mjs";
import { readInstructions, writeInstructions } from "./instructions.mjs";
import { findAccessToken, transcribeRoute } from "./transcribe.mjs";
import {
    spawnSession,
    attachClient,
    writeToSession,
    resizeSession,
    savePastedImage,
    liveSessionIds,
    killSession,
    stopSessionAndWait,
    claudeLoggedIn,
    onboardingDir,
    sendKeys,
    sessionScreen,
    seedDefaultConfig,
    getSession,
    claudeConfigDir,
} from "./ptyRegistry.mjs";
import {
    spawnChat,
    getChat,
    liveChatIds,
    attachChatClient,
    sendPrompt,
    chatSettings,
    applyChatSettings,
    writeToChat,
    interruptChat,
    answerPermission,
    chatRpc,
    chatKeys,
    chatScreen,
    setChatModel,
    chatModels,
    chatMode,
    setChatMode,
    stopChatAndWait,
    stopChatKeepingClients,
} from "./chatRegistry.mjs";
import { sessionUi, setSessionUi, defaultUi, setDefaultUi } from "./sessionUi.mjs";
import { interruptSession, interrupts } from "./interrupt.mjs";
import { attachOpenCodeChat, delegateToOpenCode, openCodeDelegationResult, openCodeKeyStatus, openCodeModelOptions, updateOpenCodeKey } from "./openCodeChat.mjs";

import { attachCodexChat, changeCodexAccount, codexAccounts, codexAssistantAccountLocked, codexModelOptions, connectCodex } from "./codexChat.mjs";
import { adaptSocket, claudeFrames, openCodeAdapter, validateAttachments } from "./projectChatProtocol.mjs";

const PORT = process.env.COCKPIT_AGENT_RUNNER_PORT ?? 8090;
const token = loadToken();
const COCKPIT_URL = process.env.COCKPIT_URL ?? "http://app/api/agent-events";

/** Best-effort: if Cockpit is down, it reconciles via GET /sessions later. */
function reportExit(agentSessionId) {
    if (!/^\d+$/.test(agentSessionId)) return; // terminal de login, não é sessão do Cockpit

    const url = new URL(`/api/agent-sessions/${agentSessionId}/exited`, COCKPIT_URL);

    fetch(url, { method: "POST", headers: { Authorization: `Bearer ${token}` }, signal: AbortSignal.timeout(3000) }).catch((err) =>
        console.warn(`[exit ${agentSessionId}] could not notify Cockpit:`, err.message),
    );
}

/** Conta bateu no limite: o Cockpit marca e, se ligado, troca a conta do projeto. */
function reportLimit(agentSessionId, message) {
    if (!/^\d+$/.test(agentSessionId)) return;

    const url = new URL(`/api/agent-sessions/${agentSessionId}/limit`, COCKPIT_URL);
    fetch(url, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ message }),
        signal: AbortSignal.timeout(5000),
    }).catch((err) => console.warn(`[limit ${agentSessionId}] could not notify Cockpit:`, err.message));
}

/** Uso da conta da sessão (rate_limit_event): o Cockpit grava e, perto do fim, compacta as conversas grandes. */
function reportUsage(agentSessionId, usage) {
    if (!/^\d+$/.test(agentSessionId)) return;

    const url = new URL(`/api/agent-sessions/${agentSessionId}/usage`, COCKPIT_URL);
    fetch(url, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify(usage),
        signal: AbortSignal.timeout(5000),
    }).catch((err) => console.warn(`[usage ${agentSessionId}] could not notify Cockpit:`, err.message));
}

/** Turno interrompido (Parar, Esc): o hook Stop não roda, o Cockpit tira a sessão de "rodando". */
function reportInterrupted(agentSessionId) {
    if (!/^\d+$/.test(agentSessionId)) return;

    const url = new URL(`/api/agent-sessions/${agentSessionId}/interrupted`, COCKPIT_URL);
    fetch(url, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, Accept: "application/json" },
        signal: AbortSignal.timeout(5000),
    }).catch((err) => console.warn(`[interrupt ${agentSessionId}] could not notify Cockpit:`, err.message));
}

const interruptDeps = { getChat, interruptChat, writeToSession, report: reportInterrupted };

/** Modo da sessão em chat mudou (menu, shift-tab, o próprio CLI): o Cockpit guarda pra reabrir nele. */
function reportMode(agentSessionId, mode) {
    if (!/^\d+$/.test(agentSessionId)) return;

    const url = new URL(`/api/agent-sessions/${agentSessionId}/mode`, COCKPIT_URL);
    fetch(url, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ mode }),
        signal: AbortSignal.timeout(3000),
    }).catch((err) => console.warn(`[mode ${agentSessionId}] could not notify Cockpit:`, err.message));
}

const app = express();
// 15mb: default 100kb is plenty for spawn/resize bodies but a pasted
// screenshot easily clears a couple MB once base64-inflated (~33%
// bigger than the raw bytes).
app.use(express.json({ limit: "15mb" }));

app.get("/health", (req, res) => res.json({ ok: true }));

// The browser page is served from cockpit.localhost (via the app
// container/Traefik); this listens on localhost:8090 directly — a
// different origin, so a plain fetch() (unlike the WebSocket, which
// isn't subject to CORS) needs these headers or the browser blocks the
// response outright. `*` is fine here: not open to the internet, just
// the LAN/Docker bridge, same trust boundary as everything else this
// exposes. Has to run before the auth check below — the browser's own
// preflight OPTIONS request never carries the Authorization header, so
// the auth middleware would reject every cross-origin POST before it
// even got a chance to send the real request.
app.use((req, res, next) => {
    res.header("Access-Control-Allow-Origin", "*");
    res.header("Access-Control-Allow-Headers", "Content-Type, Authorization");
    res.header("Access-Control-Allow-Methods", "GET, POST, PUT, OPTIONS");

    if (req.method === "OPTIONS") return res.sendStatus(204);

    next();
});

app.use((req, res, next) => {
    const header = req.header("authorization") ?? "";
    const provided = header.startsWith("Bearer ") ? header.slice(7) : "";

    if (provided !== token) {
        return res.status(401).json({ message: "Invalid or missing token." });
    }

    next();
});

const codexSettings = (operation) => async (req, res) => {
    try { res.json(await operation(req)); }
    catch (error) { res.status(409).json({ message: error.message }); }
};
app.get("/settings/codex", codexSettings(() => codexAccounts()));
app.post("/settings/codex", codexSettings((req) => connectCodex(req.body)));
app.put("/settings/codex/:id", codexSettings((req) => {
    if (!["login", "cancel", "logout"].includes(req.body.action)) throw new Error("Ação inválida.");
    return changeCodexAccount(req.params.id, req.body.action, req.body.key);
}));

app.get("/assistant/chat/codex/locked", codexSettings(async (req) => ({
    locked: await codexAssistantAccountLocked(req.query.directory, req.query.account),
})));
app.get("/assistant/chat/models/opencode", codexSettings(async () => ({ models: await openCodeModelOptions() })));
app.get("/assistant/chat/models/codex/:account", codexSettings(async (req) => ({ models: await codexModelOptions(req.params.account) })));

app.get("/settings/opencode", async (_req, res) => {
    try {
        res.json(await openCodeKeyStatus());
    } catch {
        res.status(500).json({ message: "Não foi possível consultar a chave do OpenCode." });
    }
});

app.put("/settings/opencode", async (req, res) => {
    const key = req.body?.key;
    if (key !== null && (typeof key !== "string" || !/^\S{1,512}$/.test(key))) {
        return res.status(422).json({ message: "Informe uma chave de API válida." });
    }
    try {
        res.json(await updateOpenCodeKey(key));
    } catch {
        res.status(502).json({ message: "Não foi possível atualizar a configuração do OpenCode." });
    }
});

app.post("/opencode/tasks", async (req, res) => {
    const { directory, text, plan } = req.body ?? {};
    if (typeof directory !== "string" || typeof text !== "string" || !text.trim()) return res.sendStatus(422);
    try {
        res.status(202).json(await delegateToOpenCode(directory, text, plan === true));
    } catch (error) {
        res.status(error.status ?? 502).json({ message: error.status ? error.message : "Não foi possível iniciar a tarefa no OpenCode." });
    }
});

app.get("/opencode/tasks/:message", async (req, res) => {
    if (typeof req.query.directory !== "string" || !/^msg_[a-zA-Z0-9]+$/.test(req.params.message)) return res.sendStatus(422);
    try {
        res.json(await openCodeDelegationResult(req.query.directory, req.params.message));
    } catch {
        res.status(502).json({ message: "Não foi possível consultar a tarefa no OpenCode." });
    }
});

// Sessions with a live `claude` process — Cockpit's source of truth for
// "is anything actually running" (see SessionLiveness).
app.get("/sessions", (req, res) => res.json({ live: [...liveSessionIds(), ...liveChatIds()] }));

// Interface (terminal | chat) de uma sessão. Trocar encerra o processo da
// outra interface; o próximo spawn sobe na nova com --resume.
app.get("/sessions/:id/ui", (req, res) => res.json({ ui: sessionUi(req.params.id), default: defaultUi() }));

app.post("/sessions/:id/ui", async (req, res) => {
    const { mode } = req.body ?? {};
    try {
        setSessionUi(req.params.id, mode);
        if (mode === "chat") await stopSessionAndWait(req.params.id);
        else await stopChatAndWait(req.params.id);
        res.json({ ok: true, ui: mode });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

app.put("/ui/default", (req, res) => {
    try {
        setDefaultUi(req.body?.mode);
        res.json({ ok: true, default: defaultUi() });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

// Tools preview_* do MCP `cockpit` → aba do Cockpit → iframe do preview
// (previewBridge.mjs). Responde quando a página responde.
app.post("/preview/command", async (req, res) => {
    const { path, action, args, tab, timeout } = req.body ?? {};
    if (!path || !action) return res.status(422).json({ ok: false, error: "path e action são obrigatórios." });
    const ms = Math.min(Math.max(Number(timeout) || 30_000, 1_000), 120_000);
    res.json(await sendPreviewCommand(path, { action, args: args ?? {}, tab: tab ?? null, timeout: ms }, ms + 5_000));
});

// Primeiro acesso: terminal com `claude` numa pasta neutra só pra logar.
// WS em /ws/sessions/login, igual a uma sessão normal.
app.get("/claude/status", (req, res) => res.json({ logged_in: claudeLoggedIn() }));

// Ditado nativo do `claude` (/voice) precisa de microfone aqui dentro: o
// PulseAudio do host (WSLg, ver docker-compose.override.yml) ou um ALSA, e
// um gravador (sox `rec` ou `arecord`). Sem isso o dock usa a voz do navegador.
app.get("/voice/status", (req, res) => {
    const pulse = (process.env.PULSE_SERVER ?? "").replace(/^unix:/, "");
    const device = (pulse !== "" && fs.existsSync(pulse)) || fs.existsSync("/dev/snd");
    const recorder = ["/usr/bin/rec", "/usr/bin/arecord"].some((bin) => fs.existsSync(bin));
    res.json({ native: device && recorder });
});

app.post("/claude/login", (req, res) => {
    try {
        spawnSession({ agentSessionId: "login", projectPath: onboardingDir() });
        res.json({ ok: true });
    } catch (err) {
        console.error("[login] spawn failed:", err);
        res.status(500).json({ message: err.message });
    }
});

app.post("/claude/login/stop", (req, res) => {
    killSession("login");
    res.json({ ok: true });
});

// Instruções globais dos agentes (~/.claude/CLAUDE.md + nomes das skills).
app.get("/instructions", (req, res) => res.json(readInstructions()));

app.put("/instructions", (req, res) => {
    try {
        res.json(writeInstructions(req.body?.content));
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

// Contas do Claude (accounts.mjs). Login de cada uma num terminal próprio:
// WS em /ws/sessions/login-<slug>.
app.get("/accounts/:slug", (req, res) => {
    try {
        res.json(accountStatus(req.params.slug));
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

app.post("/accounts/:slug/login", (req, res) => {
    try {
        const slug = req.params.slug;
        const configDir = ensureAccountDir(slug);
        spawnSession({ agentSessionId: `login-${slug}`, projectPath: onboardingDir(slug), configDir });
        res.json({ ok: true });
    } catch (err) {
        console.error("[account login] failed:", err);
        res.status(err.code === "PATH_BUSY" ? 409 : 500).json({ message: err.message });
    }
});

app.post("/accounts/:slug/login/stop", (req, res) => {
    killSession(`login-${req.params.slug}`);
    res.json({ ok: true });
});

app.delete("/accounts/:slug", (req, res) => {
    try {
        killSession(`login-${req.params.slug}`);
        removeAccountDir(req.params.slug);
        res.json({ ok: true });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

app.post("/sessions/:id/spawn", async (req, res) => {
    const { project_path, resume_session_id, permission_mode, model, initial_prompt, account, github_token, github_accounts, github_login, restart, context } = req.body ?? {};

    if (!project_path) {
        return res.status(422).json({ message: "project_path is required." });
    }

    let ghConfigDir = null;
    try {
        const configDir = account ? ensureAccountDir(account) : null;

        const ui = sessionUi(req.params.id);

        // Troca de conta: encerra só este `claude` e sobe de novo (--resume).
        // Processo vivo da OUTRA interface também sai (troca terminal ↔ chat).
        if (restart || ui === "chat") await stopSessionAndWait(req.params.id);
        // Reabrir o chat (plano/auto, troca de conta): a tela do projeto
        // continua conectada, sem passar por "encerrado".
        let clients;
        if (restart && ui === "chat") clients = await stopChatKeepingClients(req.params.id);
        else if (restart || ui === "terminal") await stopChatAndWait(req.params.id);

        // Todas as contas do GitHub (githubAccounts.mjs), a do projeto ativa.
        ghConfigDir = writeGhConfig(req.params.id, github_accounts, github_login);

        const result = (ui === "chat" ? spawnChat : spawnSession)({
            agentSessionId: req.params.id,
            configDir,
            ghConfigDir,
            // Laravel antigo, sem a lista: o token da conta do projeto; campo
            // ausente = conta padrão (arquivo).
            githubToken: github_token === undefined ? undefined : github_token || null,
            projectPath: project_path,
            resumeSessionId: resume_session_id || undefined,
            permissionMode: permission_mode || undefined,
            model: model || undefined,
            initialPrompt: initial_prompt || undefined,
            // Quando compactar (config cockpit.context do Laravel).
            context: context || undefined,
            onLimit: reportLimit,
            onUsage: reportUsage,
            onExit: (id) => {
                removeGhConfig(ghConfigDir);
                reportExit(id);
            },
            onMode: reportMode,
            clients,
        });

        res.json({ status: result.status, transcript_path: result.transcriptPath ?? null, ui });
    } catch (err) {
        removeGhConfig(ghConfigDir);
        if (err.code === "PATH_BUSY") {
            return res.status(409).json({ message: err.message });
        }

        console.error(`[spawn] session ${req.params.id} failed:`, err);
        res.status(500).json({ message: err.message });
    }
});

// Fase 4: work-item drag-drop sends the task's title/description as the
// FIRST prompt automatically — Laravel has no other way to type into a
// live pty (the browser owns the WS connection, this is server-to-server,
// no browser involved yet when a card gets dropped). Reuses the exact
// same writeToSession the browser's own keystrokes go through.
app.post("/sessions/:id/input", (req, res) => {
    const { data } = req.body ?? {};

    if (typeof data !== "string") {
        return res.status(422).json({ message: "data is required." });
    }

    // ok:false = sem processo (morreu ou nunca abriu) — quem digitou reabre.
    res.json({ ok: getChat(req.params.id) ? writeToChat(req.params.id, data) : writeToSession(req.params.id, data) });
});

// Prompt com anexos (imagem que chegou pelo Telegram): só sessão em modo
// chat, onde a imagem vai como bloco da mensagem. ok:false = sem chat aberto.
const PROMPT_MIMES = ["image/jpeg", "image/png", "image/gif", "image/webp"];
app.post("/sessions/:id/prompt", (req, res) => {
    const { text, attachments = [] } = req.body ?? {};
    const valid = Array.isArray(attachments) && attachments.every((a) => a?.kind === "image" && PROMPT_MIMES.includes(a.mime) && typeof a.data === "string");

    if (typeof text !== "string" || !valid) {
        return res.status(422).json({ message: `text e attachments (kind image, mime ${PROMPT_MIMES.join("|")}, data base64).` });
    }

    res.json({ ok: getChat(req.params.id) ? sendPrompt(req.params.id, text, attachments) : false });
});

// Assistente: ver e mudar modo, modelo, esforço, thinking e modo rápido
// de uma sessão (ferramenta `sessao`). Só no modo chat.
app.get("/sessions/:id/settings", (req, res) => {
    const settings = chatSettings(req.params.id);
    res.status(settings ? 200 : 404).json(settings ?? { message: "Sessão sem chat aberto." });
});

app.post("/sessions/:id/settings", async (req, res) => {
    try {
        const settings = await applyChatSettings(req.params.id, req.body ?? {});
        res.status(settings ? 200 : 404).json(settings ?? { message: "Sessão sem chat aberto." });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

// Assistente: ler a tela de um terminal e mandar teclas (menu, Esc, Enter).
app.get("/sessions/:id/screen", (req, res) => {
    const screen = getChat(req.params.id) ? chatScreen(req.params.id) : sessionScreen(req.params.id);
    res.json({ live: screen !== null, screen: screen ?? "", mode: chatMode(req.params.id) });
});

// Modo da sessão (ferramenta `modo` do assistente). Só no chat: no
// terminal o Cockpit reabre o `claude` naquele modo.
app.post("/sessions/:id/mode", async (req, res) => {
    if (!getChat(req.params.id)) return res.status(409).json({ message: "Sessão em terminal (ou fechada): reabra no modo." });
    try {
        res.json({ ok: true, mode: await setChatMode(req.params.id, req.body?.mode) });
    } catch (err) {
        res.status(err.status ?? 502).json({ message: err.message });
    }
});

// Interrompe o turno em andamento (dock do assistente): no chat, o SDK; no
// terminal, Esc. ok:false = sem processo.
app.post("/sessions/:id/interrupt", async (req, res) => {
    res.json({ ok: await interruptSession(req.params.id, interruptDeps) });
});

// Modelos que o Claude Code oferece à conta desta sessão (Configurações →
// Assistente mostra com a versão). 404: sem chat aberto ou ainda carregando.
app.get("/sessions/:id/models", (req, res) => {
    const models = chatModels(req.params.id);
    res.status(models ? 200 : 404).json(models ? { models } : { message: "Sem lista: o chat não está aberto ou ainda está carregando." });
});

// Modelo (o do assistente, de Configurações). Só no chat: no terminal o
// Cockpit reabre o `claude` com --model.
app.post("/sessions/:id/model", async (req, res) => {
    if (!getChat(req.params.id)) return res.status(409).json({ message: "Sessão em terminal (ou fechada): reabra com o modelo." });
    try {
        res.json({ ok: true, model: await setChatModel(req.params.id, req.body?.model ?? null) });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

app.post("/sessions/:id/keys", async (req, res) => {
    const { keys } = req.body ?? {};
    if (!Array.isArray(keys) || keys.length === 0 || keys.length > 30) {
        return res.status(422).json({ message: "keys: lista de 1 a 30 teclas." });
    }
    try {
        const ok = getChat(req.params.id) ? await chatKeys(req.params.id, keys) : await sendKeys(req.params.id, keys);
        if (ok && interrupts(keys)) reportInterrupted(req.params.id);
        res.status(ok ? 200 : 404).json(ok ? { ok } : { message: "Terminal fechado." });
    } catch (err) {
        res.status(422).json({ message: err.message });
    }
});

// Nota de voz do canal WhatsApp do assistente → texto, pelo
// reconhecimento do Claude (transcribe.mjs). Token: o da conta da sessão
// do assistente; vencido, o de qualquer outra conta logada.
app.post(
    "/transcribe",
    ...transcribeRoute({
        tokenFor: (session) => findAccessToken([(getSession(session) ?? getChat(session))?.configDir, claudeConfigDir(null), ...accountDirs()].filter(Boolean)),
    }),
);

app.post("/paste-image", (req, res) => {
    const { project_path, data, mime } = req.body ?? {};

    if (!project_path || !data) {
        return res.status(422).json({ message: "project_path and data are required." });
    }

    try {
        const filePath = savePastedImage(project_path, data, mime);
        res.json({ path: filePath });
    } catch (err) {
        console.error("[paste-image] failed:", err);
        res.status(500).json({ message: err.message });
    }
});

const server = http.createServer(app);

// Terminal I/O bypasses Laravel entirely — the browser connects straight
// here. Auth is a `?token=` query param (browsers can't set custom
// headers on the WebSocket handshake) checked against the same shared
// secret used everywhere else in this system.
const wss = new WebSocketServer({ noServer: true });

server.on("upgrade", (req, socket, head) => {
    const url = new URL(req.url, "http://localhost");

    if (url.searchParams.get("token") !== token) {
        socket.destroy();
        return;
    }

    if (url.pathname === "/ws/chat/v1/codex") {
        wss.handleUpgrade(req, socket, head, (ws) => attachCodexChat(
            ws, url.searchParams.get("directory"), url.searchParams.get("account"),
        ));
        return;
    }

    if (["/ws/chat/opencode", "/ws/chat/v1/opencode"].includes(url.pathname) && url.searchParams.has("directory")) {
        wss.handleUpgrade(req, socket, head, (ws) => attachOpenCodeChat(
            url.pathname.includes("/v1/") ? adaptSocket(ws, "opencode", openCodeAdapter()) : ws,
            url.searchParams.get("directory"),
        ));
        return;
    }

    const sessionMatch = url.pathname.match(/^\/ws\/sessions\/(\d+|login|login-[a-z0-9-]+)$/);
    if (sessionMatch) {
        wss.handleUpgrade(req, socket, head, (ws) => {
            const agentSessionId = sessionMatch[1];

            if (!attachClient(agentSessionId, ws)) {
                ws.send(JSON.stringify({ type: "not_running" }));
                ws.close();
                return;
            }

            ws.on("message", (raw) => {
                let msg;
                try {
                    msg = JSON.parse(raw);
                } catch {
                    return;
                }

                if (msg.type === "input") writeToSession(agentSessionId, msg.data);
                if (msg.type === "resize") resizeSession(agentSessionId, msg.cols, msg.rows);
            });
        });
        return;
    }

    // Sessão em modo chat (chatRegistry.mjs): JSON em vez de bytes de terminal.
    const chatMatch = url.pathname.match(/^\/ws\/chat\/(v1\/claude\/)?(\d+)$/);
    if (chatMatch) {
        wss.handleUpgrade(req, socket, head, (connection) => {
            const [, versioned, id] = chatMatch;
            const ws = versioned ? adaptSocket(connection, "claude", (frame) => claudeFrames(frame, id, getChat(id))) : connection;

            if (!attachChatClient(id, ws)) {
                ws.send(JSON.stringify({ type: "not_running" }));
                ws.close();
                return;
            }

            ws.on("message", async (raw) => {
                let msg;
                try {
                    msg = JSON.parse(raw);
                } catch {
                    return;
                }

                if (msg.type === "rpc") {
                    try {
                        const data = await chatRpc(id, msg.op, msg.args ?? {});
                        ws.send(JSON.stringify({ type: "rpc_result", rid: msg.rid, ok: true, data }));
                    } catch (err) {
                        ws.send(JSON.stringify({ type: "rpc_result", rid: msg.rid, ok: false, error: err.message }));
                    }
                    return;
                }

                try {
                    if (msg.type === "prompt" && typeof msg.text === "string") {
                        if (versioned) {
                            validateAttachments(msg.attachments ?? [], ["text", "image", "pdf"]);
                        }
                        const sent = sendPrompt(id, msg.text, Array.isArray(msg.attachments) ? msg.attachments : []);
                        if (versioned && !sent) throw new Error("Sessão do Claude indisponível.");
                        if (versioned) ws.send(JSON.stringify({ type: "accepted" }));
                    }
                    if (msg.type === "interrupt") await interruptSession(id, interruptDeps);
                    if (msg.type === "permission_answer") answerPermission(id, msg);
                } catch (err) {
                    ws.send(JSON.stringify({ type: "error", message: err.message }));
                }
            });
        });
        return;
    }

    // Ditado do dock pelo reconhecimento do Claude (dictate.mjs), com o
    // login da conta do terminal do assistente.
    const dictateMatch = url.pathname.match(/^\/ws\/dictate\/(\d+|opencode)$/);
    if (dictateMatch) {
        const id = dictateMatch[1];
        const configDir = (getSession(id) ?? getChat(id))?.configDir ?? claudeConfigDir(null);
        const accessToken = id === "opencode"
            ? findAccessToken([configDir, ...accountDirs()])
            : readAccessToken(configDir);
        wss.handleUpgrade(req, socket, head, (ws) =>
            attachDictation(ws, { token: accessToken, language: url.searchParams.get("language") || "pt" }),
        );
        return;
    }

    // Qualquer página do Cockpit: pode ser mandada abrir um projeto (previewBridge.mjs).
    if (url.pathname === "/ws/cockpit") {
        wss.handleUpgrade(req, socket, head, (ws) => attachPage(ws));
        return;
    }

    // Preview de um projeto aberto no navegador (previewBridge.mjs).
    if (url.pathname === "/ws/preview" && url.searchParams.get("path")) {
        wss.handleUpgrade(req, socket, head, (ws) => attachPreview(url.searchParams.get("path"), ws));
        return;
    }

    socket.destroy();
});

// 0.0.0.0, not 127.0.0.1: the cockpit-app Docker container calls the
// HTTP /spawn endpoint over the 'proxy' bridge network's gateway IP,
// which is a different address than loopback from this process's point
// of view (the browser, for the WebSocket, is on the host and reaches
// this the same as any other localhost port). Every HTTP request still
// needs the bearer token; every WS connection needs the token query
// param — this isn't open to the internet, just the LAN/Docker bridge.
// Já na subida: o status da conta default (Configurações, topo) lê o
// .claude.json de ~/.claude antes de qualquer terminal abrir.
seedDefaultConfig();
// Pastas de contas do GitHub de `claude` que não existem mais.
clearGhConfigs();

server.listen(PORT, "0.0.0.0", () => {
    console.log(`agent-runner listening on http://0.0.0.0:${PORT}`);
});
