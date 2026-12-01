import fs from "node:fs";
import os from "node:os";
import path from "node:path";

/**
 * Instruções globais dos agentes: o ~/.claude/CLAUDE.md (o mesmo do
 * Claude do host — ~/.claude é montado aqui) e as skills de
 * ~/.claude/skills. Contas extras do Claude apontam pra esses mesmos
 * arquivos por symlink (accounts.mjs), então vale pra todas.
 *
 * COCKPIT_CLAUDE_HOME troca a pasta (testes, sem tocar no arquivo real).
 */
export const MAX_INSTRUCTIONS_BYTES = 200 * 1024;

function claudeHome() {
    return process.env.COCKPIT_CLAUDE_HOME ?? path.join(os.homedir(), ".claude");
}

export function readInstructions() {
    const file = path.join(claudeHome(), "CLAUDE.md");
    let content = "";
    try {
        content = fs.readFileSync(file, "utf8");
    } catch {
        // sem arquivo: instruções vazias
    }

    let skills = [];
    try {
        skills = fs
            .readdirSync(path.join(claudeHome(), "skills"), { withFileTypes: true })
            .filter((d) => (d.isDirectory() || d.isSymbolicLink()) && !d.name.startsWith("."))
            .map((d) => d.name)
            .sort();
    } catch {
        // sem pasta de skills
    }

    return { path: file, content, skills };
}

/** Grava atômico (temporário + rename): o Claude do host pode estar lendo. */
export function writeInstructions(content) {
    if (typeof content !== "string") throw new Error("content precisa ser texto.");
    if (Buffer.byteLength(content, "utf8") > MAX_INSTRUCTIONS_BYTES) throw new Error("Instruções grandes demais (máx. 200 KB).");

    const file = path.join(claudeHome(), "CLAUDE.md");
    fs.mkdirSync(path.dirname(file), { recursive: true });
    const tmp = `${file}.cockpit-${process.pid}.tmp`;
    fs.writeFileSync(tmp, content, "utf8");
    fs.renameSync(tmp, file);

    return readInstructions();
}
