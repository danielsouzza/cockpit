#!/usr/bin/env node
/**
 * MCP `cockpit`: o que o Claude pode fazer pra um projeto rodar no
 * Cockpit — configurar como ele sobe (Node direto ou compose do repo),
 * .env local, banco/redis dos serviços do Cockpit, subir/parar, logs,
 * comando no container, testar a URL. Cada tool é um POST/GET em
 * /api/setup/* (app/Http/Controllers/Api/ProjectSetupController.php),
 * que só escreve arquivo local do projeto — nada versionado, nada do
 * próprio Cockpit.
 *
 * Registrado em toda sessão pelo ptyRegistry (`--mcp-config`). Projeto =
 * cwd do `claude`, que já é a pasta do projeto.
 */
import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { z } from "zod";
import { loadToken } from "../token.mjs";

const PROJECT_PATH = process.cwd();
const API = new URL("/api/setup/", process.env.COCKPIT_URL ?? "http://app/api/agent-events");
const token = loadToken();

async function call(method, endpoint, body = {}) {
    const url = new URL(endpoint, API);
    const init = {
        method,
        headers: { Authorization: `Bearer ${token}`, Accept: "application/json" },
        signal: AbortSignal.timeout(30 * 60 * 1000),
    };

    if (method === "GET") {
        for (const [k, v] of Object.entries({ path: PROJECT_PATH, ...body })) {
            if (v !== undefined && v !== null) url.searchParams.set(k, String(v));
        }
    } else {
        init.headers["Content-Type"] = "application/json";
        init.body = JSON.stringify({ path: PROJECT_PATH, ...body });
    }

    const res = await fetch(url, init);
    const data = await res.json().catch(() => ({ message: `HTTP ${res.status}` }));

    if (!res.ok) {
        const errors = data.errors ? `\n${JSON.stringify(data.errors)}` : "";
        return { isError: true, content: [{ type: "text", text: `${data.message ?? `HTTP ${res.status}`}${errors}` }] };
    }

    return { content: [{ type: "text", text: typeof data.output === "string" && Object.keys(data).length === 1 ? data.output : JSON.stringify(data, null, 2) }] };
}

const server = new McpServer(
    { name: "cockpit", version: "1.0.0" },
    {
        instructions: [
            "Este projeto roda no Cockpit: cada projeto é um docker compose atrás do Traefik em http://<slug>.localhost (o preview do Cockpit abre essa URL).",
            "Use estas tools pra configurar e operar o projeto. Elas só gravam arquivos locais (docker-compose.override.yml, .env fora do git).",
            "Nunca edite o código-fonte do Cockpit. Se o Cockpit não suportar algo que o projeto precisa, explique a limitação ao usuário em vez de contorná-la.",
            "Não altere arquivos versionados do projeto só pra ele rodar no Cockpit, a menos que o usuário peça.",
        ].join("\n"),
    },
);

server.registerTool(
    "status",
    {
        description:
            "Estado do projeto: URL, o que foi detectado (Laravel, arquivos compose, preset Node), config atual (COMPOSE_FILE, override), containers, serviços ligados e serviços do Cockpit disponíveis/instaláveis. Comece por aqui.",
        inputSchema: {},
    },
    () => call("GET", "status"),
);

server.registerTool(
    "configurar_node",
    {
        description:
            "Roda o projeto direto na imagem oficial do Node (dev server com hot reload, pasta montada em /app) ou nginx pra HTML estático. Sobrescreve a config local anterior. O comando precisa escutar em 0.0.0.0 na porta informada. Depois chame subir.",
        inputSchema: {
            kind: z.enum(["node", "static"]),
            node: z.number().int().min(14).max(30).optional().describe("Major do Node (ex.: 20)"),
            install: z.string().optional().describe("Ex.: npm ci — roda só sem node_modules ou com lockfile mais novo"),
            command: z.string().optional().describe("Ex.: npm run dev -- --host 0.0.0.0 --port 5173 --strictPort"),
            port: z.number().int().describe("Porta interna do dev server (80 pra static)"),
            env: z.record(z.string()).optional().describe("Variáveis do container; {host} vira <slug>.localhost"),
        },
    },
    (args) => call("POST", "node", args),
);

