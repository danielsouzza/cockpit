import { contextEnv } from "./contextBudget.mjs";
import pty from "node-pty";
import { claudeProjectDir } from "./claudePaths.mjs";
import { confirmLimit, looksLikeLimit } from "./usageLimit.mjs";
import fs from "node:fs";
import path from "node:path";
import os from "node:os";

const LOG_DIR = process.env.COCKPIT_TRANSCRIPT_DIR ?? path.join(os.homedir(), ".cockpit", "transcripts");
fs.mkdirSync(LOG_DIR, { recursive: true });

// Kept in memory so a reconnecting client gets an instant replay without
// reading the log file back off disk; the file has the full history,
// this is just the tail of it.
const MAX_BUFFER_CHARS = 200_000;

/** agentSessionId (string) -> { pty, projectPath, logPath, logStream, clients, buffer } */
const sessions = new Map();

/** projectPath -> agentSessionId currently occupying it */
export const pathOwners = new Map();

/**
 * Claude Code marks its own child processes (e.g. a Bash tool call) with
 * CLAUDE_CODE_CHILD_SESSION so a nested session doesn't clobber the
 * parent's transcript. If agent-runner itself ever gets started from
 * inside a Claude Code session (a Bash tool call, an IDE terminal with
 * the marker set, etc.), that variable leaks down to every `claude` this
 * spawns — which then silently disables *its own* transcript saving,
 * quietly breaking `--resume` later. Strip it (and the couple of related
 * markers) so a spawned session is always a clean top-level one,
 * regardless of agent-runner's own ancestry.
 */
export function cleanEnv(configDir = null, githubToken = undefined, context = undefined, ghConfigDir = null) {
    // Quando o Claude Code compacta (contextBudget.mjs): o tamanho da conversa é o gasto.
    const env = { ...process.env, ...contextEnv(context) };
    // Conta do Claude: pasta de config própria (ver accounts.mjs). A default
    // é a ~/.claude do host — explícita, pra o .claude.json dela ficar
    // DENTRO da pasta montada (ver claudeConfigDir).
    env.CLAUDE_CONFIG_DIR = claudeConfigDir(configDir);
    delete env.CLAUDE_CODE_CHILD_SESSION;
    delete env.CLAUDE_CODE_ENTRYPOINT;
    delete env.CLAUDECODE;

    // GitHub: com ghConfigDir (githubAccounts.mjs), o `gh` lê todas as
    // contas do hosts.yml de lá, e um GH_TOKEN passaria por cima delas.
    // Sem ele, o token de Integrações → GitHub vira GH_TOKEN: o Laravel manda
    // o da conta do projeto no spawn (github_token, null = sem GitHub); sem
    // o campo, o da conta padrão, lido a cada spawn.
    const token = ghConfigDir ? null : githubToken === undefined ? readGitHubToken() : githubToken;
    for (const key of Object.keys(env)) if (key.startsWith("GIT_CONFIG_")) delete env[key];
    delete env.GH_CONFIG_DIR;
    delete env.GH_TOKEN;
    if (ghConfigDir) env.GH_CONFIG_DIR = ghConfigDir;
    if (token) env.GH_TOKEN = token;
    if (ghConfigDir || token) {
        // `git` por https também com a conta do projeto (não só o `gh`):
        // o 1º helper vazio descarta os do ~/.gitconfig do host (ex.:
        // osxkeychain, que não existe aqui), o 2º pede a credencial ao
        // `gh`, que responde com a conta ativa. Remote SSH segue a chave do host.
        env.GIT_CONFIG_COUNT = "2";
        env.GIT_CONFIG_KEY_0 = "credential.https://github.com.helper";
        env.GIT_CONFIG_VALUE_0 = "";
        env.GIT_CONFIG_KEY_1 = "credential.https://github.com.helper";
        env.GIT_CONFIG_VALUE_1 = "!gh auth git-credential";
    }

    return env;
}

function readGitHubToken() {
    const file = path.join(process.env.COCKPIT_GITHUB_TOKEN_DIR ?? path.join(os.homedir(), ".cockpit", "github"), "token");
    try {
        return fs.readFileSync(file, "utf8").trim() || null;
    } catch {
        return null;
    }
}

export function getSession(agentSessionId) {
    return sessions.get(String(agentSessionId));
}

