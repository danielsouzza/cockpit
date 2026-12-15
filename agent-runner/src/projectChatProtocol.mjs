import { EventEmitter } from "node:events";
import { buildTimeline } from "./claudeTimeline.mjs";

export const VERSION = 1;
export const openCodeModes = ["build", "plan", "auto"];

export function sendFrame(ws, agent, session, frame) {
    if (ws.readyState === ws.OPEN) ws.send(JSON.stringify({ version: VERSION, agent, session, ...frame }));
}

// Adapt the existing driver without changing the wire protocol of its legacy endpoint.
export function adaptSocket(ws, agent, adapt) {
    const clients = new EventEmitter();
    Object.defineProperties(clients, {
        OPEN: { get: () => ws.OPEN },
        readyState: { get: () => ws.readyState },
    });
    clients.projectChatVersion = VERSION;
    clients.close = () => ws.close();
    clients.send = (data) => {
        for (const frame of adapt(JSON.parse(data))) sendFrame(ws, agent, frame.session, frame);
    };
    ws.on("message", (raw) => clients.emit("message", raw));
    ws.once("close", () => clients.emit("close"));
    return clients;
}

export function validateAttachments(attachments, allowed) {
    if (!Array.isArray(attachments)) throw new Error("Lista de anexos inválida.");
    let size = 0;
    for (const { kind, mime, data } of attachments.filter(Boolean)) {
        if (!allowed.includes(kind) || typeof data !== "string") throw new Error("Anexo incompatível com o agente ou modelo.");
        if (kind !== "text" && (!data.length || data.length % 4 || !/^[A-Za-z0-9+/]+={0,2}$/.test(data))) {
            throw new Error("O conteúdo do anexo é inválido.");
        }
        if (kind === "image" && !/^image\/(png|jpeg|gif|webp)$/i.test(mime)) throw new Error("Formato de imagem incompatível.");
        size += Buffer.byteLength(data, kind === "text" ? "utf8" : "base64");
    }
    if (attachments.some((item) => !item)) throw new Error("Anexo inválido.");
    if (size > 15 * 1024 * 1024) throw new Error("Os anexos ultrapassam o limite de 15 MB por mensagem.");
}

export function claudeFrames(frame, session, chat) {
    const capabilities = {
        attachments: ["text", "image", "pdf"], modes: ["default", "acceptEdits", "plan", "auto"],
        effort: true, claude: true, livePrompt: true,
    };
    if (frame.state) frame.state = { ...frame.state, capabilities };
    if (frame.type === "hello") {
        const { history, ...snapshot } = frame;
        return [{ ...snapshot, session, items: buildTimeline(history) }];
    }
    if (frame.type !== "sdk") return [{ ...frame, session }];
    const { msg } = frame;
    if (msg.type === "stream_event") {
        const event = msg.event;
        const id = chat?.streamId;
        const text = event.delta?.text ?? event.delta?.thinking;
        return id && event.type === "content_block_delta" && text
            ? [{ type: "draft_delta", session, id, index: event.index, text,
                blockType: event.delta?.type === "thinking_delta" ? "thinking" : "text" }]
            : [];
    }
    if (!["user", "assistant", "result", "system"].includes(msg.type)) return [];
    const frames = [{ type: "history", session, items: buildTimeline(chat?.history ?? [msg]), clearDraft: msg.type === "result" }];
    if (msg.error === "rate_limit") {
        const message = msg.message?.content?.find(({ type }) => type === "text")?.text ?? "Limite de uso atingido.";
        frames.push({ type: "error", session, code: "quota", message });
    }
    return frames;
}

export function openCodeAdapter() {
    let models = [];
    let commands = [];
    let session;
    return (frame) => {
        if (frame.type === "models") {
            models = frame.models.map(({ providerID, modelID, name, supportsImage, supportsPdf, priceLabel }) => ({
                value: `${providerID}/${modelID}`, displayName: name, providerID, modelID,
                description: priceLabel,
                attachments: ["text", ...(supportsImage ? ["image"] : []), ...(supportsPdf ? ["pdf"] : [])],
            }));
            return [];
        }
        if (frame.type === "commands") {
            commands = frame.commands;
            return [];
        }
        if (frame.type === "accepted") return [{ ...frame, session, busy: true }];
        if (frame.type !== "snapshot") return [{ ...frame, session }];
        session = frame.session;
        const items = frame.messages.map(({ info, parts }) => {
            if (info.role === "user") return {
                kind: "user", key: info.id,
                text: parts.filter((part) => part.type === "text" && !part.synthetic).map((part) => part.text).join("\n"),
                files: parts.filter((part) => part.type === "file").map((part) => part.filename ?? "Anexo"),
            };
            const blocks = parts.flatMap((part) => {
                if (part.type === "text") return [{ type: "text", text: part.text }];
                if (part.type === "reasoning") return [{ type: "thinking", thinking: part.text }];
                if (part.type !== "tool") return [];
                const { status, input, output, error } = part.state;
                const result = ["completed", "error"].includes(status)
                    ? { is_error: status === "error", content: output ?? error ?? "" } : null;
                return [{ type: "tool", tool: { name: part.tool, input, result } }];
            });
            return { kind: "assistant", key: info.id, id: info.id, blocks };
        });
        const pending = [
            ...frame.permissions.map((request) => ({
                id: request.id, toolName: request.permission, input: { patterns: request.patterns }, simple: true,
            })),
            ...frame.questions.map(({ id, questions }) => ({ id, questions })),
        ];
        return [{
            type: "hello", session: frame.session, items, pending,
            state: { ready: true, busy: frame.busy, retry: frame.retry, models, commands,
                capabilities: { modes: frame.assistant ? [] : openCodeModes, attachments: ["text", "image", "pdf"] } },
        }];
    };
}
