#!/usr/bin/env node
/**
 * "backend-api" MCP server.
 * Lets an agent working on a FRONTEND ask "how does the backend expose
 * this endpoint?" without switching projects/terminals.
 *
 * Registered per-project via `claude mcp add backend-api -- node
 * /app/src/mcp/backendApi.mjs` (run from inside that project's own
 * claude session — see agent-runner/README.md). Deliberately takes NO
 * project path argument: this runs as a child of `claude` itself (see
 * ptyRegistry.mjs spawnSession), which already has cwd set to the
 * project folder — same registration command works for every project,
 * each just inherits its own cwd.
 *
 * Talks to the project's OWN container (`docker compose exec app ...`),
 * same pattern as the raw-shell feature — this process runs inside
 * agent-runner, which has none of any project's own PHP/Laravel
 * install, only the `docker` CLI + socket to reach the real one.
 */
import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { z } from "zod";
import { execFile } from "node:child_process";
import { promisify } from "node:util";

const run = promisify(execFile);
const PROJECT_PATH = process.cwd();

async function dockerExec(args) {
    const { stdout } = await run("docker", ["compose", "exec", "-T", "app", ...args], {
        cwd: PROJECT_PATH,
        maxBuffer: 10 * 1024 * 1024,
    });
    return stdout;
}

async function routeList() {
    const raw = await dockerExec(["php", "artisan", "route:list", "--json"]);
    return JSON.parse(raw);
}

/**
 * "App\Http\Controllers\FooController@bar" -> file path relative to the
 * container's /var/www, guessed from the namespace (every project here
 * follows the standard Laravel App\ -> app/ mapping — same assumption
 * ProjectDiscoveryService/WorktreeInstanceService already make about
 * project layout).
 */
function controllerFilePath(action) {
    const [class_] = action.split("@");
    if (!class_ || !class_.startsWith("App\\")) return null;

    return class_.replace(/\\/g, "/").replace(/^App\//, "app/") + ".php";
}

function controllerMethodName(action) {
    const [, method] = action.split("@");
    return method ?? null;
}

/**
 * Best-effort: greps the controller method's own parameter list for a
 * `SomethingRequest $x` type-hint (Laravel's FormRequest convention),
 * then asks a REAL instance of that class for its rules() — not a
 * static-analysis guess, the actual rules the app enforces right now.
 */
async function findFormRequestRules(action) {
    const filePath = controllerFilePath(action);
    const method = controllerMethodName(action);
    if (!filePath || !method) return null;

    let source;
    try {
        source = await dockerExec(["cat", filePath]);
    } catch {
        return null;
    }

    const methodMatch = source.match(new RegExp(`function\\s+${method}\\s*\\(([^)]*)\\)`, "s"));
    if (!methodMatch) return null;

    // At least one char before "Request" — a bare `Request $request`
    // (Illuminate\Http\Request, no validation of its own) shouldn't
    // match; only named FormRequest subclasses like StoreFooRequest.
    const requestMatch = methodMatch[1].match(/([A-Za-z0-9_\\]+Request)\s+\$/);
    if (!requestMatch || requestMatch[1] === "Request") return null;

    let requestClass = requestMatch[1];
    if (!requestClass.includes("\\")) {
        const useMatch = source.match(new RegExp(`use\\s+([A-Za-z0-9_\\\\]+\\\\${requestClass});`));
        requestClass = useMatch ? useMatch[1] : `App\\Http\\Requests\\${requestClass}`;
    }

    const php = `
        $r = new ${requestClass}();
        $ref = new ReflectionMethod($r, 'rules');
        $ref->setAccessible(true);
        echo json_encode($ref->invoke($r));
    `;

    try {
        const output = await dockerExec(["php", "artisan", "tinker", "--execute", php]);
        const jsonLine = output.trim().split("\n").pop();
        return { class: requestClass, rules: JSON.parse(jsonLine) };
    } catch {
        return { class: requestClass, rules: null, note: "achou a FormRequest mas não consegui instanciar/chamar rules() — pode depender de outra coisa do request real (usuário autenticado, route model binding, etc.)" };
    }
}

const server = new McpServer({ name: "backend-api", version: "1.0.0" });

server.registerTool(
    "list_endpoints",
    {
        title: "Listar endpoints do backend",
        description: "Lista as rotas registradas no backend (método, URI, nome, controller) via `artisan route:list`. Use antes de get_endpoint_details pra achar a rota certa.",
        inputSchema: {},
    },
    async () => {
        const routes = await routeList();
        const summary = routes
            .filter((r) => !r.uri.startsWith("_") && !r.uri.startsWith("sanctum") && !r.uri.startsWith("telescope"))
            .map((r) => ({ method: r.method, uri: r.uri, name: r.name ?? null, action: r.action ?? null }));

        return { content: [{ type: "text", text: JSON.stringify(summary, null, 2) }] };
    },
);

server.registerTool(
    "get_endpoint_details",
    {
        title: "Detalhes de um endpoint",
        description: "Detalhes de contrato de UM endpoint: URI, método, middleware, controller, e as regras de validação reais (rules()) se o método usa uma FormRequest. Aceita URI ('/api/foo'), 'METODO /api/foo', ou o nome da rota.",
        inputSchema: { route: z.string().describe("URI, 'METODO /uri', ou nome da rota — ex: 'POST /api/agent-events', 'agent-events.store'") },
    },
    async ({ route }) => {
        const routes = await routeList();

        const [maybeMethod, ...rest] = route.trim().split(/\s+/);
        const hasMethod = rest.length > 0;
        const method = hasMethod ? maybeMethod.toUpperCase() : null;
        const uriOrName = hasMethod ? rest.join(" ") : route.trim();

        const match = routes.find((r) => {
            if (method && r.method.split("|").every((m) => m.toUpperCase() !== method)) return false;
            return r.uri === uriOrName.replace(/^\//, "") || r.uri === uriOrName || r.name === uriOrName;
        });

        if (!match) {
            return { content: [{ type: "text", text: `Nenhuma rota encontrada pra "${route}". Usa list_endpoints pra ver as disponíveis.` }] };
        }

        const validation = match.action ? await findFormRequestRules(match.action) : null;

        return {
            content: [{
                type: "text",
                text: JSON.stringify({
                    method: match.method,
                    uri: match.uri,
                    name: match.name ?? null,
                    action: match.action ?? null,
                    middleware: match.middleware ?? null,
                    validation,
                }, null, 2),
            }],
        };
    },
);

const transport = new StdioServerTransport();
await server.connect(transport);