/**
 * Claude Code stores each session's transcript at
 * ~/.claude/projects/<cwd with every non-alphanumeric turned into a dash>/<session-id>.jsonl
 * (claudePaths.mjs).
 * `--resume` on an id with no transcript there hard-fails ("No
 * conversation found...") and the CLI just exits — which without this
 * check turns into an infinite "Reconectar" loop, since the session ID
 * we resume with is exactly the one that just failed. Cause in practice
 * (this bit us in dev): a pty killed with SIGTERM instead of exiting
 * cleanly never got to flush its transcript to disk, leaving Cockpit
 * holding a claude_session_id Claude Code itself has no record of.
 */
export function resumeTargetExists(projectPath, sessionId) {
    return fs.existsSync(transcriptFile(projectPath, sessionId));
}

/**
 * Transcript da sessão (pasta: claudePaths.mjs). As contas extras
 * apontam projects/ pra ~/.claude/projects (accounts.mjs).
 */
export function transcriptFile(projectPath, sessionId) {
    return path.join(claudeProjectDir(projectPath), `${sessionId}.jsonl`);
}

/**
 * Idempotent-ish: if this session already has a live process, this is a
 * no-op (the caller should just open the WebSocket). If a *different*
 * session already owns the same project folder, refuses — one live
 * `claude` process per working directory, same reasoning the old
 * WithoutOverlapping middleware had, just enforced here instead since
 * this is what actually touches the filesystem now.
 */
export function liveSessionIds() {
    return [...sessions.keys()];
}

export function killSession(agentSessionId) {
    sessions.get(String(agentSessionId))?.pty.kill();
}

/**
 * Encerra o `claude` de UMA sessão e devolve quando o processo saiu de
 * fato (onExit limpou o registro) — os outros projetos nem percebem.
 * Usado pra trocar a conta de um projeto e subir de novo com --resume.
 */
export function stopSessionAndWait(agentSessionId, timeoutMs = 8000) {
    const key = String(agentSessionId);
    const entry = sessions.get(key);
    if (!entry) return Promise.resolve();

    return new Promise((resolve) => {
        const timer = setTimeout(() => {
            try {
                entry.pty.kill("SIGKILL");
            } catch {
                // já saiu
            }
            resolve();
        }, timeoutMs);

        entry.pty.onExit(() => {
            clearTimeout(timer);
            // onExit do spawn (registrado antes) já limpou sessions/pathOwners.
            setImmediate(resolve);
        });
        // O transcript é gravado a cada mensagem — SIGTERM não perde a conversa.
        entry.pty.kill();
    });
}

/**
 * `claude` grava a credencial OAuth em ~/.claude/.credentials.json (Linux)
 * assim que o login termina. ANTHROPIC_API_KEY também vale.
 */
export function claudeLoggedIn() {
    if (process.env.ANTHROPIC_API_KEY) return true;

    try {
        return fs.statSync(path.join(os.homedir(), ".claude", ".credentials.json")).size > 0;
    } catch {
        return false;
    }
}

/**
 * Pasta neutra pro primeiro `claude` (tema, login, confiar na pasta) —
 * fora de qualquer projeto, sem hooks do Cockpit.
 */
export function onboardingDir(account = null) {
    // Uma pasta por conta: dois logins ao mesmo tempo não brigam pela pasta.
    const dir = path.join(os.homedir(), ".cockpit", "onboarding", ...(account ? [account] : []));
    fs.mkdirSync(dir, { recursive: true });
    return dir;
}

/**
 * onExit: called once the `claude` process is gone, however it died —
 * lets the caller tell Cockpit so the status doesn't stay stuck on
 * "running" (SessionEnd hook never fires on a kill).
 */
// MCP `cockpit` em toda sessão (src/mcp/cockpit.mjs): configurar, subir,
// logs e testar o projeto pelo Cockpit. Tools dele liberadas sem
// perguntar — só gravam arquivo local do projeto.
export const COCKPIT_MCP_SERVERS = { cockpit: { command: "node", args: [path.join(import.meta.dirname, "mcp", "cockpit.mjs")] } };
const COCKPIT_MCP = JSON.stringify({ mcpServers: COCKPIT_MCP_SERVERS });

/**
 * Pasta de config do `claude` de uma conta: a da conta extra, ou ~/.claude
 * pra default. Sem CLAUDE_CONFIG_DIR o `claude` lê ~/.claude.json — um
 * arquivo solto na home, que o compose só conseguiria montar como arquivo.
 * O Claude do host regrava esse arquivo trocando-o (grava outro e
 * renomeia), e o bind mount de arquivo continua preso ao inode antigo: no
 * container ele vira "?????????", o `claude` daqui fica sem config e abre o
 * onboarding a cada terminal. Pasta montada não tem esse problema.
 */
