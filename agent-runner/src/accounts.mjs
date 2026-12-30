/**
 * Contas do Claude: cada conta extra é uma pasta de configuração própria
 * (`CLAUDE_CONFIG_DIR=~/.cockpit/accounts/<slug>`), com login
 * (.credentials.json) e .claude.json só dela. A conta "default" é a
 * ~/.claude de sempre (CLAUDE_CONFIG_DIR=~/.claude, com o .claude.json
 * dentro dela — ver ptyRegistry claudeConfigDir).
 *
 * O que não é da conta fica compartilhado por symlink com ~/.claude:
 * as conversas (projects/ — trocar de conta e dar --resume continua a
 * mesma conversa), settings, CLAUDE.md global, comandos, agentes,
 * skills e plugins.
 */
import fs from "node:fs";
import os from "node:os";
import path from "node:path";

const HOME_CLAUDE = path.join(os.homedir(), ".claude");
const ACCOUNTS_DIR = path.join(os.homedir(), ".cockpit", "accounts");
const SHARED = ["projects", "settings.json", "CLAUDE.md", "commands", "agents", "skills", "plugins"];

export const DEFAULT_ACCOUNT = "default";

/** Pastas de config de todas as contas extras (as que existem). */
export function accountDirs() {
    try {
        return fs
            .readdirSync(ACCOUNTS_DIR, { withFileTypes: true })
            .filter((e) => e.isDirectory() && validSlug(e.name))
            .map((e) => path.join(ACCOUNTS_DIR, e.name));
    } catch {
        return [];
    }
}

function validSlug(slug) {
    return typeof slug === "string" && /^[a-z0-9][a-z0-9-]{0,39}$/.test(slug);
}

/** Pasta de config da conta, ou null pra default (~/.claude). */
export function accountConfigDir(slug) {
    if (!slug || slug === DEFAULT_ACCOUNT) return null;
    if (!validSlug(slug)) throw new Error(`Conta inválida: ${slug}`);
    return path.join(ACCOUNTS_DIR, slug);
}

/** Cria a pasta da conta e liga o que é compartilhado. Idempotente. */
export function ensureAccountDir(slug) {
    const dir = accountConfigDir(slug);
    if (!dir) return null;

    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
    fs.mkdirSync(path.join(HOME_CLAUDE, "projects"), { recursive: true });

    for (const name of SHARED) {
        const target = path.join(HOME_CLAUDE, name);
        const link = path.join(dir, name);
        if (!fs.existsSync(target)) continue;

        try {
            const stat = fs.lstatSync(link);
            if (stat.isSymbolicLink()) continue;
            // Algo real no lugar (ex.: projects/ criado pelo claude antes do
            // link): só troca se estiver vazio, nunca apaga conteúdo.
            if (stat.isDirectory() && fs.readdirSync(link).length === 0) fs.rmdirSync(link);
            else continue;
        } catch {
            // não existe: cria o link abaixo
        }

        fs.symlinkSync(target, link);
    }

    return dir;
}

/**
 * Logado pelo conteúdo do .credentials.json: com token de acesso ou de
 * renovação e sem loginEnded. Quando o login vence, o Claude Code apaga os
 * tokens e grava loginEnded ("time_limit"), mas o arquivo continua com
 * conteúdo. Formato que não é o do login do claude.ai, com conteúdo, segue
 * contando como logado (como antes).
 */
export function credentialsLoggedIn(raw) {
    if (!String(raw ?? "").trim()) return { loggedIn: false, ended: null };

    let oauth;
    try {
        oauth = JSON.parse(raw)?.claudeAiOauth;
    } catch {
        return { loggedIn: true, ended: null };
    }
    if (!oauth) return { loggedIn: true, ended: null };

    const ended = oauth.loginEnded ?? null;
    return { loggedIn: !ended && Boolean(oauth.accessToken || oauth.refreshToken), ended };
}

/** Logado? + quem (e-mail/organização) — lido dos arquivos da conta. */
export function accountStatus(slug) {
    const dir = accountConfigDir(slug);
    const credentials = path.join(dir ?? HOME_CLAUDE, ".credentials.json");
    // Cada conta guarda .claude.json na própria pasta de config — a default
    // na ~/.claude (CLAUDE_CONFIG_DIR explícito, ver ptyRegistry claudeConfigDir).
    const config = path.join(dir ?? HOME_CLAUDE, ".claude.json");

    let login = { loggedIn: false, ended: null };
    try {
        login = credentialsLoggedIn(fs.readFileSync(credentials, "utf8"));
    } catch {
        // sem arquivo: sem login
    }

    let account = null;
    try {
        account = JSON.parse(fs.readFileSync(config, "utf8")).oauthAccount ?? null;
    } catch {
        account = null;
    }

    return {
        logged_in: login.loggedIn,
        // "time_limit": o login venceu e não renova (o Claude Code apaga os tokens).
        login_ended: login.ended,
        email: account?.emailAddress ?? null,
        organization: account?.organizationName ?? null,
    };
}

/** Apaga a pasta de uma conta extra (só dentro de ~/.cockpit/accounts). */
export function removeAccountDir(slug) {
    const dir = accountConfigDir(slug);
    if (!dir || path.dirname(dir) !== ACCOUNTS_DIR) return;
    // Symlinks são removidos como links: o conteúdo compartilhado fica.
    fs.rmSync(dir, { recursive: true, force: true });
}
