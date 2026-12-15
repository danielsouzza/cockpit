import { projectMcp, codexMcpStatus } from "./codexMcp.mjs";
import { previewConnected } from "./previewBridge.mjs";
import { codexModes, codexTurnOptions } from "./codexModes.mjs";
import { createHash, randomUUID } from "node:crypto";
import { mkdir, readdir, readFile, rename, writeFile } from "node:fs/promises";
import { homedir } from "node:os";
import path from "node:path";
import { CodexRpc } from "./codexRpc.mjs";
import { codexDecision, codexItem, codexRequest } from "./codexEvents.mjs";
import { assistantDirectory, projectDirectory } from "./projectDirectory.mjs";
import { sendFrame, validateAttachments } from "./projectChatProtocol.mjs";

const storage = process.env.COCKPIT_CODEX_STORAGE ?? path.join(homedir(), ".cockpit", "codex");
const accounts = new Map();
const selections = new Map();
const activeSessions = new Map();
const exposed = () => process.env.COCKPIT_CODEX_CHAT_VERIFIED === "1";
const validId = (id) => /^[a-f0-9-]{36}$/.test(id ?? "");
const directoryKey = (directory) => createHash("sha256").update(directory).digest("hex");

async function readJson(file) {
    try { return JSON.parse(await readFile(file, "utf8")); }
    catch (error) { if (error.code !== "ENOENT") throw error; }
}

async function saveJson(file, data) {
    const temporary = file + "." + randomUUID();
    await writeFile(temporary, JSON.stringify(data), { mode: 0o600 });
    await rename(temporary, file);
}

function accountHome(id) {
    if (!validId(id)) throw new Error("Conta Codex inválida.");
    return path.join(storage, id);
}

async function loadAccount(id) {
    if (!accounts.has(id)) {
        const loading = (async () => {
            const home = accountHome(id);
            const metadata = await readJson(path.join(home, "account.json"));
            if (!metadata) throw new Error("Conta Codex não encontrada.");
            const rpc = new CodexRpc(home);
            const account = { id, home, ...metadata, rpc, sessions: new Map(), loads: new Map(), login: null, changing: false };
            rpc.on("closed", () => {
                accounts.delete(id);
                activeSessions.delete(id);
                for (const session of account.sessions.values()) {
                    session.busy = false;
                    session.pending.clear();
                    for (const ws of session.clients) ws.close(1011);
                }
            });
            rpc.on("message", (message) => routeEvent(account, message));
            try { await rpc.initialize(); }
            catch (error) { rpc.child.kill(); throw error; }
            activeSessions.set(id, account.sessions);
            return account;
        })();
        accounts.set(id, loading);
        loading.catch(() => { if (accounts.get(id) === loading) accounts.delete(id); });
    }
    return accounts.get(id);
}

export async function codexAccounts() {
    const entries = await readdir(storage).catch((error) => {
        if (error.code === "ENOENT") return [];
        throw error;
    });
    const results = await Promise.all(entries.filter(validId).map(async (id) => {
        const account = await loadAccount(id);
        const status = await account.rpc.call("account/read", { refreshToken: false });
        return { id, name: account.name, connected: !account.revoked && Boolean(status.account), revoked: account.revoked, login: account.login, error: account.loginError };
    }));
    return { enabled: exposed(), accounts: results };
}

export async function connectCodex({ name, key }) {
    if (typeof name !== "string" || !name.trim() || name.length > 80) throw new Error("Informe um nome para a conta.");
    if (key != null && (typeof key !== "string" || !/^\S{1,512}$/.test(key))) throw new Error("Chave de API inválida.");
    const id = randomUUID();
    const home = accountHome(id);
    await mkdir(home, { recursive: true, mode: 0o700 });
    await saveJson(path.join(home, "account.json"), { name: name.trim() });
    const account = await loadAccount(id);
    account.changing = true;
    try {
        await startLogin(account, key);
    } finally {
        account.changing = false;
    }
    return codexAccounts();
}

