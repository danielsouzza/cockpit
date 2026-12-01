/**
 * Ponte entre o Claude de um projeto e o preview aberto no navegador.
 *
 * A aba do Cockpit com o projeto aberto conecta em /ws/preview?path=…
 * (PreviewPanel). As tools preview_* do MCP `cockpit` (mesmo container)
 * chamam POST /preview/command; isto repassa pro navegador, que manda
 * pro iframe (public/preview-agent.js) e devolve o resultado.
 *
 * Várias abas do mesmo projeto: vale a que conectou/foi usada por último.
 */
import crypto from "node:crypto";

const clients = new Map(); // path → [{ ws, at }]
const pending = new Map(); // id → { resolve, timer }

export function attachPreview(path, ws) {
    const list = clients.get(path) ?? [];
    const entry = { ws, at: Date.now() };
    list.push(entry);
    clients.set(path, list);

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

export function previewConnected(path) {
    return (clients.get(path) ?? []).length > 0;
}

/**
 * Manda um comando pro preview e espera a resposta. Sem aba aberta, erro
 * explicando o que fazer (o Claude repassa pro usuário).
 */
export function sendPreviewCommand(path, command, timeoutMs = 30_000) {
    const list = (clients.get(path) ?? []).filter((e) => e.ws.readyState === 1);
    if (!list.length) {
        return Promise.resolve({
            ok: false,
            error: "O preview deste projeto não está aberto. Peça ao usuário para abrir o projeto no Cockpit (aba com o preview visível).",
        });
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
