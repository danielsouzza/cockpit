import { spawn } from "node:child_process";
import { randomBytes, randomUUID } from "node:crypto";
import { readFile } from "node:fs/promises";
import { homedir } from "node:os";
import path from "node:path";
import { createInterface } from "node:readline";
import { createOpenCodeClient } from "./opencodeClient.mjs";

import { assistantDirectory, projectDirectory, projectRoot } from "./projectDirectory.mjs";
import { validateAttachments } from "./projectChatProtocol.mjs";

let server;
const sessionLoads = new Map();
const promptSubmissions = new Set();
const storage = path.join(homedir(), ".cockpit", "opencode");

export function openCodeAttachmentParts(attachments, model) {
    const parts = [];
    let size = 0;
    for (const attachment of attachments) {
        const { kind, mime, data, name } = attachment ?? {};
        if (typeof data !== "string" || !["text", "pdf", "image"].includes(kind)) {
            throw new Error("Anexo inválido.");
        }
        size += Buffer.byteLength(data, kind === "text" ? "utf8" : "base64");
        if (size > 15 * 1024 * 1024) throw new Error("Os anexos ultrapassam o limite de 15 MB por mensagem.");
        if (kind !== "text" && !model[kind === "image" ? "supportsImage" : "supportsPdf"]) {
            throw new Error(`O modelo selecionado não aceita ${kind === "image" ? "imagens" : "PDFs"}. Escolha outro modelo para enviar o anexo.`);
        }
        if (kind !== "text" && (!/^[A-Za-z0-9+/]+={0,2}$/.test(data) || data.length % 4 !== 0)) {
            throw new Error("O conteúdo do anexo é inválido.");
        }
        if (kind === "image" && (typeof mime !== "string" || !/^image\/[a-z0-9.+-]+$/i.test(mime))) {
            throw new Error("O formato da imagem é inválido.");
        }
        const contentType = kind === "text" ? "text/plain" : kind === "pdf" ? "application/pdf" : mime;
        const filename = typeof name === "string" && name ? name : kind === "image" ? "Imagem" : "Anexo";
        const encoded = kind === "text" ? Buffer.from(data).toString("base64") : data;
        parts.push({ type: "file", mime: contentType, filename, url: `data:${contentType};base64,${encoded}` });
    }
    return parts;
}

function isBusy(status) {
    return status?.type === "busy" || status?.type === "retry";
}

function startServer(directory) {
    const password = randomUUID();
    const child = spawn("opencode", ["serve", "--hostname", "127.0.0.1"], {
        cwd: directory,
        env: {
            ...process.env,
            OPENCODE_SERVER_PASSWORD: password,
            OPENCODE_DISABLE_AUTOUPDATE: "1",
            XDG_DATA_HOME: path.join(storage, "data"),
            XDG_CONFIG_HOME: path.join(storage, "config"),
            XDG_STATE_HOME: path.join(storage, "state"),
            XDG_CACHE_HOME: path.join(storage, "cache"),
        },
        stdio: ["ignore", "pipe", "inherit"],
    });

    server = new Promise((resolve, reject) => {
        const timer = setTimeout(() => {
            reject(new Error("O servidor do OpenCode demorou para iniciar."));
            child.kill();
        }, 15_000);
        child.once("error", (error) => {
            clearTimeout(timer);
            reject(error);
        });
        child.once("exit", () => {
            reject(new Error("O servidor do OpenCode encerrou."));
            server = null;
        });
        const lines = createInterface({ input: child.stdout });
        lines.on("line", (line) => {
            const url = line.match(/listening on (http:\/\/127\.0\.0\.1:\d+)/)?.[1];
            if (url) {
                clearTimeout(timer);
                resolve({ url, password });
            }
        });
        child.once("exit", () => clearTimeout(timer));
    }).then((connection) => connection, (error) => {
        server = null;
        throw error;
    });
    return server;
}

export async function openCodeKeyStatus() {
    try {
        const auth = JSON.parse(await readFile(path.join(storage, "data", "opencode", "auth.json"), "utf8"));
        return { configured: auth.opencode?.type === "api" && Boolean(auth.opencode.key) };
    } catch (error) {
        if (error.code === "ENOENT") return { configured: false };
        throw error;
    }
}

