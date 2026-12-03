/**
 * Detecta quando o `claude` de um projeto bate no limite de uso da conta
 * ("You've hit your 5-hour limit · resets 5:30pm (UTC)").
 *
 * O texto no terminal só dispara a checagem: a confirmação vem do
 * transcript, onde o Claude Code grava esse aviso como entrada própria
 * (`isApiErrorMessage: true`, `error: "rate_limit"`). Só vale entrada
 * mais nova que o processo atual — ao dar --resume o terminal reimprime
 * a conversa, inclusive avisos de limite antigos.
 */
import fs from "node:fs";
import os from "node:os";
import path from "node:path";

const HINT = /hit your[^\n]{0,40}limit|usage limit reached/i;
const ANSI = /\x1b\[[0-9;?]*[A-Za-z]|\x1b\][^\x07]*\x07/g;

export function looksLikeLimit(text) {
    return HINT.test(text.replace(ANSI, ""));
}

/**
 * Último aviso de limite gravado depois de `since` (ms) no transcript
 * mais recente do projeto, ou null.
 *
 * @returns {{ uuid: string, message: string } | null}
 */
export function confirmLimit(projectPath, since) {
    const dir = path.join(os.homedir(), ".claude", "projects", projectPath.replace(/[^a-zA-Z0-9]/g, "-"));

    let newest = null;
    try {
        for (const name of fs.readdirSync(dir)) {
            if (!name.endsWith(".jsonl")) continue;
            const file = path.join(dir, name);
            const mtime = fs.statSync(file).mtimeMs;
            if (!newest || mtime > newest.mtime) newest = { file, mtime };
        }
    } catch {
        return null;
    }
    if (!newest || newest.mtime < since) return null;

    // Só o fim do arquivo: transcripts crescem pra vários MB.
    const fd = fs.openSync(newest.file, "r");
    const size = fs.fstatSync(fd).size;
    const length = Math.min(size, 256 * 1024);
    const buffer = Buffer.alloc(length);
    fs.readSync(fd, buffer, 0, length, size - length);
    fs.closeSync(fd);

    const lines = buffer.toString("utf8").split("\n").reverse();
    for (const line of lines) {
        let entry;
        try {
            entry = JSON.parse(line);
        } catch {
            continue;
        }
        if (!entry.isApiErrorMessage || entry.error !== "rate_limit") continue;
        if (Date.parse(entry.timestamp) < since) return null;

        const content = entry.message?.content;
        const message = typeof content === "string" ? content : (content ?? []).map((c) => c?.text ?? "").join(" ");
        return { uuid: entry.uuid, message: message.trim() };
    }

    return null;
}