async function startLogin(account, key) {
    try {
        account.loginError = null;
        const result = await account.rpc.call("account/login/start", key ? { type: "apiKey", apiKey: key } : { type: "chatgptDeviceCode" });
        if (result.type === "chatgptDeviceCode" && account.completedLogin?.loginId !== result.loginId) {
            account.login = { loginId: result.loginId, code: result.userCode, url: result.verificationUrl };
        }
    } catch {
        account.loginError = "Não foi possível iniciar o login do Codex.";
    }
}

export async function changeCodexAccount(id, action, key) {
    const account = await loadAccount(id);
    if (account.changing || account.loads.size || [...account.sessions.values()].some(locked)) {
        throw new Error("Encerre o turno ou a aprovação antes de alterar a conta.");
    }
    account.changing = true;
    try {
        if (action === "login") {
            if (account.revoked) throw new Error("Adicione uma nova conta para continuar.");
            if (account.login) throw new Error("Já existe um login em andamento.");
            if (key != null && (typeof key !== "string" || !/^\S{1,512}$/.test(key))) throw new Error("Chave de API inválida.");
            if ((await account.rpc.call("account/read", { refreshToken: false })).account) throw new Error("Revogue a conexão antes de entrar novamente.");
            await startLogin(account, key);
        }
        if (action === "cancel" && account.login) {
            await account.rpc.call("account/login/cancel", { loginId: account.login.loginId });
            account.login = null;
        }
        if (action === "logout") {
            await account.rpc.call("account/logout");
            account.revoked = true;
            await saveJson(path.join(account.home, "account.json"), { name: account.name, revoked: true });
            account.sessions.forEach((session) => session.clients.forEach((ws) => ws.close(4001, "Conta desconectada")));
            account.sessions.clear();
        }
    } finally {
        account.changing = false;
    }
    return codexAccounts();
}

const locked = (session) => session.busy || session.pending.size > 0;

async function loadSession(account, directory, assistant) {
    if (account.sessions.has(directory)) return account.sessions.get(directory);
    if (!account.loads.has(directory)) {
        const load = (async () => {
            await mkdir(path.join(account.home, "projects"), { mode: 0o700, recursive: true });
            const file = path.join(account.home, "projects", directoryKey(directory) + ".json");
            const saved = await readJson(file);
            const config = assistant ? {
                cwd: directory, sandbox: "read-only", approvalPolicy: "never",
                config: {
                    mcp_servers: { projects: {
                        command: "node", args: [new URL("./mcp/projects.mjs", import.meta.url).pathname],
                        env: { COCKPIT_ASSISTANT_MCP_FIXED: "1" },
                    } },
                    tools: { shell: false },
                },
                developerInstructions: "Você é o assistente do Cockpit. Use o MCP projects para operar projetos e o GitHub a pedido do usuário. Delegue o trabalho nas pastas dos projetos pelo MCP. Responda em português.",
            } : {
                cwd: directory, sandbox: "workspace-write", approvalPolicy: "on-request",
                config: projectMcp(directory),
                developerInstructions: "Para testar a interface web do projeto, use as ferramentas preview_* do MCP cockpit. Comece por preview_snapshot.",
            };
            const [result, catalog, presets] = await Promise.all([
                saved ? account.rpc.call("thread/resume", { ...config, threadId: saved.id })
                    : account.rpc.call("thread/start", config),
                listModels(account.rpc),
                account.rpc.call("collaborationMode/list", {}).catch(() => ({ data: [] })),
            ]);
            const models = catalog.filter((model) => !model.hidden).map((model) => ({
                value: model.model, displayName: model.displayName, description: model.description,
                supportedEffortLevels: model.supportedReasoningEfforts.map(({ reasoningEffort }) => reasoningEffort),
                defaultEffort: model.defaultReasoningEffort,
                attachments: ["text", ...(model.inputModalities.includes("image") ? ["image"] : [])],
                isDefault: model.isDefault,
            }));
            const items = new Map(result.thread.turns.flatMap(({ items }) => items.map((item) => [item.id, item])));
            const session = {
                directory, id: result.thread.id, file, persisted: Boolean(saved), models, items,
                modes: codexModes(assistant, presets.data),
                clients: new Set(), pending: new Map(),
                busy: false, turnId: null, interruptRequested: false, model: result.model, effort: result.reasoningEffort,
            };
            account.sessions.set(directory, session);
            return session;
        })().finally(() => account.loads.delete(directory));
        account.loads.set(directory, load);
    }
    return account.loads.get(directory);
}