export async function updateOpenCodeKey(key) {
    const directory = await projectRoot();
    const client = createOpenCodeClient({ ...await (server ?? startServer(directory)), directory });
    if (key === null) {
        await client.removeProviderKey("opencode");
    } else {
        await client.setProviderKey("opencode", key);
    }
    await client.reloadProviders();
    return openCodeKeyStatus();
}

async function getProjectSession(client, directory) {
    if (!sessionLoads.has(directory)) {
        const loading = (async () => {
            const sessions = await client.sessions();
            return sessions.find((session) => session.directory === directory && session.title === "Cockpit")
                ?? client.createSession({ title: "Cockpit", permission: [
                    { permission: "bash", pattern: "*", action: "ask" },
                    { permission: "edit", pattern: "*", action: "ask" },
                ] });
        })().finally(() => sessionLoads.delete(directory));
        sessionLoads.set(directory, loading);
    }
    return sessionLoads.get(directory);
}

async function projectChat(projectPath, allowAssistant = false) {
    const root = await projectRoot();
    const assistant = allowAssistant && await assistantDirectory(projectPath);
    const directory = assistant || await projectDirectory(projectPath);
    const client = createOpenCodeClient({ ...await (server ?? startServer(root)), directory });
    const { id } = await getProjectSession(client, directory);
    return { client, id, assistant: Boolean(assistant) };
}

async function requireOpenCodeKey() {
    if (!(await openCodeKeyStatus()).configured) {
        throw Object.assign(new Error("Ative o OpenCode com uma chave de API em Configurações."), { status: 409 });
    }
}

export async function setTurnPermissions(client, id, mode, agent) {
    const [session, agents] = await Promise.all([client.getSession(id), client.agents()]);
    const agentRules = agents.find(({ name }) => name === agent)?.permission ?? [];
    const action = mode === "auto" ? "allow" : "ask";
    const rules = [
        { permission: "bash", pattern: "*", action },
        { permission: "edit", pattern: "*", action: mode === "plan" ? "deny" : action },
    ];
    // Session overrides are evaluated last. Keep the agent's explicit
    // denials in force when a Cockpit mode changes the wildcard defaults.
    const updates = rules.flatMap((rule) => {
        const denials = agentRules.filter((entry) =>
            entry.action === "deny" && (entry.permission === "*" || entry.permission === rule.permission),
        );
        const desired = denials.some((entry) => entry.pattern === "*") ? "deny" : rule.action;
        const current = session.permission?.findLast((entry) =>
            entry.permission === rule.permission && entry.pattern === "*",
        );
        if (current?.action === desired) return [];
        return [
            { ...rule, action: desired },
            ...denials.filter((entry) => entry.pattern !== "*").map((entry) => ({ ...entry, permission: rule.permission })),
        ];
    });
    if (updates.length) await client.updateSessionPermissions(id, updates);
}

export async function delegateToOpenCode(projectPath, text, plan) {
    await requireOpenCodeKey();
    const { client, id } = await projectChat(projectPath);
    if (promptSubmissions.has(id)) {
        throw Object.assign(new Error("O OpenCode já está processando uma mensagem neste projeto."), { status: 409 });
    }
    promptSubmissions.add(id);
    try {
        if (isBusy((await client.status())[id])) {
            throw Object.assign(new Error("O OpenCode já está processando uma mensagem neste projeto."), { status: 409 });
        }
        const catalog = await client.providers();
        const provider = catalog.all.find(({ id }) => id === "opencode");
        const models = Object.values(provider?.models ?? {}).filter((model) => model.cost?.input === 0 && model.cost?.output === 0);
        const model = models.find(({ id }) => id === "big-pickle") ?? models[0];
        if (!model) {
            throw Object.assign(new Error("O OpenCode está sem um modelo gratuito disponível."), { status: 409 });
        }
        await setTurnPermissions(client, id, plan ? "plan" : "build", plan ? "plan" : "build");
        // Match OpenCode's sortable message ID layout so replies remain in order.
        const timestamp = (BigInt(Date.now()) * 4096n).toString(16).padStart(12, "0");
        const messageID = `msg_${timestamp}${randomBytes(7).toString("hex")}`;
        await client.prompt(id, {
            messageID,
            agent: plan ? "plan" : "build",
            model: { providerID: provider.id, modelID: model.id },
            parts: [{ type: "text", text }],
        });
        return { message_id: messageID };
    } finally {
        promptSubmissions.delete(id);
    }
}

