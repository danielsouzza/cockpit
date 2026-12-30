/**
 * Sessão em modo chat: o mesmo `claude` do terminal, só que sem TUI —
 * falando JSON pelo stdin/stdout via Claude Agent SDK (stream-json +
 * canal de controle), o mesmo protocolo da extensão oficial do VS Code.
 * O navegador desenha a conversa (resources/js/Components/chat/).
 *
 * Mesmo contrato do ptyRegistry: um processo por sessão, um por pasta
 * (pathOwners é compartilhado), --resume no mesmo transcript — dá pra
 * alternar terminal ↔ chat na mesma conversa. Hooks, CLAUDE.md, skills e
 * MCP funcionam igual: é o CLI de verdade por baixo.
 */
import { listSessions, query } from "@anthropic-ai/claude-agent-sdk";
import { execFile, execFileSync } from "node:child_process";
import crypto from "node:crypto";
import { limitOnce } from "./contextBudget.mjs";
import { explainAuthFailure, explainAuthText } from "./authNotice.mjs";
import { changeModel, listModels } from "./chatModel.mjs";
import { changedOnly, usageOf } from "./usage.mjs";
import { changeMode, handOverClients, modeLine, nextMode, planApprovedToAuto, recordMode } from "./chatMode.mjs";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {
    COCKPIT_MCP_SERVERS,
    claudeConfigDir,
    cleanEnv,
    onboardingDir,
    pathOwners,
    prepareClaudeConfig,
    resumeTargetExists,
    transcriptFile,
} from "./ptyRegistry.mjs";

/** O mesmo `claude` do terminal (não o binário que vem no pacote do SDK). */
const CLAUDE_BIN = (() => {
    try {
        return execFileSync("which", ["claude"], { encoding: "utf8" }).trim() || undefined;
    } catch {
        return undefined;
    }
})();

// Reenviado a quem conecta. stream_event (tokens parciais) não entra.
const MAX_HISTORY = 800;
const HISTORY_FROM_TRANSCRIPT = 400;

/** O mesmo aviso de limite chega repetido do SDK: reporta uma vez por minuto. */
const reportLimitOnce = limitOnce(60_000);
const reportUsageChanged = changedOnly();

/** agentSessionId -> entry */
const chats = new Map();

/** Fila assíncrona que alimenta o stdin do `claude` (prompt em streaming). */
class InputQueue {
    #items = [];
    #waiters = [];
    #done = false;

