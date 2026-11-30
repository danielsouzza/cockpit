#!/usr/bin/env node
/**
 * "projects" MCP server — the voice assistant's (Jarvis's) tools for
 * the other projects. Not to be confused with `cockpit` (cockpit.mjs),
 * which sets up the ONE project a session runs in.
 * It runs as a child of the assistant's `claude` process inside
 * agent-runner, registered by the assistant folder's .mcp.json (see
 * app/Domain/Assistant/AssistantWorkspace.php).
 *
 * Everything goes through Cockpit's API (/api/assistant/*), with the
 * same shared token as the hooks — this process never touches project
 * folders or terminals directly.
 */
import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { z } from "zod";
import { loadToken } from "../token.mjs";

const token = loadToken();
// Same env agent-runner already has (http://app/api/agent-events): only
// the origin is used.
const API = new URL("/api/assistant/", process.env.COCKPIT_URL ?? "http://app/api/agent-events");

async function api(path, options = {}) {
    const response = await fetch(new URL(path, API), {
        ...options,
        headers: { Accept: "application/json", "Content-Type": "application/json", Authorization: `Bearer ${token}`, ...options.headers },
        signal: AbortSignal.timeout(30_000),
    });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.message ?? `Cockpit respondeu HTTP ${response.status}`);
    return json;
}

const normalize = (s) =>
    String(s ?? "")
        .normalize("NFD")
        .replace(/\p{Diacritic}/gu, "")
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, " ")
        .trim();

/**
 * id, or a spoken-ish name. Exact matches win; otherwise a unique
 * partial match. Ambiguity is an error listing the options, so the
 * assistant asks the user instead of guessing.
 */
async function resolveProject(ref) {
    const { projects } = await api("projects");
    const wanted = normalize(ref);

    const byId = projects.find((p) => String(p.id) === String(ref).trim());
    if (byId) return byId;

    const label = (p) => normalize(p.is_instance ? `${p.project} ${p.branch ?? p.name}` : p.name);
    const exact = projects.filter((p) => normalize(p.name) === wanted || label(p) === wanted);
    const pool = exact.length ? exact : projects.filter((p) => label(p).includes(wanted) || wanted.includes(normalize(p.name)));

    // "navegante" matches the main checkout and its instances: prefer the main one.
    const main = pool.filter((p) => !p.is_instance);
    const candidates = pool.length > 1 && main.length === 1 ? main : pool;

    if (candidates.length === 1) return candidates[0];

    const names = projects.map((p) => `${p.id}: ${p.is_instance ? `${p.project} (branch ${p.branch})` : p.name}`).join("; ");
    throw new Error(
        candidates.length === 0
            ? `Nenhum projeto parecido com "${ref}". Projetos: ${names}`
            : `"${ref}" é ambíguo: ${candidates.map((p) => `${p.id}: ${p.name}`).join("; ")}. Pergunte ao usuário qual.`,
    );
}

const text = (value) => ({ content: [{ type: "text", text: typeof value === "string" ? value : JSON.stringify(value, null, 2) }] });
const failure = (err) => ({ isError: true, content: [{ type: "text", text: err.message }] });

const server = new McpServer({ name: "projects", version: "1.0.0" });

server.registerTool(
    "list_projects",
    {
        title: "Listar projetos",
        description:
            "Todos os projetos do Cockpit com id, nome, branch, se é instância (worktree) de outro projeto, status do Claude daquele projeto (idle, running, awaiting_review = terminou, needs_input = esperando o usuário) e o último pedido feito a ele.",
        inputSchema: {},
    },
    async () => {
        try {
            return text((await api("projects")).projects);
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "get_project",
    {
        title: "Detalhes de um projeto",
        description: "Status, último pedido, última resposta do Claude daquele projeto e arquivos alterados. Use para responder 'o que o projeto X fez?'.",
        inputSchema: { project: z.string().describe("id (de list_projects) ou nome do projeto") },
    },
    async ({ project }) => {
        try {
            const match = await resolveProject(project);
            return text(await api(`projects/${match.id}`));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "send_instruction",
    {
        title: "Mandar instrução para um projeto",
        description:
            "Digita a instrução no terminal do Claude daquele projeto e envia (abre o terminal se estiver fechado). A instrução deve ser completa e autossuficiente — o Claude do projeto não ouviu a conversa. Quando ele terminar, você recebe um aviso [Cockpit].",
        inputSchema: {
            project: z.string().describe("id (de list_projects) ou nome do projeto"),
            instruction: z.string().min(1).describe("o que o Claude do projeto deve fazer"),
        },
    },
    async ({ project, instruction }) => {
        try {
            const match = await resolveProject(project);
            const result = await api(`projects/${match.id}/instructions`, { method: "POST", body: JSON.stringify({ text: instruction }) });
            return text(
                `Instrução enviada para ${match.name}${result.queued ? " (ele estava ocupado: entrou na fila)" : ""}.`,
            );
        } catch (err) {
            return failure(err);
        }
    },
);

await server.connect(new StdioServerTransport());