export async function codexAssistantAccountLocked(directory, targetAccount) {
    const assistant = await assistantDirectory(directory);
    if (!assistant) throw new Error("Pasta do assistente inválida.");
    return selections.has(assistant) || [...activeSessions].some(([id, sessions]) => {
        const session = sessions.get(assistant);
        return id !== targetAccount && session && locked(session);
    });
}

export async function codexModelOptions(id) {
    const account = await loadAccount(id);
    return (await listModels(account.rpc)).filter(({ hidden }) => !hidden)
        .map(({ model, displayName }) => ({ value: model, label: displayName }));
}

async function listModels(rpc) {
    const models = [];
    let cursor;
    do {
        const result = await rpc.call("model/list", { cursor });
        models.push(...result.data);
        cursor = result.nextCursor;
    } while (cursor);
    return models;
}

function snapshot(session) {
    return {
        type: "hello", items: [...session.items.values()].map(codexItem),
        pending: [...session.pending.values()].map(({ request }) => request),
        state: {
            ready: true, busy: session.busy, model: session.model, effort: session.effort,
            models: session.models, commands: [], capabilities: { attachments: ["text", "image"], effort: true, modes: session.modes },
        },
    };
}

function broadcast(session, frame = snapshot(session)) {
    for (const ws of session.clients) sendFrame(ws, "codex", session.id, frame);
}

function routeEvent(account, message) {
    const { method, params = {}, id } = message;
    if (method === "account/login/completed") {
        account.completedLogin = params;
        if (account.login?.loginId === params.loginId) account.login = null;
        account.loginError = params.success ? null : "O login do Codex foi cancelado ou falhou.";
        return;
    }
    const session = [...account.sessions.values()].find((candidate) => candidate.id === params.threadId);
    if (id !== undefined) {
        const request = session && codexRequest(message, session.items);
        if (request) {
            session.pending.set(id, { message, request });
            broadcast(session);
        } else {
            account.rpc.write({ id, error: { code: -32601, message: "Solicitação indisponível no Cockpit." } });
        }
        return;
    }
    if (!session) return;
    if (method === "item/started" || method === "item/completed") {
        session.items.set(params.item.id, params.item);
    } else if (method === "item/agentMessage/delta" || method === "item/plan/delta") {
        const item = session.items.get(params.itemId) ?? {
            id: params.itemId, type: method === "item/plan/delta" ? "plan" : "agentMessage", text: "",
        };
        item.text += params.delta;
        session.items.set(item.id, item);
        broadcast(session, { type: "item", item: codexItem(item) });
        return;
    } else if (method === "item/commandExecution/outputDelta") {
        const item = session.items.get(params.itemId);
        if (!item) return;
        item.aggregatedOutput = (item.aggregatedOutput ?? "") + params.delta;
        broadcast(session, { type: "item", item: codexItem(item) });
        return;
    } else if (method === "turn/diff/updated") {
        const item = { id: `${params.turnId}-diff`, type: "fileChange", changes: [{ diff: params.diff }] };
        session.items.set(item.id, item);
        broadcast(session, { type: "item", item: codexItem(item) });
        return;
    } else if (method === "turn/started") {
        session.turnId = params.turn.id;
        session.busy = true;
        if (session.interruptRequested) {
            session.interruptRequested = false;
            interruptTurn(account, session).catch((error) => broadcast(session, { type: "error", message: error.message }));
        }
    } else if (method === "turn/completed") {
        for (const item of params.turn.items) session.items.set(item.id, item);
        session.turnId = null;
        session.busy = false;
        session.interruptRequested = false;
        session.pending.clear();
        if (params.turn.error) broadcast(session, { type: "error", message: params.turn.error.message });
    } else if (method === "serverRequest/resolved") {
        session.pending.delete(params.requestId);
    } else if (method === "error") {
        broadcast(session, { type: "error", message: params.error.message });
        return;
    } else {
        return;
    }
    broadcast(session);
}

function interruptTurn(account, session) {
    return account.rpc.call("turn/interrupt", { threadId: session.id, turnId: session.turnId });
}

