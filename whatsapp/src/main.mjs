// Canal WhatsApp do assistente do Cockpit. Ver app/Domain/Assistant/README.md,
// seção "Canal WhatsApp".
import fs from "node:fs";
import { homedir } from "node:os";
import path from "node:path";
import pino from "pino";
import QRCode from "qrcode";
import { createBridge } from "./bridge.mjs";
import { createContacts } from "./contacts.mjs";
import { createServer } from "./server.mjs";
import { createShutdown } from "./shutdown.mjs";
import { sessionFactory } from "./session.mjs";

const dataDir = process.env.COCKPIT_WHATSAPP_DIR ?? path.join(homedir(), ".cockpit", "whatsapp");
const authDir = path.join(dataDir, "auth");
const stateFile = path.join(dataDir, "state.json");
const contactsFile = path.join(dataDir, "contacts.json");
const cockpitUrl = (process.env.COCKPIT_URL ?? "http://app").replace(/\/$/, "");
const prefix = process.env.COCKPIT_WHATSAPP_PREFIX || "*Cockpit:*";
const port = Number(process.env.PORT ?? 8093);

/** O mesmo segredo do agent-runner (agent-runner/src/token.mjs). */
function loadToken() {
    if (process.env.COCKPIT_HOOK_TOKEN) return process.env.COCKPIT_HOOK_TOKEN.trim();
    const file = process.env.COCKPIT_HOOK_TOKEN_FILE ?? path.join(homedir(), ".cockpit", "hook_token");
    return fs.readFileSync(file, "utf8").trim();
}

const token = loadToken();
fs.mkdirSync(dataDir, { recursive: true, mode: 0o700 });

const store = {
    load() {
        try {
            return JSON.parse(fs.readFileSync(stateFile, "utf8"));
        } catch {
            return {};
        }
    },
    save(data) {
        fs.writeFileSync(stateFile, JSON.stringify(data));
    },
};

async function forward(text) {
    const res = await fetch(`${cockpitUrl}/api/assistant/inbound`, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ text }),
        signal: AbortSignal.timeout(30_000),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
}

/** Nota de voz → Laravel, que transcreve (Claude, via agent-runner) e entrega ao assistente. */
async function deliverAudio(ogg) {
    const res = await fetch(`${cockpitUrl}/api/assistant/inbound-audio`, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "audio/ogg", Accept: "application/json" },
        body: ogg,
        signal: AbortSignal.timeout(240_000),
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(json.message ?? `HTTP ${res.status}`);
    return json.text;
}

/** Contatos sincronizados pelo WhatsApp, guardados entre restarts. */
const contacts = createContacts({
    load() {
        try {
            return JSON.parse(fs.readFileSync(contactsFile, "utf8"));
        } catch {
            return [];
        }
    },
    save(list) {
        const tmp = `${contactsFile}.${process.pid}`;
        fs.writeFileSync(tmp, JSON.stringify(list));
        fs.renameSync(tmp, contactsFile);
    },
});

const bridge = createBridge({
    openSession: sessionFactory({ authDir, logger: pino({ level: process.env.LOG_LEVEL ?? "warn" }) }),
    store,
    forward,
    deliverAudio,
    contacts,
    prefix,
});

// Login salvo: volta sozinho. Sem login, o QR só sai quando pedirem no Cockpit.
if (fs.existsSync(path.join(authDir, "creds.json"))) bridge.connect();

const server = createServer({ bridge, token, qrToDataUrl: (qr) => QRCode.toDataURL(qr, { margin: 1, width: 264 }) }).listen(port, "0.0.0.0", () =>
    console.log(`cockpit-whatsapp ouvindo na ${port}`),
);

// SIGTERM do Docker (a cada recriação do container): fecha com calma.
const shutdown = createShutdown({
    steps: [
        ["http", () => new Promise((resolve) => server.close(() => resolve()))],
        ["sessão", () => bridge.close()],
    ],
    exit: (code) => {
        console.log("cockpit-whatsapp desligado, sessão gravada");
        process.exit(code);
    },
});
process.on("SIGTERM", shutdown);
process.on("SIGINT", shutdown);
