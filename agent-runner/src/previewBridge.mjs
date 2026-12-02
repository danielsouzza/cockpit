/**
 * Ponte entre o Claude de um projeto e o preview aberto no navegador.
 *
 * A aba do Cockpit com o projeto aberto conecta em /ws/preview?path=…
 * (PreviewPanel). As tools preview_* do MCP `cockpit` (mesmo container)
 * chamam POST /preview/command; isto repassa pro navegador, que manda
 * pro iframe (public/preview-agent.js) e devolve o resultado.
 *
 * Várias abas do mesmo projeto: vale a que conectou/foi usada por último.
 *
 * Preview fechado (usuário em outra tela): toda página do Cockpit também
 * conecta em /ws/cockpit; a usada por último recebe `open-preview` e abre
 * o projeto com o preview visível — o comando espera ele conectar.
 */
import crypto from "node:crypto";

const clients = new Map(); // path → [{ ws, at }]
const pending = new Map(); // id → { resolve, timer }
const pages = []; // [{ ws, at }] — páginas do Cockpit abertas (/ws/cockpit)
const previewWaiters = new Map(); // path → [resolve]

export function attachPreview(path, ws) {
    const list = clients.get(path) ?? [];
    const entry = { ws, at: Date.now() };
    list.push(entry);
    clients.set(path, list);
    (previewWaiters.get(path) ?? []).splice(0).forEach((resolve) => resolve(true));

    ws.on("message", (raw) => {
        let msg;
        try {
            msg = JSON.parse(raw);
        } catch {
            return;
        }
        if (msg.type === "active") entry.at = Date.now();
        if (msg.type === "result" && pending.has(msg.id)) {
            const { resolve, timer } = pending.get(msg.id);
            clearTimeout(timer);
            pending.delete(msg.id);
            resolve(msg);
        }
    });

    ws.on("close", () => {
        const rest = (clients.get(path) ?? []).filter((e) => e !== entry);
        if (rest.length) clients.set(path, rest);
        else clients.delete(path);
    });
}

/** Qualquer página do Cockpit (layout): pode ser mandada abrir um projeto. */
export function attachPage(ws) {
    const entry = { ws, at: Date.now() };
    pages.push(entry);
    ws.on("message", (raw) => {
        try {
            if (JSON.parse(raw).type === "active") entry.at = Date.now();
        } catch {
            // ignora
        }
    });
    ws.on("close", () => pages.splice(pages.indexOf(entry), 1));
}

/**
 * Sem preview conectado: pede pra página do Cockpit usada por último abrir
 * o projeto (com o preview visível) e espera o preview conectar.
 */
async function openPreview(path, timeoutMs) {
    const open = pages.filter((e) => e.ws.readyState === 1);
    if (!open.length) return false;
    const page = open.reduce((a, b) => (b.at > a.at ? b : a));
    const connected = new Promise((resolve) => {
        const list = previewWaiters.get(path) ?? [];
        list.push(resolve);
        previewWaiters.set(path, list);
    });
    page.ws.send(JSON.stringify({ type: "open-preview", path }));
    const ok = await Promise.race([connected, new Promise((resolve) => setTimeout(() => resolve(false), timeoutMs))]);
    if (!ok) previewWaiters.delete(path);
    return ok;
}

export function previewConnected(path) {
    return (clients.get(path) ?? []).length > 0;
}

/**
 * Manda um comando pro preview e espera a resposta. Sem aba aberta, erro
 * explicando o que fazer (o Claude repassa pro usuário).
 */
export async function sendPreviewCommand(path, command, timeoutMs = 30_000) {
    let list = (clients.get(path) ?? []).filter((e) => e.ws.readyState === 1);
    if (!list.length && (await openPreview(path, 20_000))) {
        list = (clients.get(path) ?? []).filter((e) => e.ws.readyState === 1);
    }
    if (!list.length) {
        return {
            ok: false,
            error: pages.length
                ? "Pedi pro Cockpit abrir o preview deste projeto, mas ele não conectou em 20s. Peça ao usuário para abrir o projeto no Cockpit."
                : "O Cockpit não está aberto no navegador. Peça ao usuário para abrir o projeto no Cockpit (com o preview visível).",
        };
    }

    const target = list.reduce((a, b) => (b.at > a.at ? b : a));
    const id = crypto.randomUUID();

    return new Promise((resolve) => {
        const timer = setTimeout(() => {
            pending.delete(id);
            resolve({ ok: false, error: `O preview não respondeu em ${Math.round(timeoutMs / 1000)}s (página carregando ou travada?).` });
        }, timeoutMs);
        pending.set(id, { resolve, timer });
        target.ws.send(JSON.stringify({ type: "command", id, ...command }));
    });
}