export async function attachCodexChat(ws, projectPath, accountId) {
    let session;
    const send = (frame) => sendFrame(ws, "codex", session?.id, frame);
    try {
        if (!exposed()) throw new Error("O chat Codex ainda aguarda validação.");
        const assistant = await assistantDirectory(projectPath);
        const directory = assistant ?? await projectDirectory(projectPath);
        if (selections.has(directory)) throw new Error("Aguarde a seleção da conta atual.");
        const loading = (async () => {
            for (const [id, sessions] of activeSessions) {
                const current = sessions.get(directory);
                if (id !== accountId && current && locked(current)) throw new Error("Interrompa ou conclua o turno antes de trocar de conta.");
            }
            const account = await loadAccount(accountId);
            if (account.revoked || account.changing || !(await account.rpc.call("account/read", { refreshToken: false })).account) {
                throw new Error("Conecte a conta Codex em Configurações.");
            }
            session = await loadSession(account, directory, Boolean(assistant));
            return account;
        })();
        selections.set(directory, loading);
        const account = await loading.finally(() => selections.delete(directory));
        if (ws.readyState !== ws.OPEN) return;
        session.clients.add(ws);
        ws.once("close", () => session.clients.delete(ws));
        send(snapshot(session));
        ws.on("message", async (raw) => {
            try {
                const message = JSON.parse(raw);
                if (message.type === "rpc" && message.op === "mcp_status") {
                    const reply = { type: "rpc_result", rid: message.rid };
                    try {
                        const servers = await codexMcpStatus(account.rpc, session.id);
                        send({ ...reply, ok: true, data: { servers, connected: previewConnected(directory) } });
                    } catch (error) {
                        send({ ...reply, ok: false, error: error.message });
                    }
                } else if (message.type === "prompt") {
                    if (account.changing || selections.has(directory) || [...activeSessions.values()].some((sessions) => {
                        const other = sessions.get(directory);
                        return other && locked(other);
                    })) throw new Error("O Codex já está processando um turno ou trocando de conta.");
                    const model = session.models.find(({ value }) => value === message.model);
                    if (!model) throw new Error("Escolha um modelo Codex disponível.");
                    const attachments = message.attachments ?? [];
                    validateAttachments(attachments, model.attachments);
                    if (typeof message.text !== "string" || (!message.text.trim() && !attachments.length)) throw new Error("Informe uma mensagem.");
                    const input = attachments.map(({ kind, mime, name, data }) => kind === "image"
                        ? { type: "image", url: `data:${mime};base64,${data}` }
                        : { type: "text", text: `<file name="${name}">\n${data}\n</file>`, text_elements: [] });
                    if (message.text.trim()) input.unshift({ type: "text", text: message.text, text_elements: [] });
                    session.busy = true;
                    session.model = model.value;
                    session.effort = model.supportedEffortLevels.includes(message.effort) ? message.effort : model.defaultEffort;
                    broadcast(session);
                    try {
                        await account.rpc.call("turn/start", {
                            threadId: session.id, model: session.model, effort: session.effort, input,
                            ...codexTurnOptions(session, message.agent),
                        });
                        if (!session.persisted) {
                            await saveJson(session.file, { id: session.id });
                            session.persisted = true;
                        }
                        send({ type: "accepted" });
                    } catch (error) {
                        if (!session.turnId) {
                            session.busy = false;
                            session.interruptRequested = false;
                        }
                        broadcast(session);
                        throw error;
                    }
                } else if (message.type === "interrupt" && session.busy) {
                    if (session.turnId) await interruptTurn(account, session);
                    else session.interruptRequested = true;
                } else if (["permission_answer", "question_answer"].includes(message.type)) {
                    const pending = session.pending.get(message.id);
                    if (!pending) throw new Error("A solicitação já foi resolvida.");
                    account.rpc.write({ id: message.id, result: codexDecision(pending.message, message) });
                    session.pending.delete(message.id);
                    broadcast(session);
                }
            } catch (error) { send({ type: "error", message: error.message }); }
        });
    } catch (error) {
        send({ type: "error", message: error.message });
        ws.close(4000);
    }
}
