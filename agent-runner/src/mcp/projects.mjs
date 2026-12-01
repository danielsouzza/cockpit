#!/usr/bin/env node
/**
 * "projects" MCP server — the voice assistant's tools for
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

// Narração: o texto antes de cada ferramenta aparece no painel do Cockpit
// ("ver mais" do assistente) enquanto ele trabalha. Não é falado.
const server = new McpServer(
    { name: "projects", version: "1.0.0" },
    {
        instructions:
            "Antes de cada chamada de ferramenta, escreva uma frase curta (até 12 palavras) dizendo o que vai fazer e por quê, ex.: \"Vou ver se o terminal do TechRios travou.\" Essa frase aparece no painel do Cockpit enquanto você trabalha e não é falada. A resposta final continua curta, pra ser falada.",
    },
);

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
            "Cria uma tarefa numerada (#id) e manda pro Claude daquele projeto (abre o terminal se estiver fechado). O Cockpit já pede pra ele rodar num subagente em segundo plano — o terminal fica livre pro usuário — e responder com a marca da tarefa. A instrução deve ser completa e autossuficiente: o Claude do projeto não ouviu a conversa. Quando a tarefa terminar, chega um aviso [Cockpit] com o número dela e a resposta (ou, se for grande, a indicação de ler com get_task). Se o usuário pediu algo pra fazer com a resposta (ex.: repassar pra outro projeto), descreva em `then`: volta junto no aviso pra você executar.",
        inputSchema: {
            project: z.string().describe("id (de list_projects) ou nome do projeto"),
            instruction: z.string().min(1).describe("o que o Claude do projeto deve fazer"),
            then: z
                .string()
                .optional()
                .describe("o que fazer quando ele responder, ex.: 'mandar a resposta pro projeto Site Yara implementar o consumo da API'"),
        },
    },
    async ({ project, instruction, then }) => {
        try {
            const match = await resolveProject(project);
            const result = await api(`projects/${match.id}/instructions`, { method: "POST", body: JSON.stringify({ text: instruction, then }) });
            return text(
                `Tarefa #${result.task} enviada para ${match.name}${result.queued ? " (ele estava ocupado: entrou na fila)" : ""}.` +
                    (then ? " Quando ela terminar, o aviso traz o próximo passo." : ""),
            );
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "get_task",
    {
        title: "Resposta de uma tarefa",
        description:
            "Status e resposta completa de uma tarefa (#id) que você mandou com send_instruction. Respostas grandes vêm em partes: se next_offset vier preenchido, chame de novo com esse offset até acabar.",
        inputSchema: {
            task: z.number().int().describe("número da tarefa"),
            offset: z.number().int().min(0).optional().describe("de onde continuar (next_offset da chamada anterior)"),
        },
    },
    async ({ task, offset }) => {
        try {
            return text(await api(`tasks/${task}${offset ? `?offset=${offset}` : ""}`));
        } catch (err) {
            return failure(err);
        }
    },
);

await server.connect(new StdioServerTransport());