export async function openCodeDelegationResult(projectPath, messageID) {
    const { client, id } = await projectChat(projectPath);
    const status = (await client.status())[id];
    if (status?.type === "retry") return { status: "retry", message: status.message };
    if (isBusy(status) || promptSubmissions.has(id)) return { status: "pending" };
    const messages = await client.messages(id);
    const response = messages.findLast(({ info }) => info.role === "assistant" && info.parentID === messageID);
    if (!response?.info.time?.completed) return { status: "pending" };
    if (response.info.error) {
        return { status: "failed", message: response.info.error.data?.message ?? "O OpenCode encerrou com erro." };
    }
    const reply = response.parts.filter(({ type }) => type === "text").map(({ text }) => text).join("\n\n").trim();
    return reply ? { status: "done", reply } : { status: "failed", message: "O OpenCode encerrou sem uma resposta em texto." };
}

async function chatModels(client) {
    const catalog = await client.providers();
    return catalog.all.flatMap((provider) => Object.values(provider.models)
        .filter((model) => catalog.connected.includes(provider.id) || (["opencode", "opencode-go"].includes(provider.id) && model.cost?.input === 0 && model.cost?.output === 0))
        .map((model) => ({
            providerID: provider.id,
            modelID: model.id,
            name: `${provider.name} · ${model.name}`,
            supportsImage: model.capabilities?.input?.image === true,
            supportsPdf: model.capabilities?.input?.pdf === true,
            priceLabel: model.cost?.input === 0 && model.cost?.output === 0
                ? "Gratuito"
                : model.cost?.input > 0 || model.cost?.output > 0 ? "Pago" : undefined,
        })));
}

export async function openCodeModelOptions() {
    await requireOpenCodeKey();
    const directory = await projectRoot();
    const client = createOpenCodeClient({ ...await (server ?? startServer(directory)), directory });
    return (await chatModels(client)).map(({ providerID, modelID, name }) => ({ value: `${providerID}/${modelID}`, label: name }));
}