export function claudeConfigDir(configDir) {
    return configDir ?? path.join(os.homedir(), ".claude");
}

/**
 * Cópia do ~/.claude.json do host, montada só leitura no compose. Serve
 * uma vez: quando a conta default ainda não tem o .claude.json dela em
 * ~/.claude, ele nasce desta cópia — projetos, MCPs, ferramentas
 * permitidas e a conta logada continuam como estavam antes da troca pra
 * CLAUDE_CONFIG_DIR. Depois disso, só ~/.claude/.claude.json vale.
 */
const HOST_CLAUDE_JSON = "/cockpit/host-claude.json";

export function seedDefaultConfig() {
    const target = path.join(claudeConfigDir(null), ".claude.json");
    if (fs.existsSync(target)) return;

    try {
        const raw = fs.readFileSync(HOST_CLAUDE_JSON, "utf8");
        JSON.parse(raw); // inválido: não copia, o `claude` cria um do zero
        writeFileAtomic(target, raw);
        console.log(`[first-run] ${target} copiado do ~/.claude.json do host`);
    } catch (err) {
        if (err.code !== "ENOENT" && err.code !== "EISDIR") console.warn(`[first-run] não copiei o ~/.claude.json do host:`, err.message);
    }
}

/**
 * Grava num temporário da mesma pasta e renomeia: outro `claude` rodando
 * lê o arquivo velho inteiro ou o novo inteiro, nunca pela metade.
 */
function writeFileAtomic(file, content) {
    const tmp = `${file}.cockpit-${process.pid}-${Date.now()}.tmp`;
    fs.writeFileSync(tmp, content, { mode: 0o600 });
    fs.renameSync(tmp, file);
}

/**
 * Telas de primeira execução do `claude` (tema, "Security notes… Press
 * Enter", "Do you trust the files in this folder?") travam o terminal até
 * alguém apertar Enter — e quem manda instrução (assistente, outro
 * agente) não está olhando. Antes de cada spawn, marca no .claude.json da
 * conta o que essas telas marcariam: onboarding feito, um tema, e a pasta
 * do projeto confiável (cadastrar o projeto no Cockpit já é confiar).
 *
 * O arquivo é <pasta de config da conta>/.claude.json (ver claudeConfigDir).
 * Só grava se mudou; nunca apaga nada. Best-effort: se falhar, as telas
 * aparecem como antes.
 */
export function prepareClaudeConfig(configDir, projectPath) {
    const file = path.join(claudeConfigDir(configDir), ".claude.json");
    if (!configDir) seedDefaultConfig();

    try {
        let config = {};
        try {
            config = JSON.parse(fs.readFileSync(file, "utf8"));
        } catch (err) {
            if (err.code !== "ENOENT") throw err; // JSON quebrado: não sobrescreve
        }

        const before = JSON.stringify(config);
        config.hasCompletedOnboarding = true;
        config.theme ??= "dark";
        config.projects ??= {};
        config.projects[projectPath] ??= {};
        config.projects[projectPath].hasTrustDialogAccepted = true;
        config.projects[projectPath].hasCompletedProjectOnboarding = true;

        if (JSON.stringify(config) !== before) writeFileAtomic(file, JSON.stringify(config, null, 2));
    } catch (err) {
        console.warn(`[first-run] could not prepare ${file} for ${projectPath}:`, err.message);
    }
}

/**
 * Argumentos do `claude` no terminal. Prompt primeiro: --mcp-config e
 * --allowedTools são variádicos e engoliriam um argumento posicional
 * depois deles. `model`: o do assistente (Configurações); sem ele, o
 * padrão da conta.
 */
export function claudeArgs({ initialPrompt, resumeSessionId, permissionMode, model, cockpitMcp }) {
    const args = [];
    if (initialPrompt) args.push(initialPrompt);
    if (resumeSessionId) args.push("--resume", resumeSessionId);
    if (permissionMode) args.push("--permission-mode", permissionMode);
    if (model) args.push("--model", model);
    if (cockpitMcp) args.push("--mcp-config", cockpitMcp, "--allowedTools", "mcp__cockpit");
    return args;
}