server.registerTool(
    "configurar_compose",
    {
        description:
            "Usa um docker compose do repo: gera override local que tira portas do host, liga o serviço de entrada no Traefik e injeta variáveis. Sobrescreve a config local anterior. Depois chame subir.",
        inputSchema: {
            file: z.string().describe("Arquivo compose na raiz, ex.: docker-compose.yml"),
            web: z.string().describe("Serviço que o browser acessa"),
            port: z.number().int().describe("Porta em que esse serviço escuta DENTRO do container"),
            env: z.record(z.record(z.string())).optional().describe("{ serviço: { VAR: valor } }; {host} vira <slug>.localhost"),
            connect: z
                .array(z.string())
                .optional()
                .describe("Outros serviços (API, worker) que precisam alcançar banco/redis do Cockpit — entram na rede da infra"),
        },
    },
    (args) => call("POST", "compose", args),
);

server.registerTool(
    "definir_env",
    {
        description:
            "Grava variáveis num .env do projeto (.env, .env.local, backend/.env…). Recusa arquivo versionado no git. Segredos que você não tem (API keys, tokens): pergunte ao usuário, não invente.",
        inputSchema: {
            file: z.string().default(".env"),
            vars: z.record(z.string()),
        },
    },
    (args) => call("POST", "env", args),
);

server.registerTool(
    "criar_banco",
    {
        description:
            "Cria (ou reaproveita) o banco do projeto num serviço de banco do Cockpit e liga ao projeto. Devolve host/porta/usuário/senha/URL e as variáveis no padrão Laravel — grave-as com definir_env. Sem serviço do motor certo: use instalar_servico antes.",
        inputSchema: {
            engine: z.enum(["mysql", "pgsql"]).optional(),
            service: z.string().optional().describe("Nome do serviço, se houver mais de um"),
            name: z.string().optional().describe("Nome do banco (padrão: slug do projeto)"),
        },
    },
    (args) => call("POST", "database", args),
);

server.registerTool(
    "conectar_servico",
    {
        description: "Liga um serviço existente do Cockpit (redis, mailpit…) ao projeto e devolve host/porta/variáveis.",
        inputSchema: { service: z.string() },
    },
    (args) => call("POST", "connect", args),
);

server.registerTool(
    "instalar_servico",
    {
        description: "Instala um serviço compartilhado no Cockpit (mysql, mariadb, postgres, redis, mailpit…). Veja installable_services no status.",
        inputSchema: { type: z.string(), name: z.string().optional() },
    },
    (args) => call("POST", "install", args),
);

server.registerTool(
    "subir",
    { description: "docker compose up -d --build do projeto.", inputSchema: {} },
    () => call("POST", "up"),
);

server.registerTool(
    "parar",
    { description: "Para os containers do projeto.", inputSchema: {} },
    () => call("POST", "stop"),
);

server.registerTool(
    "recriar",
    { description: "Recria os containers (pega .env/override novos).", inputSchema: {} },
    () => call("POST", "recreate"),
);

server.registerTool(
    "logs",
    {
        description: "Últimas linhas de log de um serviço do compose (padrão: o de entrada).",
        inputSchema: { service: z.string().optional(), tail: z.number().int().optional() },
    },
    (args) => call("GET", "logs", args),
);

server.registerTool(
    "executar",
    {
        description:
            "Roda um comando dentro de um container do projeto (sh -lc). Ex.: php artisan migrate, npm install. Não use pra editar arquivos.",
        inputSchema: { command: z.string(), service: z.string().optional() },
    },
    (args) => call("POST", "exec", args),
);

server.registerTool(
    "testar",
    {
        description: "GET em http://<slug>.localhost pelo Traefik, como o preview faria: status HTTP e começo do texto da página.",
        inputSchema: { uri: z.string().optional().describe("Caminho, ex.: /login") },
    },
    (args) => call("GET", "check", args),
);

await server.connect(new StdioServerTransport());
