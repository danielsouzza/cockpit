/**
 * Interface de cada sessão: "chat" (stream-json, chatRegistry — a do
 * Cockpit) ou "terminal" (TUI no node-pty). Chat é o padrão; "terminal"
 * só por escolha explícita (PUT /ui/default ou POST /sessions/:id/ui) —
 * a UI não oferece mais. Terminais de login não passam por aqui.
 */
import fs from "node:fs";
import os from "node:os";
import path from "node:path";

const FILE = path.join(os.homedir(), ".cockpit", "session-ui.json");
const MODES = ["terminal", "chat"];

function read() {
    try {
        const data = JSON.parse(fs.readFileSync(FILE, "utf8"));
        return typeof data === "object" && data ? data : {};
    } catch {
        return {};
    }
}

function write(data) {
    fs.mkdirSync(path.dirname(FILE), { recursive: true });
    const tmp = `${FILE}.${process.pid}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify(data, null, 2));
    fs.renameSync(tmp, FILE);
}

export function sessionUi(agentSessionId) {
    const data = read();
    const mode = data.sessions?.[String(agentSessionId)] ?? data.default;
    return MODES.includes(mode) ? mode : "chat";
}

export function setSessionUi(agentSessionId, mode) {
    if (!MODES.includes(mode)) throw new Error(`Interface inválida: ${mode}`);
    const data = read();
    data.sessions ??= {};
    data.sessions[String(agentSessionId)] = mode;
    write(data);
}

export function defaultUi() {
    const mode = read().default;
    return MODES.includes(mode) ? mode : "chat";
}

export function setDefaultUi(mode) {
    if (!MODES.includes(mode)) throw new Error(`Interface inválida: ${mode}`);
    const data = read();
    data.default = mode;
    write(data);
}