export function spawnSession({ agentSessionId, projectPath, resumeSessionId, permissionMode, model, initialPrompt, configDir = null, githubToken = undefined, ghConfigDir = null, context, onExit, onLimit }) {
    const key = String(agentSessionId);
    const existing = sessions.get(key);

    if (existing) {
        return { status: "already_running", transcriptPath: existing.logPath };
    }

    const owner = pathOwners.get(projectPath);
    if (owner && owner !== key) {
        const err = new Error(
            `Project folder already has a live session (#${owner}). Reconnect to it instead of spawning a new one.`,
        );
        err.code = "PATH_BUSY";
        throw err;
    }

    const canResume = resumeSessionId && resumeTargetExists(projectPath, resumeSessionId);
    if (resumeSessionId && !canResume) {
        console.warn(
            `[spawn ${key}] claude_session_id ${resumeSessionId} has no transcript on disk — starting fresh instead of a doomed --resume.`,
        );
    }

    // Terminal de login (pasta de onboarding) passa pelas telas de propósito;
    // todo projeto do Cockpit é preparado (antes, só o do assistente).
    if (!projectPath.startsWith(onboardingDir())) prepareClaudeConfig(configDir, projectPath);

    const args = claudeArgs({
        initialPrompt,
        resumeSessionId: canResume ? resumeSessionId : undefined,
        permissionMode,
        model,
        cockpitMcp: projectPath.startsWith(onboardingDir()) ? undefined : COCKPIT_MCP,
    });

    const logPath = path.join(LOG_DIR, `session-${key}.log`);
    const logStream = fs.createWriteStream(logPath, { flags: "a" });

    const ptyProcess = pty.spawn("claude", args, {
        name: "xterm-256color",
        cols: 100,
        rows: 30,
        cwd: projectPath,
        env: cleanEnv(configDir, githubToken, context, ghConfigDir),
    });

    const entry = { pty: ptyProcess, projectPath, configDir: claudeConfigDir(configDir), logPath, logStream, clients: new Set(), buffer: "", spawnedAt: Date.now(), scan: "", lastLimit: null };

    ptyProcess.onData((data) => {
        entry.buffer = (entry.buffer + data).slice(-MAX_BUFFER_CHARS);

        // Limite de uso da conta: o texto no terminal só dispara; o
        // transcript confirma (ver usageLimit.mjs). Debounce: o aviso
        // chega em vários pedaços.
        if (onLimit) {
            entry.scan = (entry.scan + data).slice(-4000);
            if (!entry.limitTimer && looksLikeLimit(entry.scan)) {
                entry.limitTimer = setTimeout(() => {
                    entry.limitTimer = null;
                    entry.scan = "";
                    const hit = confirmLimit(projectPath, entry.spawnedAt);
                    if (hit && hit.uuid !== entry.lastLimit) {
                        entry.lastLimit = hit.uuid;
                        onLimit(key, hit.message);
                    }
                }, 1500);
            }
        }
        logStream.write(data);

        const frame = JSON.stringify({ type: "data", data });
        for (const ws of entry.clients) {
            if (ws.readyState === ws.OPEN) ws.send(frame);
        }
    });

    ptyProcess.onExit(({ exitCode }) => {
        logStream.end();
        pathOwners.delete(projectPath);
        sessions.delete(key);

        const frame = JSON.stringify({ type: "exit", exitCode });
        for (const ws of entry.clients) {
            if (ws.readyState === ws.OPEN) ws.send(frame);
        }

        onExit?.(key);
    });

    sessions.set(key, entry);
    pathOwners.set(projectPath, key);

    return { status: "spawned", transcriptPath: logPath };
}

/**
 * Attaches a WS client to a live session, immediately replaying the
 * in-memory buffer so a reconnecting terminal isn't blank. Returns false
 * if there's no live process for this session (caller should tell the
 * user to hit "reconectar").
 */
export function attachClient(agentSessionId, ws) {
    const entry = sessions.get(String(agentSessionId));
    if (!entry) return false;

    entry.clients.add(ws);
    if (entry.buffer) ws.send(JSON.stringify({ type: "data", data: entry.buffer }));

    ws.on("close", () => entry.clients.delete(ws));

    return true;
}

/** Escreve no terminal; false = não há processo (morreu ou nunca abriu). */
export function writeToSession(agentSessionId, data) {
    const entry = sessions.get(String(agentSessionId));
    if (!entry) return false;
    entry.pty.write(data);
    return true;
}

/** Teclas que o assistente pode mandar, pelo nome → sequência do terminal. */
export const KEYS = {
    enter: "\r",
    esc: "\x1b",
    up: "\x1b[A",
    down: "\x1b[B",
    right: "\x1b[C",
    left: "\x1b[D",
    tab: "\t",
    "shift-tab": "\x1b[Z",
    "ctrl-c": "\x03",
    backspace: "\x7f",
    space: " ",
    y: "y",
    n: "n",
    ...Object.fromEntries([1, 2, 3, 4, 5, 6, 7, 8, 9].map((d) => [String(d), String(d)])),
};

