// HTTP do bridge, só pro Cockpit (Laravel), com o mesmo hook_token do
// resto do sistema. Porta publicada só no 127.0.0.1 (docker-compose.yaml).
import { timingSafeEqual } from "node:crypto";
import http from "node:http";

const MAX_BODY = 64 * 1024;

function authorized(req, token) {
    const given = Buffer.from(String(req.headers.authorization ?? ""));
    const expected = Buffer.from(`Bearer ${token}`);
    return given.length === expected.length && timingSafeEqual(given, expected);
}

async function readJson(req) {
    let raw = "";
    for await (const chunk of req) {
        raw += chunk;
        if (raw.length > MAX_BODY) throw new Error("grande demais");
    }
    return raw === "" ? {} : JSON.parse(raw);
}

function send(res, status, body) {
    res.writeHead(status, { "Content-Type": "application/json" });
    res.end(JSON.stringify(body));
}

/**
 * @param {{bridge: object, token: string, qrToDataUrl: (qr: string) => Promise<string>}} deps
 */
export function createServer({ bridge, token, qrToDataUrl }) {
    const routes = {
        "GET /contacts": async (body, url) => ({ contacts: bridge.contacts(url.searchParams.get("q") ?? "") }),
        "POST /send": async (body) => {
            if (typeof body.to !== "string" || body.to.trim() === "") return [422, { message: "Diga pra quem (to)." }];
            if (typeof body.text !== "string" || body.text.trim() === "") return [422, { message: "Texto vazio." }];
            return bridge.sendTo(body.to.trim(), body.text);
        },
        "GET /status": async () => {
            const status = bridge.status();
            return { ...status, qr: status.qr ? await qrToDataUrl(status.qr) : null };
        },
        "POST /connect": async () => (await bridge.connect(), { ok: true }),
        "POST /logout": async () => (await bridge.logout(), { ok: true }),
        "POST /conversation": async (body) => {
            if (typeof body.active !== "boolean") return [422, { message: "active deve ser true ou false." }];
            await bridge.setActive(body.active);
            return { ok: true };
        },
        "POST /notices": async (body) => {
            if (typeof body.on !== "boolean") return [422, { message: "on deve ser true ou false." }];
            await bridge.setNotices(body.on);
            return { ok: true };
        },
        "POST /reply": async (body) => {
            const text = typeof body.text === "string" ? body.text.trim() : "";
            if (text === "") return [422, { message: "Texto vazio." }];
            const kind = body.kind ?? "reply";
            if (!["reply", "notice"].includes(kind)) return [422, { message: "kind deve ser reply ou notice." }];
            return bridge.reply(text, kind);
        },
    };

    return http.createServer(async (req, res) => {
        if (!authorized(req, token)) return send(res, 401, { message: "Unauthorized" });

        const url = new URL(req.url, "http://x");
        const route = routes[`${req.method} ${url.pathname}`];
        if (!route) return send(res, 404, { message: "Not found" });

        let body;
        try {
            body = req.method === "POST" ? await readJson(req) : {};
        } catch {
            return send(res, 422, { message: "JSON inválido." });
        }

        try {
            const result = await route(body ?? {}, url);
            return Array.isArray(result) ? send(res, ...result) : send(res, 200, result);
        } catch (e) {
            return send(res, 500, { message: e.message });
        }
    });
}
