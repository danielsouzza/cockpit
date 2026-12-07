// Todas as contas do GitHub do Cockpit no `claude` de cada projeto.
//
// Um GH_TOKEN só prende o `gh` a uma conta e passa por cima de qualquer
// `gh auth switch`. No lugar dele, cada sessão ganha uma pasta de config do
// `gh` (GH_CONFIG_DIR) com um hosts.yml que tem todas as contas, e a do
// projeto ativa. Dentro do `claude`, `gh auth status` mostra todas,
// `gh auth switch -u X` troca só naquela sessão e `gh auth token -u X`
// funciona. O git por https segue o `gh` (helper em cleanEnv).
//
// A pasta tem tokens: fica em ~/.cockpit/github/sessions, só do dono, e sai
// quando o `claude` sai (removeGhConfig) ou quando o runner sobe de novo
// (clearGhConfigs).
import crypto from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";

function sessionsDir() {
    return path.join(process.env.COCKPIT_GITHUB_TOKEN_DIR ?? path.join(os.homedir(), ".cockpit", "github"), "sessions");
}

const quote = (value) => JSON.stringify(String(value));

/** hosts.yml do `gh` com várias contas; null se nenhuma conta serve. */
export function hostsYaml(accounts, active) {
    const valid = (accounts ?? []).filter((a) => a?.login && a?.token);
    if (!valid.length) return null;

    const current = valid.find((a) => a.login === active) ?? valid[0];
    const lines = ["github.com:", "    users:"];
    for (const a of valid) lines.push(`        ${quote(a.login)}:`, `            oauth_token: ${quote(a.token)}`);
    lines.push("    git_protocol: https", `    user: ${quote(current.login)}`, `    oauth_token: ${quote(current.token)}`, "");

    return lines.join("\n");
}

/**
 * Grava a pasta de config do `gh` desta sessão e devolve o caminho (null
 * sem conta). Cada início ganha uma pasta nova e a anterior da mesma
 * sessão sai: o `claude` que está sendo trocado não apaga a do novo.
 */
export function writeGhConfig(sessionId, accounts, active) {
    const yaml = hostsYaml(accounts, active);
    if (!yaml) return null;

    const root = sessionsDir();
    fs.mkdirSync(root, { recursive: true, mode: 0o700 });
    const prefix = `${sessionId}-`;
    for (const name of fs.readdirSync(root)) {
        if (name.startsWith(prefix)) removeGhConfig(path.join(root, name));
    }

    const dir = path.join(root, prefix + crypto.randomBytes(4).toString("hex"));
    fs.mkdirSync(dir, { mode: 0o700 });
    fs.writeFileSync(path.join(dir, "hosts.yml"), yaml, { mode: 0o600 });

    return dir;
}

export function removeGhConfig(dir) {
    if (dir) fs.rmSync(dir, { recursive: true, force: true });
}

/** Runner subindo: nenhum `claude` daqui está vivo, nenhuma pasta serve. */
export function clearGhConfigs() {
    fs.rmSync(sessionsDir(), { recursive: true, force: true });
}