export async function attachOpenCodeChat(ws, projectPath) {
    const controller = new AbortController();
    ws.once("close", () => controller.abort());
    const send = (message) => {
        if (ws.readyState === ws.OPEN) ws.send(JSON.stringify(message));
    };
    const report = (error) => send({ type: "error", message: error.message });

    try {
        await requireOpenCodeKey();
        const { client, id, assistant } = await projectChat(projectPath, true);
        let pendingPermissions = [];
        let pendingQuestions = [];
        let busy = false;
        let sending = false;
        let refreshTimer;

        async function refresh() {
            const [messages, statuses, permissions, questions] = await Promise.all([
                client.messages(id), client.status(), client.permissions(), client.questions(),
            ]);
            pendingPermissions = permissions.filter((request) => request.sessionID === id);
            pendingQuestions = questions.filter((request) => request.sessionID === id);
            const status = statuses[id];
            busy = isBusy(status);
            const retry = status?.type === "retry" ? { message: status.message, next: status.next } : null;
            const history = messages.map(({ info, parts }) => ({
                info,
                parts: parts.map((part) => part.type === "file" ? { id: part.id, type: part.type, filename: part.filename } : part),
            }));
            send({ type: "snapshot", session: id, assistant, messages: history, busy: busy || sending, retry, permissions: pendingPermissions, questions: pendingQuestions });
        }

        function scheduleRefresh() {
            if (refreshTimer || controller.signal.aborted) return;
            refreshTimer = setTimeout(async () => {
                try {
                    await refresh();
                } catch (error) {
                    report(error);
                } finally {
                    refreshTimer = null;
                    if (busy) scheduleRefresh();
                }
            }, 250);
        }

        const [models, commands] = await Promise.all([chatModels(client), assistant ? [] : client.commands()]);
        const commandsByName = new Map(commands.map((command) => [command.name, command]));
        if (controller.signal.aborted) return;
        send({ type: "models", models });
        send({ type: "commands", commands: commands.map(({ name, description, model }) => ({ name, description, model })) });
        ws.on("message", async (raw) => {
            try {
                const message = JSON.parse(raw);
                const attachments = Array.isArray(message.attachments) ? message.attachments : [];
                if (message.type === "prompt" && typeof message.text === "string" && (message.text.trim() || attachments.length)) {
                    await requireOpenCodeKey();
                    if (busy || promptSubmissions.has(id)) throw new Error("O OpenCode já está processando uma mensagem.");
                    const model = models.find((item) => item.providerID === message.model?.providerID && item.modelID === message.model?.modelID);
                    if (!model) throw new Error("Escolha um modelo disponível no OpenCode.");
                    if (ws.projectChatVersion) {
                        validateAttachments(message.attachments ?? [], [
                            "text", ...(model.supportsImage ? ["image"] : []), ...(model.supportsPdf ? ["pdf"] : []),
                        ]);
                    }
                    const files = openCodeAttachmentParts(attachments, model);
                    promptSubmissions.add(id);
                    sending = true;
                    try {
                        if (isBusy((await client.status())[id])) throw new Error("O OpenCode já está processando uma mensagem.");
                        const [, commandName, args = ""] = message.text.trim().match(/^\/(\S+)(?:\s+([\s\S]*))?$/) ?? [];
                        const command = commandsByName.get(commandName);
                        const agent = message.agent === "plan" ? "plan" : "build";
                        const effectiveAgent = command?.agent ?? agent;
                        const mode = agent === "plan" || effectiveAgent === "plan" ? "plan" : message.agent === "auto" ? "auto" : "build";
                        if (assistant) {
                            await client.updateSessionPermissions(id, [
                                { permission: "*", pattern: "*", action: "deny" },
                                { permission: "projects_*", pattern: "*", action: "allow" },
                            ]);
                        } else await setTurnPermissions(client, id, mode, effectiveAgent);
                        if (command) {
                            scheduleRefresh();
                            await client.runCommand(id, {
                                command: command.name,
                                arguments: args,
                                agent,
                                model: `${model.providerID}/${model.modelID}`,
                                parts: files,
                            });
                        } else {
                            await client.prompt(id, {
                                agent,
                                model: { providerID: model.providerID, modelID: model.modelID },
                                parts: message.text.trim() ? [{ type: "text", text: message.text }, ...files] : files,
                            });
                            busy = true;
                        }
                        send({ type: "accepted" });
                    } finally {
                        promptSubmissions.delete(id);
                        sending = false;
                        scheduleRefresh();
                    }
                } else if (message.type === "interrupt") {
                    await client.abort(id);
                    scheduleRefresh();
                } else if (message.type === "permission_answer" && pendingPermissions.some((item) => item.id === message.id)) {
                    if (["once", "reject"].includes(message.reply)) await client.replyToPermission(message.id, message.reply);
                } else if (message.type === "question_answer" && pendingQuestions.some((item) => item.id === message.id)) {
                    await client.replyToQuestion(message.id, message.answers);
                }
            } catch (error) {
                report(error);
            }
        });
        await refresh();

        for await (const event of client.events(controller.signal)) {
            if (event.type === "session.error" && event.properties?.sessionID === id) {
                report(new Error(event.properties.error?.data?.message ?? "O OpenCode encerrou o turno com erro."));
            }
            if (event.properties?.sessionID === id || event.properties?.info?.sessionID === id || event.properties?.part?.sessionID === id) scheduleRefresh();
        }
        if (!controller.signal.aborted) throw new Error("A conexão de eventos do OpenCode foi encerrada.");
    } catch (error) {
        if (!controller.signal.aborted) {
            report(error);
            ws.close();
        }
    }
}