/**
 * Manda teclas uma a uma (com uma pausa, como alguém digitando — o TUI do
 * `claude` trata rajada como colagem). false = sem processo; erro se
 * alguma tecla não existe.
 */
export async function sendKeys(agentSessionId, keys) {
    const unknown = keys.filter((k) => !(k in KEYS));
    if (unknown.length) throw new Error(`Teclas desconhecidas: ${unknown.join(", ")}`);
    if (!sessions.has(String(agentSessionId))) return false;

    for (const key of keys) {
        writeToSession(agentSessionId, KEYS[key]);
        await new Promise((r) => setTimeout(r, 120));
    }
    return true;
}

/**
 * O que está na tela agora, em texto (sem ANSI): o fim do buffer da
 * sessão. Aproximado — um TUI redesenha por cima —, mas suficiente pra
 * ler um menu, uma pergunta ou um erro. null = sem processo.
 */
export function sessionScreen(agentSessionId, maxChars = 4000) {
    const entry = sessions.get(String(agentSessionId));
    if (!entry) return null;

    const plain = entry.buffer
        .replace(/\x1b\][^\x07\x1b]*(\x07|\x1b\\)/g, "") // OSC (título, links)
        .replace(/\x1b\[[0-9;?]*[ -\/]*[@-~]/g, "") // CSI (cor, cursor)
        .replace(/\x1b[()][0-9A-Za-z]/g, "")
        .replace(/\r(?!\n)/g, "\n")
        .split("\n")
        .map((l) => l.replace(/\s+$/, ""))
        .filter((l, i, all) => l !== "" || (all[i - 1] ?? "") !== "")
        .join("\n");

    return plain.slice(-maxChars);
}

export function resizeSession(agentSessionId, cols, rows) {
    sessions.get(String(agentSessionId))?.pty.resize(cols, rows);
}

const MIME_EXT = {
    "image/png": "png",
    "image/jpeg": "jpg",
    "image/gif": "gif",
    "image/webp": "webp",
    "image/bmp": "bmp",
};

/**
 * Pasting an image into the browser's xterm has nowhere to land on its
 * own: `claude` normally grabs a pasted image by shelling out to
 * xclip/wl-paste (see claude.exe strings — Linux) against the OS
 * clipboard, but it runs in here, a headless container with no
 * clipboard of any kind. The browser is the only thing in this whole
 * chain with real access to the user's actual clipboard, so it does the
 * extraction (Clipboard API) and hands the bytes to this endpoint
 * instead. Saved *inside* the project's own folder (not /tmp in this
 * container — claude's cwd is the project dir, and Read only resolves
 * paths it can actually reach) so `claude` can Read() it once the path
 * is typed into the prompt. Self-excluding .gitignore, not the
 * project's own — avoids ever touching a file Cockpit doesn't own.
 */
const PASTED_IMAGE_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

export function savePastedImage(projectPath, base64Data, mime) {
    const ext = MIME_EXT[mime] ?? "png";
    const dir = path.join(projectPath, ".cockpit", "pasted");
    fs.mkdirSync(dir, { recursive: true });

    const gitignorePath = path.join(dir, ".gitignore");
    if (!fs.existsSync(gitignorePath)) fs.writeFileSync(gitignorePath, "*\n");

    const filePath = path.join(dir, `pasted-image-${Date.now()}.${ext}`);
    fs.writeFileSync(filePath, Buffer.from(base64Data, "base64"));

    pruneOldPastedImages(dir);

    return filePath;
}

/**
 * Nothing ever deletes these on its own otherwise — there's no signal
 * back for "claude already read this one", so age is the only thing to
 * go on. Runs as a side effect of every new paste rather than its own
 * scheduled job: this directory lives inside whichever PROJECT'S folder
 * got pasted into, not somewhere Cockpit's own scheduler walks.
 */
function pruneOldPastedImages(dir) {
    const cutoff = Date.now() - PASTED_IMAGE_MAX_AGE_MS;

    for (const name of fs.readdirSync(dir)) {
        if (name === ".gitignore") continue;

        const filePath = path.join(dir, name);
        if (fs.statSync(filePath).mtimeMs < cutoff) fs.unlinkSync(filePath);
    }
}