    push(item) {
        if (this.#done) return;
        const waiter = this.#waiters.shift();
        if (waiter) waiter({ value: item, done: false });
        else this.#items.push(item);
    }

    end() {
        this.#done = true;
        for (const waiter of this.#waiters.splice(0)) waiter({ value: undefined, done: true });
    }

    [Symbol.asyncIterator]() {
        return {
            next: () => {
                if (this.#items.length) return Promise.resolve({ value: this.#items.shift(), done: false });
                if (this.#done) return Promise.resolve({ value: undefined, done: true });
                return new Promise((resolve) => this.#waiters.push(resolve));
            },
        };
    }
}

export function getChat(agentSessionId) {
    return chats.get(String(agentSessionId));
}

export function liveChatIds() {
    return [...chats.keys()];
}

/**
 * `resumeSessionAt`: retoma só até essa entrada da cadeia (Rewind).
 * `clients`: WebSockets herdados de um processo anterior (retomar outra
 * sessão / rewind sem o navegador perder a conexão).
 */
export function spawnChat(args) {
    const { agentSessionId, projectPath, resumeSessionId, resumeSessionAt, permissionMode, model, initialPrompt, configDir = null, githubToken = undefined, context, account = null, onExit, onLimit, onUsage, clients } = args;
    const key = String(agentSessionId);
    if (chats.has(key)) return { status: "already_running" };

    const owner = pathOwners.get(projectPath);
    if (owner && owner !== key) {
        const err = new Error(`Project folder already has a live session (#${owner}).`);
        err.code = "PATH_BUSY";
        throw err;
    }

    const canResume = resumeSessionId && resumeTargetExists(projectPath, resumeSessionId);
    const isOnboarding = projectPath.startsWith(onboardingDir());
    if (!isOnboarding) prepareClaudeConfig(configDir, projectPath);

    const input = new InputQueue();
    const abortController = new AbortController();
    const entry = {
        key,
        spawnArgs: { ...args, clients: undefined, initialPrompt: undefined, resumeSessionAt: undefined },
        projectPath,
        configDir: claudeConfigDir(configDir),
        // { name, email } da conta do Cockpit: o erro de login vencido diz qual é.
        account,
        input,
        abortController,
        clients: clients ?? new Set(),
        history: canResume ? readTranscript(projectPath, resumeSessionId, resumeSessionAt) : [],
        pending: new Map(),
        stream: {},
        streamId: null,
        typed: "",
        files: null,
        state: {
            ready: false,
            busy: false,
            sessionId: canResume ? resumeSessionId : null,
            cwd: projectPath,
            model: null,
            permissionMode: permissionMode ?? "default",
            effort: null,
            thinking: true,
            ultracode: false,
            fast: false,
            outputStyle: "default",
            outputStyles: [],
            commands: [],
            agents: [],
            models: [],
            account: null,
            version: null,
            lastResult: null,
        },
        query: null,
    };

    entry.query = query({
        prompt: input,
        options: {
            cwd: projectPath,
            resume: canResume ? resumeSessionId : undefined,
            resumeSessionAt: canResume ? resumeSessionAt : undefined,
            // 'default': pergunta pelo canUseTool (sem modo, o CLI pode cair no auto).
            permissionMode: permissionMode ?? "default",
            // O do assistente (Configurações); sem ele, o padrão da conta.
            model: model || undefined,
            env: cleanEnv(configDir, githubToken, context),
            pathToClaudeCodeExecutable: CLAUDE_BIN,
            abortController,
            systemPrompt: { type: "preset", preset: "claude_code" },
            settingSources: ["user", "project", "local"],
            mcpServers: isOnboarding ? undefined : COCKPIT_MCP_SERVERS,
            allowedTools: isOnboarding ? undefined : ["mcp__cockpit"],
            includePartialMessages: true,
            // Rewind volta os arquivos também (rewindFiles).
            enableFileCheckpointing: true,
            canUseTool: (toolName, toolInput, opts) => askPermission(entry, toolName, toolInput, opts),
            stderr: (data) => process.stderr.write(`[chat ${key}] ${data}`),
        },
    });

    chats.set(key, entry);
    pathOwners.set(projectPath, key);

    pump(entry, { onExit, onLimit, onUsage });
    // Promessa guardada: quem precisa da lista de modelos (applyChatSettings) espera.
    entry.meta = loadMeta(entry);
    if (clients) for (const ws of clients) sendHello(entry, ws);

    if (initialPrompt) sendPrompt(key, initialPrompt);

    return { status: "spawned" };
}

async function pump(entry, { onExit, onLimit, onUsage }) {
    const { key } = entry;
    try {
        for await (const sdkMsg of entry.query) {
            const msg = explainAuthFailure(sdkMsg, entry.account);
            if (msg.type === "system" && msg.subtype === "init") {
                patchState(entry, {
                    sessionId: msg.session_id,
                    model: msg.model,
                    outputStyle: msg.output_style ?? entry.state.outputStyle,
                });
                recordMode(entry, msg.permissionMode, patchState);
            }

            // O CLI trocou de modo sozinho (saiu do plano, EnterPlanMode).
            if (msg.type === "system" && msg.subtype === "status") recordMode(entry, msg.permissionMode, patchState);

            if (msg.type === "result") {
                patchState(entry, {
                    busy: false,
                    lastResult: { cost: msg.total_cost_usd, durationMs: msg.duration_ms, turns: msg.num_turns, usage: msg.usage, isError: msg.is_error },
                });
            }

            if (msg.type === "assistant" && msg.error === "rate_limit" && onLimit) {
                const text = textOf(msg.message?.content) || "Limite de uso atingido.";
                if (reportLimitOnce(key, text)) onLimit(key, text);
            }

            // Uso da conta (5h/semana): o Cockpit mostra e compacta antes de acabar.
            if (msg.type === "rate_limit_event" && onUsage) {
                const usage = usageOf(msg.rate_limit_info);
                if (usage && reportUsageChanged(key, usage)) onUsage(key, usage);
            }

            if (msg.type === "stream_event") trackPartialMessage(entry, msg.event);
            else remember(entry, msg);
            if (msg.type === "result") {
                entry.stream = {};
                entry.streamId = null;
            }
            broadcast(entry, { type: "sdk", msg });

            planApprovedToAuto(entry, msg, patchState).catch((err) => console.warn(`[chat ${key}] plano aprovado, mas o modo auto não entrou:`, err.message));
        }
    } catch (err) {
        if (!entry.abortController.signal.aborted) {
            console.error(`[chat ${key}] process ended with error:`, err.message);
            broadcast(entry, { type: "error", message: explainAuthText(err.message, entry.account) });
        }
    } finally {
        for (const p of entry.pending.values()) p.resolve({ behavior: "deny", message: "Sessão encerrada." });
        entry.pending.clear();
        if (chats.get(key) === entry) chats.delete(key);
        if (pathOwners.get(entry.projectPath) === key) pathOwners.delete(entry.projectPath);
        // Reinício (retomar/rewind): os clientes passam pro processo novo.
        if (!entry.restarting) {
            broadcast(entry, { type: "exit" });
            onExit?.(key);
        }
        entry.exited?.();
    }
}

/** Comandos (/), modelos, conta, estilos — o initialize responde logo no spawn. */
async function loadMeta(entry) {
    try {
        const init = await entry.query.initializationResult();
        patchState(entry, {
            ready: true,
            commands: (init.commands ?? []).map((c) => ({ name: c.name, description: c.description, argumentHint: c.argumentHint, builtin: c.builtin ?? false, aliases: c.aliases })),
            agents: (init.agents ?? []).map((a) => ({ name: a.name, description: a.description })),
            models: (init.models ?? []).map((m) => ({
                value: m.value,
                resolvedModel: m.resolvedModel,
                displayName: m.displayName,
                description: m.description,
                supportsEffort: m.supportsEffort,
                supportedEffortLevels: m.supportedEffortLevels,
            })),
            outputStyle: init.output_style ?? entry.state.outputStyle,
            outputStyles: init.available_output_styles ?? [],
            account: init.account ?? null,
            version: init.claude_code_version ?? null,
            fast: init.fast_mode_state === "on",
            ...settingsDefaults(entry.projectPath),
        });
    } catch (err) {
        if (!entry.abortController.signal.aborted) console.warn(`[chat ${entry.key}] initialize failed:`, err.message);
    }
}

function askPermission(entry, toolName, toolInput, { signal, suggestions, toolUseID, blockedPath, decisionReason, title, description }) {
    const id = crypto.randomUUID();
    return new Promise((resolve) => {
        const request = {
            id,
            toolName,
            input: toolInput,
            toolUseID,
            blockedPath,
            reason: typeof decisionReason === "string" ? decisionReason : undefined,
            title,
            description,
            alwaysLabel: alwaysLabel(suggestions),
        };
        entry.pending.set(id, { request, suggestions, input: toolInput, resolve });
        broadcast(entry, { type: "permission", request });

        signal?.addEventListener("abort", () => {
            if (!entry.pending.delete(id)) return;
            resolve({ behavior: "deny", message: "Cancelado." });
            broadcast(entry, { type: "permission_resolved", id });
        });
    });
}

/** Texto do "Sim, e não perguntar de novo pra …" a partir das sugestões do CLI. */
function alwaysLabel(suggestions) {
    if (!suggestions?.length) return null;
    const parts = [];
    for (const s of suggestions) {
        if (s.type === "addRules") for (const r of s.rules ?? []) parts.push(r.ruleContent ? `${r.toolName}(${r.ruleContent})` : r.toolName);
        if (s.type === "setMode") parts.push(s.mode === "acceptEdits" ? "edições nesta sessão" : s.mode);
        if (s.type === "addDirectories") parts.push(...(s.directories ?? []));
    }
    return parts.join(", ") || "esta ação";
}

/**
 * Resposta do navegador a um pedido de permissão. `updatedInput` serve
 * pro AskUserQuestion (answers) e pra editar o comando antes de aprovar.
 */
export function answerPermission(agentSessionId, { id, behavior, always, updatedInput, message }) {
    const entry = getChat(agentSessionId);
    const pending = entry?.pending.get(id);
    if (!pending) return false;

    entry.pending.delete(id);
    // Plano aprovado aqui (não no modal): quando o ExitPlanMode termina, vai pro auto (chatMode.mjs).
    if (behavior === "allow" && pending.request.toolName === "ExitPlanMode") entry.planToAuto = pending.request.toolUseID;
    pending.resolve(
        behavior === "allow"
            ? { behavior: "allow", updatedInput: updatedInput ?? pending.input, updatedPermissions: always ? pending.suggestions : undefined }
            : { behavior: "deny", message: message || "O usuário recusou.", interrupt: !message },
    );
    broadcast(entry, { type: "permission_resolved", id });
    return true;
}

/**
 * Mensagem do usuário. `attachments`: [{ kind: image|pdf|text, mime,
 * data(base64 ou texto), name }] — imagem e PDF vão como blocos de
 * verdade; texto vai embutido.
 */
export function sendPrompt(agentSessionId, text, attachments = []) {
    const entry = getChat(agentSessionId);
    if (!entry) return false;

    const blocks = [];
    for (const a of attachments) {
        if (a.kind === "image" || (!a.kind && a.mime?.startsWith("image/"))) blocks.push({ type: "image", source: { type: "base64", media_type: a.mime, data: a.data } });
        else if (a.kind === "pdf") blocks.push({ type: "document", source: { type: "base64", media_type: "application/pdf", data: a.data }, title: a.name });
        else if (a.kind === "text") blocks.push({ type: "text", text: `<file name="${a.name}">\n${a.data}\n</file>` });
    }
    const content = blocks.length ? [...blocks, { type: "text", text }] : text;
    const message = { role: "user", content };
    // uuid nosso: é o mesmo que o CLI grava no transcript (Rewind acha a mensagem).
    const uuid = crypto.randomUUID();

    entry.input.push({ type: "user", message, parent_tool_use_id: null, uuid });

    // /clear começa outra conversa: a tela também recomeça.
    if (!blocks.length && /^\/clear\s*$/.test(text.trim())) {
        entry.history = [];
        for (const ws of entry.clients) sendHello(entry, ws);
        patchState(entry, { busy: true });
        return true;
    }

    // O SDK não ecoa o que o usuário mandou; ecoa aqui pra todo cliente ver.
    const echo = { type: "user", message, parent_tool_use_id: null, uuid, local: true };
    remember(entry, echo);
    broadcast(entry, { type: "sdk", msg: echo });
    patchState(entry, { busy: true });
    return true;
}

/**
 * /sessions/:id/input (assistente, card arrastado): chega como no
 * terminal — texto e depois "\r". Junta até o Enter e manda.
 */
export function writeToChat(agentSessionId, data) {
    const entry = getChat(agentSessionId);
    if (!entry) return false;

    entry.typed += data;
    const match = entry.typed.match(/^([\s\S]*?)[\r\n]+$/);
    if (match) {
        entry.typed = "";
        const text = match[1].trim();
        if (text) sendPrompt(agentSessionId, text);
    }
    return true;
}

export async function interruptChat(agentSessionId) {
    const entry = getChat(agentSessionId);
    if (!entry) return false;
    await entry.query.interrupt().catch(() => {});
    return true;
}

/** Teclas do assistente, traduzidas pro que fazem no chat. */
export async function chatKeys(agentSessionId, keys) {
    const entry = getChat(agentSessionId);
    if (!entry) return false;

    for (const k of keys) {
        const pending = [...entry.pending.values()][0];
        if (k === "esc" || k === "ctrl-c") await interruptChat(agentSessionId);
        else if (k === "enter" && pending) answerPermission(agentSessionId, { id: pending.request.id, behavior: "allow" });
        else if (k === "enter") writeToChat(agentSessionId, "\r");
        else if ((k === "y" || k === "1") && pending) answerPermission(agentSessionId, { id: pending.request.id, behavior: "allow" });
        else if (k === "2" && pending) answerPermission(agentSessionId, { id: pending.request.id, behavior: "allow", always: true });
        else if ((k === "n" || k === "3") && pending) answerPermission(agentSessionId, { id: pending.request.id, behavior: "deny" });
        else if (k === "shift-tab") await changeMode(entry, nextMode(entry.state.permissionMode), patchState);
    }
    return true;
}

/** Modos que o assistente pode pôr numa sessão (bypassPermissions fica só com o usuário). */
export const SETTABLE_MODES = ["default", "acceptEdits", "plan", "auto"];
const MODE_LABELS = { default: "Manual", acceptEdits: "Editar automaticamente", plan: "Plano", auto: "Auto", bypassPermissions: "Sem permissões" };

/** Modo, modelo e esforço da sessão — pra ferramenta `sessao` do assistente. */
export function chatSettings(agentSessionId) {
    const entry = getChat(agentSessionId);
    if (!entry) return null;
    const s = entry.state;
    return {
        mode: s.permissionMode,
        modeLabel: MODE_LABELS[s.permissionMode] ?? s.permissionMode,
        model: s.model ?? "default",
        effort: s.effort ?? "default",
        thinking: s.thinking !== false,
        fast: Boolean(s.fast),
        busy: Boolean(s.busy),
        modes: SETTABLE_MODES,
        models: (s.models ?? []).map((m) => ({ value: m.value, name: m.displayName })),
        efforts: ["default", ...EFFORTS],
    };
}

/**
 * Muda o que vier (undefined = não mexe). Valida tudo antes de mexer em
 * qualquer coisa: ou aplica o pedido inteiro, ou nada.
 */
export async function applyChatSettings(agentSessionId, { mode, model, effort, thinking, fast } = {}) {
    await getChat(agentSessionId)?.meta;
    const current = chatSettings(agentSessionId);
    if (!current) return null;

    if (mode !== undefined && !SETTABLE_MODES.includes(mode)) throw new Error(`Modo inválido: ${mode}. Use ${SETTABLE_MODES.join(", ")}.`);
    if (model !== undefined && model !== "default" && !current.models.some((m) => m.value === model)) {
        throw new Error(`Modelo inválido: ${model}. Use ${current.models.map((m) => m.value).join(", ")}.`);
    }
    if (effort !== undefined && !current.efforts.includes(effort)) throw new Error(`Esforço inválido: ${effort}. Use ${current.efforts.join(", ")}.`);

    if (mode !== undefined) await chatRpc(agentSessionId, "set_mode", { mode });
    if (model !== undefined) await chatRpc(agentSessionId, "set_model", { model: model === "default" ? null : model });
    if (effort !== undefined) await chatRpc(agentSessionId, "set_effort", { level: effort === "default" ? null : effort });
    if (thinking !== undefined) await chatRpc(agentSessionId, "set_thinking", { on: thinking });
    if (fast !== undefined) await chatRpc(agentSessionId, "set_fast", { on: fast });

    return chatSettings(agentSessionId);
}

/** "Tela" em texto pro assistente ler: fim da conversa + pedido pendente. */
export function chatScreen(agentSessionId, maxChars = 4000) {
    const entry = getChat(agentSessionId);
    if (!entry) return null;

    const lines = [];
    for (const msg of entry.history) {
        if (msg.type === "assistant") {
            for (const block of msg.message?.content ?? []) {
                if (block.type === "text") lines.push(block.text);
                if (block.type === "tool_use") lines.push(`⏺ ${block.name}(${JSON.stringify(block.input).slice(0, 200)})`);
            }
        }
        if (msg.type === "user") {
            const text = typeof msg.message?.content === "string" ? msg.message.content : textOf(msg.message?.content);
            if (text) lines.push(`> ${text}`);
        }
        if (msg.type === "result" && msg.is_error) lines.push(`[erro] ${msg.result ?? msg.subtype}`);
    }
    for (const { request } of entry.pending.values()) {
        lines.push(`\nPermissão pendente: ${request.toolName} ${JSON.stringify(request.input).slice(0, 300)}\n1. Sim  2. Sim, sempre  3. Não`);
    }
    if (entry.state.busy) lines.push("\n(trabalhando…)");
    // Cabeçalho depois do corte: o fim da conversa não pode comê-lo.
    const st = entry.state;
    const header = `[${modeLine(st.permissionMode)} · modelo: ${st.model ?? "padrão"} · esforço: ${st.effort ?? "padrão"}]`;
    return `${header}\n${lines.join("\n").slice(-maxChars)}`;
}

export function attachChatClient(agentSessionId, ws) {
    const entry = getChat(agentSessionId);
    if (!entry) return false;

    entry.clients.add(ws);
    sendHello(entry, ws);
    // Busca a entrada atual a cada fechamento: depois de um reinício, o set é o mesmo objeto.
    ws.on("close", () => entry.clients.delete(ws));
    return true;
}

function trackPartialMessage(entry, event) {
    if (event.type === "message_start") entry.streamId = event.message?.id ?? null;
    if (!entry.streamId) return;
    const { index } = event;
    if (event.type === "content_block_start") {
        const blocks = entry.stream[entry.streamId] ??= {};
        blocks[index] = { type: event.content_block?.type, text: "" };
    }
    if (event.type === "content_block_delta") {
        const text = event.delta?.text ?? event.delta?.thinking;
        if (!text) return;
        const blocks = entry.stream[entry.streamId] ??= {};
        const block = blocks[index] ??= { type: event.delta?.type === "thinking_delta" ? "thinking" : "text", text: "" };
        block.text += text;
    }
}

function sendHello(entry, ws) {
    if (ws.readyState !== ws.OPEN) return;
    ws.send(
        JSON.stringify({
            type: "hello",
            state: entry.state,
            history: entry.history,
            pending: [...entry.pending.values()].map((p) => p.request),
            ...(ws.projectChatVersion ? { draft: entry.stream, streamId: entry.streamId } : {}),
        }),
    );
}

export function stopChat(agentSessionId) {
    const entry = getChat(agentSessionId);
    if (!entry) return;
    entry.input.end();
    entry.abortController.abort();
}

export function stopChatAndWait(agentSessionId, timeoutMs = 8000) {
    const entry = getChat(agentSessionId);
    if (!entry) return Promise.resolve();

    return new Promise((resolve) => {
        const timer = setTimeout(resolve, timeoutMs);
        entry.exited = () => {
            clearTimeout(timer);
            setImmediate(resolve);
        };
        stopChat(agentSessionId);
    });
}

/**
 * Sobe o processo de novo com outra retomada (outra sessão, ou a mesma
 * até um ponto — Rewind) sem o navegador perder a conexão.
 */
async function restartChat(entry, { resumeSessionId, resumeSessionAt }) {
    const clients = await stopChatKeepingClients(entry.key);
    return spawnChat({ ...entry.spawnArgs, resumeSessionId, resumeSessionAt, clients });
}

/**
 * Encerra o processo sem "exit" pro navegador e devolve os clientes, pra
 * passar ao processo novo (rewind, ou /spawn com restart: plano/auto das
 * tarefas do assistente, trocar conta). undefined = não havia chat.
 */
export async function stopChatKeepingClients(agentSessionId) {
    const clients = handOverClients(getChat(agentSessionId));
    await stopChatAndWait(agentSessionId);
    return clients;
}

/** Modo em vigor (null = sem chat aberto). */
export function chatMode(agentSessionId) {
    return getChat(agentSessionId)?.state.permissionMode ?? null;
}

/** Troca de modo pedida pelo Cockpit (ferramenta `modo` do assistente). */
export async function setChatMode(agentSessionId, mode) {
    const entry = getChat(agentSessionId);
    if (!entry) return null;
    return changeMode(entry, mode, patchState);
}

/* ── Chamadas do navegador (menu, painéis) ─────────────────────────── */

const EFFORTS = ["low", "medium", "high", "xhigh"];

/**
 * {type:"rpc", rid, op, args} → {type:"rpc_result", rid, ok, data|error}.
 * Tudo que o menu / e os painéis da extensão fazem, via controle do CLI
 * ou lendo os arquivos que o próprio CLI lê.
 */
/** Modelos que o Claude Code ofereceu a esta sessão (null = sem chat ou ainda carregando). */
export function chatModels(agentSessionId) {
    return listModels(getChat(agentSessionId));
}

/** Troca de modelo pedida pelo Cockpit (modelo do assistente em Configurações). null = sem chat. */
export async function setChatModel(agentSessionId, model) {
    const entry = getChat(agentSessionId);
    if (!entry) return null;
    await changeModel(entry, model, patchState);
    return entry.state.model;
}

export async function chatRpc(agentSessionId, op, args = {}) {
    const entry = getChat(agentSessionId);
    if (!entry) throw new Error("Sessão sem processo.");
    const q = entry.query;

    switch (op) {
        case "set_mode":
            await changeMode(entry, args.mode, patchState);
            return entry.state;
        case "set_model":
            await changeModel(entry, args.model, patchState);
            return entry.state;
        case "set_effort":
            if (args.level != null && !EFFORTS.includes(args.level)) throw new Error("Esforço inválido.");
            await q.applyFlagSettings({ effortLevel: args.level ?? null });
            return patchState(entry, { effort: args.level ?? null });
        case "set_thinking":
            await q.applyFlagSettings({ alwaysThinkingEnabled: Boolean(args.on) });
            return patchState(entry, { thinking: Boolean(args.on) });
        case "set_ultracode":
            await q.applyFlagSettings({ ultracode: Boolean(args.on) });
            return patchState(entry, { ultracode: Boolean(args.on) });
        case "set_fast":
            await q.applyFlagSettings({ fastMode: Boolean(args.on) });
            return patchState(entry, { fast: Boolean(args.on) });
        case "set_output_style":
            await q.applyFlagSettings({ outputStyle: args.style });
            return patchState(entry, { outputStyle: args.style });

        case "mcp_status":
            return q.mcpServerStatus();
        case "mcp_toggle":
            await q.toggleMcpServer(args.name, Boolean(args.enabled));
            return q.mcpServerStatus();
        case "mcp_reconnect":
            await q.reconnectMcpServer(args.name);
            return q.mcpServerStatus();
        // Login OAuth de servidor MCP (needs-auth): devolve authUrl pro
        // navegador. O retorno cai em localhost:porta dentro do container,
        // que o navegador não alcança: o usuário cola esse endereço e ele
        // volta pelo mcp_oauth_callback.
        case "mcp_authenticate":
            return q.mcpAuthenticate(args.name);
        case "mcp_oauth_callback":
            await q.mcpSubmitOAuthCallbackUrl(args.name, args.url);
            return q.mcpServerStatus();
        case "mcp_clear_auth":
            await q.mcpClearAuth(args.name);
            return q.mcpServerStatus();

        case "context_usage":
            return q.getContextUsage();
        case "account":
            return { account: await q.accountInfo().catch(() => entry.state.account), context: await q.getContextUsage().catch(() => null), lastResult: entry.state.lastResult };
        case "status":
            return {
                version: entry.state.version,
                sessionId: entry.state.sessionId,
                cwd: entry.projectPath,
                model: entry.state.model,
                permissionMode: entry.state.permissionMode,
                account: entry.state.account,
                configDir: entry.configDir,
                mcp: await q.mcpServerStatus().catch(() => []),
            };

        case "stop_task":
            return q.stopTask(args.taskId);

        case "list_sessions": {
            const sessions = await listSessions({ dir: entry.projectPath, limit: 60 });
            return sessions.filter((s) => !s.archived).map((s) => ({ id: s.sessionId, title: s.customTitle || s.summary || s.firstPrompt || s.sessionId, modified: s.lastModified, branch: s.gitBranch, current: s.sessionId === entry.state.sessionId }));
        }
        case "resume_session":
            await restartChat(entry, { resumeSessionId: args.sessionId });
            return { ok: true };

        case "rewind": {
            // Volta pra antes da mensagem `uuid`: arquivos (checkpoint) e conversa.
            const parent = parentOf(entry.projectPath, entry.state.sessionId, args.uuid);
            if (args.files !== false) await q.rewindFiles(args.uuid).catch((err) => console.warn("[chat] rewindFiles:", err.message));
            if (args.conversation !== false) {
                if (parent) await restartChat(entry, { resumeSessionId: entry.state.sessionId, resumeSessionAt: parent });
                else await restartChat(entry, { resumeSessionId: null });
            }
            return { ok: true };
        }

        case "list_files":
            return searchFiles(entry, String(args.query ?? ""));

        case "settings":
            return readSettings(entry.projectPath);
        case "remove_permission_rule":
            return removePermissionRule(entry, args);
        case "add_permission_rule":
            return addPermissionRule(entry, args);

        case "instructions":
            return instructionFiles(entry.projectPath);
        case "save_instruction":
            return saveInstruction(entry.projectPath, args.path, args.content);

        case "memory":
            return memoryFiles(entry.projectPath);
        case "delete_memory":
            return deleteMemory(entry.projectPath, args.name);

        default:
            throw new Error(`Operação desconhecida: ${op}`);
    }
}

/** A entrada da cadeia logo antes de `uuid` no transcript (ponto do fork). */
function parentOf(projectPath, sessionId, uuid) {
    if (!sessionId) return null;
    try {
        for (const line of fs.readFileSync(transcriptFile(projectPath, sessionId), "utf8").split("\n")) {
            if (!line.includes(uuid)) continue;
            const e = JSON.parse(line);
            if (e.uuid === uuid) return e.parentUuid ?? null;
        }
    } catch {
        // sem transcript
    }
    return null;
}

/** Arquivos do projeto pro @: git ls-files (rastreados + novos não ignorados), em cache. */
async function searchFiles(entry, q) {
    if (!entry.files || Date.now() - entry.files.at > 30_000) {
        const list = await new Promise((resolve) =>
            execFile("git", ["ls-files", "--cached", "--others", "--exclude-standard"], { cwd: entry.projectPath, maxBuffer: 32 * 1024 * 1024 }, (err, out) =>
                resolve(err ? [] : out.split("\n").filter(Boolean)),
            ),
        );
        entry.files = { at: Date.now(), list };
    }
    const needle = q.toLowerCase();
    const scored = [];
    for (const f of entry.files.list) {
        const lower = f.toLowerCase();
        const i = lower.indexOf(needle);
        if (needle && i === -1) continue;
        const base = lower.lastIndexOf("/") + 1;
        scored.push([i >= base ? 0 : 1, f.length, f]);
        if (scored.length > 4000) break;
    }
    scored.sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    return scored.slice(0, 30).map((s) => s[2]);
}

/* ── Configurações (permissões, hooks), instruções e memória ─────────── */

function settingsFiles(projectPath) {
    return {
        user: path.join(os.homedir(), ".claude", "settings.json"),
        project: path.join(projectPath, ".claude", "settings.json"),
        local: path.join(projectPath, ".claude", "settings.local.json"),
    };
}

function readJson(file) {
    try {
        return JSON.parse(fs.readFileSync(file, "utf8"));
    } catch {
        return null;
    }
}

function writeJsonAtomic(file, data) {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    const tmp = `${file}.cockpit-${process.pid}-${Date.now()}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify(data, null, 2) + "\n");
    fs.renameSync(tmp, file);
}

/** Esforço e thinking como o CLI resolve: user < project < local. */
function settingsDefaults(projectPath) {
    const out = {};
    for (const file of Object.values(settingsFiles(projectPath))) {
        const data = readJson(file);
        if (data?.effortLevel) out.effort = data.effortLevel;
        if (typeof data?.alwaysThinkingEnabled === "boolean") out.thinking = data.alwaysThinkingEnabled;
    }
    return out;
}

function readSettings(projectPath) {
    const out = {};
    for (const [source, file] of Object.entries(settingsFiles(projectPath))) {
        const data = readJson(file);
        out[source] = { file, exists: data !== null, permissions: data?.permissions ?? {}, hooks: data?.hooks ?? {} };
    }
    return out;
}

function editRules(entry, { source, behavior, rule }, fn) {
    const file = settingsFiles(entry.projectPath)[source];
    if (!file || !["allow", "deny", "ask"].includes(behavior)) throw new Error("Origem ou tipo inválido.");
    const data = readJson(file) ?? {};
    data.permissions ??= {};
    data.permissions[behavior] = fn(data.permissions[behavior] ?? [], rule);
    writeJsonAtomic(file, data);
    return readSettings(entry.projectPath);
}

function removePermissionRule(entry, args) {
    return editRules(entry, args, (list, rule) => list.filter((r) => r !== rule));
}

function addPermissionRule(entry, args) {
    if (!args.rule?.trim()) throw new Error("Regra vazia.");
    return editRules(entry, { ...args, rule: args.rule.trim() }, (list, rule) => (list.includes(rule) ? list : [...list, rule]));
}

function instructionPaths(projectPath) {
    return [
        { scope: "Projeto", path: path.join(projectPath, "CLAUDE.md") },
        { scope: "Projeto (.claude)", path: path.join(projectPath, ".claude", "CLAUDE.md") },
        { scope: "Local (não versionado)", path: path.join(projectPath, "CLAUDE.local.md") },
        { scope: "Usuário", path: path.join(os.homedir(), ".claude", "CLAUDE.md") },
    ];
}

function instructionFiles(projectPath) {
    return instructionPaths(projectPath).map((f) => {
        let content = null;
        try {
            content = fs.readFileSync(f.path, "utf8");
        } catch {
            // não existe
        }
        return { ...f, exists: content !== null, content: content ?? "" };
    });
}

function saveInstruction(projectPath, file, content) {
    if (!instructionPaths(projectPath).some((f) => f.path === file)) throw new Error("Arquivo fora da lista.");
    if (typeof content !== "string") throw new Error("Conteúdo inválido.");
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, content);
    return instructionFiles(projectPath);
}

/** Memória automática do projeto: ~/.claude/projects/<pasta>/memory/*.md. */
function memoryDir(projectPath) {
    return path.join(os.homedir(), ".claude", "projects", projectPath.replace(/[^a-zA-Z0-9]/g, "-"), "memory");
}

function memoryFiles(projectPath) {
    const dir = memoryDir(projectPath);
    try {
        return fs
            .readdirSync(dir)
            .filter((n) => n.endsWith(".md"))
            .map((name) => ({ name, content: fs.readFileSync(path.join(dir, name), "utf8") }));
    } catch {
        return [];
    }
}

function deleteMemory(projectPath, name) {
    if (!/^[\w.-]+\.md$/.test(name ?? "") || name === "MEMORY.md") throw new Error("Nome inválido.");
    fs.rmSync(path.join(memoryDir(projectPath), name), { force: true });
    return memoryFiles(projectPath);
}

/* ── Interno ──────────────────────────────────────────────────────── */

function patchState(entry, patch) {
    Object.assign(entry.state, patch);
    broadcast(entry, { type: "state", state: entry.state });
    return entry.state;
}

function remember(entry, msg) {
    entry.history.push(msg);
    if (entry.history.length > MAX_HISTORY) entry.history.splice(0, entry.history.length - MAX_HISTORY);
}

function broadcast(entry, payload) {
    const frame = JSON.stringify(payload);
    for (const ws of entry.clients) if (ws.readyState === ws.OPEN) ws.send(frame);
}

function textOf(content) {
    if (!Array.isArray(content)) return typeof content === "string" ? content : "";
    return content
        .filter((b) => b.type === "text")
        .map((b) => b.text)
        .join("\n");
}

/**
 * Conversa anterior (ao retomar): o SDK não reemite o histórico, então
 * lê o .jsonl. Segue a cadeia parentUuid a partir da última mensagem (ou
 * de `until`, no Rewind) — ramos abandonados ficam de fora, como no CLI.
 */
function readTranscript(projectPath, sessionId, until = null) {
    let raw;
    try {
        raw = fs.readFileSync(transcriptFile(projectPath, sessionId), "utf8");
    } catch {
        return [];
    }

    const byUuid = new Map();
    let last = null;
    for (const line of raw.split("\n")) {
        if (!line) continue;
        let e;
        try {
            e = JSON.parse(line);
        } catch {
            continue;
        }
        if (!e.uuid) continue;
        byUuid.set(e.uuid, e);
        if (e.type === "user" || e.type === "assistant") last = e;
    }
    if (until) last = byUuid.get(until) ?? last;

    const chain = [];
    const seen = new Set();
    for (let e = last; e && !seen.has(e.uuid); e = byUuid.get(e.parentUuid)) {
        seen.add(e.uuid);
        if ((e.type === "user" || e.type === "assistant") && !e.isMeta && !e.isCompactSummary) chain.push(e);
    }
    chain.reverse();

    return chain.slice(-HISTORY_FROM_TRANSCRIPT).map((e) => ({
        type: e.type,
        message: e.message,
        uuid: e.uuid,
        parent_tool_use_id: null,
        replay: true,
    }));
}
