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
import { CHANNELS, switchChannel } from "./channelSwitch.mjs";
import { keepAwake } from "./keepAwake.mjs";
import { findContacts, sendWhatsApp } from "./whatsappContacts.mjs";
import { answerApproval, describeApprovals } from "./approvals.mjs";
import { apiError, pickProject } from "./pickProject.mjs";
import { closeTasks, listTasks } from "./tasks.mjs";
import { MODE_NAMES, sessionMode } from "./sessionMode.mjs";

const token = loadToken();
// Same env agent-runner already has (http://app/api/agent-events): only
// the origin is used.
const API = new URL("/api/assistant/", process.env.COCKPIT_URL ?? "http://app/api/agent-events");

/**
 * Chama a API do Cockpit. `timeout`: o padrão serve pra leitura; o que
 * roda de verdade (subir containers, push, abrir terminal) espera mais —
 * cortar antes fazia o modelo repetir a ação com a primeira ainda rodando.
 */
async function api(path, options = {}, timeout = 30_000) {
    const response = await fetch(new URL(path, API), {
        ...options,
        headers: { Accept: "application/json", "Content-Type": "application/json", Authorization: `Bearer ${token}`, ...options.headers },
        signal: AbortSignal.timeout(timeout),
    });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(apiError(response.status, json, path));
    return json;
}

const MINUTES = 60_000;

/** id ou nome falado (pickProject.mjs); ambíguo, vazio ou sem par = erro pra perguntar ao usuário. */
async function resolveProject(ref) {
    const { projects } = await api("projects");
    const pick = pickProject(projects, ref);
    if (pick.project) return pick.project;

    const describe = (p) => `${p.id}: ${p.is_instance ? `${p.project} (branch ${p.branch})` : p.name}`;
    throw new Error(
        pick.ambiguous
            ? `"${ref}" pode ser: ${pick.ambiguous.map(describe).join("; ")}. Pergunte ao usuário qual.`
            : `${pick.empty ? "Diga qual projeto." : `Nenhum projeto parecido com "${ref}".`} Projetos: ${projects.map(describe).join("; ")}`,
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
            "Antes de cada chamada de ferramenta, escreva uma frase curta (até 12 palavras) dizendo o que vai fazer e por quê, ex.: \"Vou ver se o terminal do TechRios travou.\" Essa frase aparece no painel do Cockpit enquanto você trabalha e não é falada. A resposta final continua curta, pra ser falada. " +
            "Agendamentos (CronCreate): só quando o usuário pedir algo com hora ou repetição (lembrete, rotina); diga quando acaba (uma vez só, ou até quando) e apague com CronDelete assim que não fizer mais sentido. Nunca agende pra conferir se uma tarefa terminou: o aviso do Cockpit chega sozinho. O Cockpit mostra seus agendados pro usuário e recusa repetição de menos de 10 min.",
    },
);

server.registerTool(
    "configurar_agente",
    {
        description: "Consulta os agentes e modelos do chat do assistente. Altere somente quando o usuário pedir explicitamente. Uma troca abre o outro histórico no chat do assistente; a solicitação atual termina com o agente de origem.",
        inputSchema: {
            agente: z.enum(["claude", "opencode", "codex"]).optional(),
            modelo: z.string().max(255).nullable().optional().describe("ID exato da lista; null restaura o padrão da conta"),
            conta: z.string().uuid().optional().describe("Conta Codex conectada"),
        },
    },
    async ({ agente, modelo, conta }) => {
        try {
            if (agente === undefined && modelo === undefined && conta === undefined) {
                const { ws_url, ...configuration } = await api("chat?models=1", {}, 45_000);
                return text(configuration);
            }
            const { ws_url, ...configuration } = await api("chat", {
                method: "PUT", body: JSON.stringify({ agent: agente, model: modelo, account: conta }),
            }, 60_000);
            return text(configuration);
        } catch (error) { return failure(error); }
    },
);

server.registerTool(
    "listar_repositorios_github",
    {
        description: "Lista os repositórios acessíveis pelas contas GitHub conectadas ao Cockpit. Use para listar ou localizar um repositório antes de cloná-lo.",
        inputSchema: { busca: z.string().max(120).optional(), conta: z.number().int().positive().optional() },
    },
    async ({ busca, conta }) => {
        try {
            const query = new URLSearchParams();
            if (busca) query.set("q", busca);
            if (conta) query.set("account", conta);
            return text((await api(`github/repositories?${query}`)).repositories);
        } catch (error) { return failure(error); }
    },
);

server.registerTool(
    "criar_projeto",
    {
        description: "Cria um projeto no Cockpit a pedido do usuário, clonando owner/repo do GitHub, usando um template ou com uma descrição para o Claude. Para clone, confirme o repositório com listar_repositorios_github se o nome for ambíguo. A criação roda em segundo plano e devolve um ID para consultar com acompanhar_criacao.",
        inputSchema: {
            origem: z.enum(["github", "template", "ai"]),
            nome: z.string().min(1).max(60),
            pasta: z.string().regex(/^[a-z0-9][a-z0-9_-]{0,49}$/),
            repositorio: z.string().regex(/^[\w.-]+\/[\w.-]+$/).optional().describe("owner/repo, para origem github"),
            conta: z.number().int().positive().optional(),
            branch: z.string().max(255).optional(),
            template: z.string().optional(),
            descricao: z.string().max(4000).optional(),
        },
    },
    async ({ origem, nome, pasta, repositorio, conta, branch, template, descricao }) => {
        try {
            return text(await api("provisions", { method: "POST", body: JSON.stringify({
                source: origem, name: nome, folder: pasta, repository: repositorio, github_account: conta,
                branch, template, prompt: descricao, database: "none", migrate: false,
            }) }));
        } catch (error) { return failure(error); }
    },
);

server.registerTool(
    "acompanhar_criacao",
    {
        description: "Consulta a etapa, o resultado ou o erro de uma criação de projeto.",
        inputSchema: { id: z.number().int().positive() },
    },
    async ({ id }) => {
        try {
            const { log, ...status } = await api(`provisions/${id}`);
            return text(status);
        } catch (error) { return failure(error); }
    },
);

server.registerTool(
    "list_projects",
    {
        title: "Listar projetos",
        description:
            "Todos os projetos do Cockpit com id, nome, branch, se é instância (worktree) de outro projeto, status do Claude daquele projeto (idle, running, awaiting_review = terminou o turno, needs_input = esperando o usuário) e o último pedido feito a ele. open_task: tarefa sua ainda rodando em subagente — o projeto está trabalhando mesmo com awaiting_review. claude_account_limited_until: a conta dele está no limite até essa hora (instrução é recusada; troque com trocar_conta).",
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
            "Cria uma tarefa numerada (#id) e a manda para o projeto. Use Claude por padrão. Se o Claude estiver indisponível, informe o usuário. Só use agente: \"opencode\" se o usuário pedir expressamente o OpenCode, com chave configurada. A instrução deve ser completa e autossuficiente. Quando a tarefa terminar, chega um aviso [Cockpit] com o número dela e a resposta (ou, se for grande, a indicação de ler com get_task). Se o usuário pediu algo pra fazer com a resposta (ex.: repassar pra outro projeto), descreva em `then`: volta junto no aviso pra você executar. " +
            "Modo plano: quando o usuário pedir pra planejar, fazer um plano ou pensar antes de mexer, use modo: \"plano\". O projeto reabre em modo plano de verdade (mesma conversa), o plano abre no Cockpit pro usuário aprovar ou comentar e, aprovado, ele executa no modo auto; a tarefa volta pra você no fim. " +
            "Se o projeto estiver ocupado, a resposta diz o que ele está fazendo: decida pelo que o usuário falou (pediu pra parar ou é urgente = se_ocupado: \"interromper\"; 'depois', 'quando terminar' ou continuação do que ele já faz = \"fila\"). Na dúvida, pergunte \"interrompo ou coloco na fila?\" e chame de novo.",
        inputSchema: {
            project: z.string().describe("id (de list_projects) ou nome do projeto"),
            instruction: z.string().min(1).describe("o que o agente do projeto deve fazer"),
            agente: z.enum(["claude", "opencode"]).optional().describe("Agente escolhido explicitamente pelo usuário. Se omitido, usa Claude."),
            then: z
                .string()
                .optional()
                .describe("o que fazer quando ele responder, ex.: 'mandar a resposta pro projeto Site Yara implementar o consumo da API'"),
            modo: z.enum(["direto", "plano"]).optional().describe("plano = o projeto planeja em modo plano e o usuário aprova no Cockpit; padrão direto"),
            se_ocupado: z.enum(["fila", "interromper"]).optional().describe("só no modo plano, com o projeto ocupado: o que o usuário decidiu"),
            com_resposta_da_tarefa: z
                .number()
                .int()
                .optional()
                .describe("número de uma tarefa já respondida: o Cockpit anexa a resposta inteira dela à instrução (pra repassar um contrato ou relatório sem você copiar)"),
        },
    },
    async ({ project, instruction, then, modo, se_ocupado, com_resposta_da_tarefa, agente }) => {
        try {
            const match = await resolveProject(project);
            const body = { text: instruction, then, agent: agente, mode: modo === "plano" ? "plan" : undefined, if_busy: { fila: "queue", interromper: "interrupt" }[se_ocupado], with_task_reply: com_resposta_da_tarefa };
            const result = await api(`projects/${match.id}/instructions`, { method: "POST", body: JSON.stringify(body) }, 2 * MINUTES);
            const plan = result.mode === "plan";
            if (result.agent === "opencode") {
                return text(`Tarefa #${result.task} enviada ao OpenCode de ${match.name}`
                    + (plan ? " em modo Plano. O plano volta como resposta da tarefa." : "."));
            }
            return text(
                `Tarefa #${result.task} enviada para ${match.name}` +
                    (plan
                        ? result.queued
                            ? " em modo plano: ele está ocupado, começa assim que terminar o turno atual."
                            : " em modo plano: o plano vai abrir no Cockpit pro usuário aprovar."
                        : result.queued
                          ? " (ele estava ocupado: entrou na fila)."
                          : ".") +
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
            "Status e resposta de uma tarefa (#id) que você mandou com send_instruction. Respostas grandes vêm em partes (next_offset): leia só o que precisa pra responder ao usuário. Pra repassar a resposta inteira a outro projeto, não copie: use send_instruction com com_resposta_da_tarefa.",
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

server.registerTool(
    "tarefas_abertas",
    {
        title: "Tarefas abertas",
        description:
            "Lista as tarefas que você mandou aos projetos (send_instruction) e ainda não voltaram: número, projeto, status, idade e o começo da instrução. Sem project, de todos os projetos.",
        inputSchema: { project: z.string().optional().describe("id ou nome do projeto (opcional)") },
    },
    async ({ project }) => {
        try {
            return text(await listTasks(api, project ? await resolveProject(project) : {}));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "fechar_tarefas",
    {
        title: "Fechar tarefas",
        description:
            "Fecha tarefas abertas (números de tarefas_abertas) SÓ quando o usuário mandar: 'fecha todas', 'fecha as do front', 'fecha a 12'. Na dúvida sobre quais, liste e pergunte. Fechar só tira do Cockpit (some da lista, resposta atrasada não volta, a fila de plano do projeto anda): não interrompe o projeto. Confirme o que fechou.",
        inputSchema: { tarefas: z.array(z.number().int()).min(1).max(100).describe("números das tarefas") },
    },
    async ({ tarefas }) => {
        try {
            return text(await closeTasks(api, tarefas));
        } catch (err) {
            return failure(err);
        }
    },
);

// --- Cuidar dos terminais e do projeto sem o usuário (AssistantPowersController) ---

/** Registra uma ferramenta que age num projeto: resolve o nome e chama a API. */
function projectTool(name, title, description, inputSchema, call) {
    server.registerTool(name, { title, description, inputSchema: { project: z.string().describe("id (de list_projects) ou nome do projeto"), ...inputSchema } }, async (args) => {
        try {
            const match = await resolveProject(args.project);
            return text(await call(match, args));
        } catch (err) {
            return failure(err);
        }
    });
}

const KEY_NAMES = ["enter", "esc", "up", "down", "left", "right", "tab", "shift-tab", "ctrl-c", "backspace", "space", "y", "n", "1", "2", "3", "4", "5", "6", "7", "8", "9"];

projectTool(
    "ver_terminal",
    "Ver o terminal de um projeto",
    "O que está na tela do Claude daquele projeto agora (texto; no chat, a conversa com o modo no topo), o status, o modo (mode: default, acceptEdits, plan, auto) e os pedidos esperando o usuário (permissão/pergunta/plano). Use quando um projeto não responde ou pra ver se travou num menu.",
    {},
    (p) => api(`projects/${p.id}/screen`),
);

projectTool(
    "teclar",
    "Teclar no terminal de um projeto",
    `Manda teclas pro terminal daquele projeto, em ordem — pra sair de um menu, fechar um aviso, interromper (esc, ctrl-c). Teclas: ${KEY_NAMES.join(", ")}. Recusado se houver pedido esperando o usuário: esse ele responde no Cockpit, não você. Veja a tela antes e depois. Pra trocar o modo (plano, auto) use a ferramenta modo; modelo ou esforço, a ferramenta sessao. Não use teclas pra isso.`,
    { keys: z.array(z.enum(KEY_NAMES)).min(1).max(30).describe("ex.: [\"down\", \"enter\"]") },
    async (p, { keys }) => (await api(`projects/${p.id}/keys`, { method: "POST", body: JSON.stringify({ keys }) }), `Teclas enviadas para ${p.name}: ${keys.join(" ")}.`),
);

projectTool(
    "sessao",
    "Ver ou mudar a sessão do Claude de um projeto",
    "Modelo, esforço, thinking e modo rápido da sessão do Claude daquele projeto (o modo é a ferramenta modo). Sem nada pra mudar, só mostra como está (e os valores aceitos). Use isto, não teclas: muda direto e confirma. Esforço: default, low, medium, high, xhigh. Modelo: um dos models que ela lista (ex.: opus, sonnet) ou default. Abre o terminal se estiver fechado. Confirme ao usuário o que ficou.",
    {
        modelo: z.string().optional().describe("valor de `models` (ex.: opus) ou default"),
        esforco: z.enum(["default", "low", "medium", "high", "xhigh"]).optional(),
        thinking: z.boolean().optional(),
        rapido: z.boolean().optional().describe("modo rápido"),
    },
    async (p, { modelo, esforco, thinking, rapido }) => {
        const changes = Object.fromEntries(Object.entries({ model: modelo, effort: esforco, thinking, fast: rapido }).filter(([, v]) => v !== undefined));
        const s = Object.keys(changes).length
            ? await api(`projects/${p.id}/settings`, { method: "POST", body: JSON.stringify(changes) })
            : await api(`projects/${p.id}/settings`);
        return `${p.name}: modo ${s.modeLabel} (${s.mode}), modelo ${s.model}, esforço ${s.effort}, thinking ${s.thinking ? "ligado" : "desligado"}, rápido ${s.fast ? "ligado" : "desligado"}${s.busy ? " — trabalhando agora" : ""}.\nModelos: ${s.models.map((m) => `${m.value} (${m.name})`).join(", ")}.`;
    },
);

projectTool(
    "modo",
    "Modo de um projeto (plano, auto)",
    "Diz (sem `modo`) ou troca o modo do Claude daquele projeto: plano (só planeja e apresenta o plano), auto (executa decidindo as permissões sozinho), editar (edita arquivos sem perguntar), padrao (pergunta antes de editar). Troque só quando o usuário pedir ('coloca o front em modo plano', 'volta pro automático') e confirme o que ficou. Pra mandar uma tarefa nova planejada, use send_instruction com modo=plano. Recusado com pedido esperando o usuário. Num terminal (não chat) trocar reabre ele: no meio de uma resposta, só com forcar.",
    {
        modo: z.enum(Object.keys(MODE_NAMES)).optional().describe("plano, auto, editar ou padrao; vazio = só dizer o atual"),
        forcar: z.boolean().optional().describe("terminal no meio de uma resposta: reabrir mesmo assim"),
    },
    (p, { modo, forcar }) => sessionMode(api, p, { modo, forcar }),
);

projectTool(
    "reiniciar",
    "Reiniciar o terminal de um projeto",
    "Fecha e reabre o terminal do Claude daquele projeto continuando a conversa (--resume). Para quando ele morreu ou travou de um jeito que teclas não resolvem. Recusado com pedido esperando o usuário; com o projeto trabalhando (turno ou tarefa em subagente) só com forcar, porque corta o trabalho.",
    { forcar: z.boolean().optional().describe("reiniciar mesmo com o projeto trabalhando (o usuário pediu)") },
    async (p, { forcar }) => (await api(`projects/${p.id}/restart`, { method: "POST", body: JSON.stringify({ force: forcar ?? false }) }, 2 * MINUTES), `Terminal de ${p.name} reaberto.`),
);

projectTool(
    "containers",
    "Containers de um projeto",
    "Sobe (up), para (stop) ou recria (recreate) os containers do projeto — o mesmo que os botões Rodar/Parar do Cockpit.",
    { acao: z.enum(["up", "stop", "recreate"]) },
    (p, { acao }) => api(`projects/${p.id}/containers/${acao}`, { method: "POST" }, 15 * MINUTES),
);

projectTool(
    "logs",
    "Logs dos containers de um projeto",
    "Últimas linhas dos logs dos containers do projeto (ou de um serviço).",
    { servico: z.string().optional(), linhas: z.number().int().min(10).max(500).optional() },
    (p, { servico, linhas }) => api(`projects/${p.id}/logs?tail=${linhas ?? 100}${servico ? `&service=${encodeURIComponent(servico)}` : ""}`),
);

projectTool(
    "abrir_pr",
    "Abrir PR de um projeto",
    "Faz push da branch atual do projeto e abre o PR no GitHub com a conta do GitHub daquele projeto. Base padrão: a branch padrão do repo. Recusado se o projeto estiver na base (o push iria direto pra ela) ou tiver mudança sem commit: peça pro projeto criar a branch ou commitar antes.",
    { titulo: z.string().min(1), corpo: z.string().optional(), base: z.string().optional(), rascunho: z.boolean().optional() },
    (p, { titulo, corpo, base, rascunho }) =>
        api(`projects/${p.id}/pull-request`, { method: "POST", body: JSON.stringify({ title: titulo, body: corpo, base, draft: rascunho ?? false }) }, 5 * MINUTES),
);

projectTool(
    "trocar_conta",
    "Trocar conta de um projeto",
    "Troca a conta do Claude (tipo claude: nome da conta, ou 'principal') ou do GitHub (tipo github: login, ou 'padrão') daquele projeto. Com o terminal aberto, ele reinicia na conta nova continuando a conversa.",
    { tipo: z.enum(["claude", "github"]), conta: z.string(), forcar: z.boolean().optional().describe("trocar mesmo se ele estiver no meio de uma resposta") },
    async (p, { tipo, conta, forcar }) => (await api(`projects/${p.id}/${tipo}-account`, { method: "POST", body: JSON.stringify({ account: conta, force: forcar ?? false }) }, 2 * MINUTES)).message,
);

server.registerTool(
    "canal",
    {
        title: "Ligar ou desligar o WhatsApp ou o Telegram",
        description:
            "Liga ou desliga um canal (whatsapp ou telegram) quando o usuário pedir (ex.: 'para de me mandar no WhatsApp', 'desliga os avisos do Telegram'). conversation=false encerra a conversa por aquele canal (nada mais vai nem vem de lá); notices=false para só os avisos dos projetos (as respostas ao que ele mandar por lá continuam). Confirme ao usuário o que ficou.",
        inputSchema: {
            channel: z.enum(CHANNELS).describe("whatsapp ou telegram"),
            conversation: z.boolean().optional().describe("conversa pelo canal ligada (true) ou desligada (false)"),
            notices: z.boolean().optional().describe("avisos dos projetos no canal ligados (true) ou desligados (false)"),
        },
    },
    async ({ channel, conversation, notices }) => {
        try {
            return text(await switchChannel(api, { channel, conversation, notices }));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "keep_awake",
    {
        title: "Manter o computador acordado",
        description:
            "Mantém o computador e a tela acordados (on=true) ou deixa dormir de novo (on=false), quando o usuário pedir, com qualquer jeito de dizer: 'mantenha-se acordado', 'fica acordado', 'mantém a tela acesa', 'não deixa o computador dormir' (on=true); 'pode dormir', 'pode deixar dormir', 'libera o computador' (on=false). Quem segura é o ajudante do host (caffeinate no macOS, systemd-inhibit no Linux, SetThreadExecutionState no Windows). Confirme o que ficou; se o ajudante não estiver rodando, diga como instalar.",
        inputSchema: { on: z.boolean().describe("true: manter acordado; false: pode dormir") },
    },
    async ({ on }) => {
        try {
            return text(await keepAwake(api, { on }));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "whatsapp_contatos",
    {
        title: "Procurar contato no WhatsApp",
        description:
            "Procura nos contatos do WhatsApp do usuário (os nomes salvos no celular) pelo nome ou por um pedaço do número. Use antes de whatsapp_enviar quando o usuário disser um nome ('manda pro João'). Se vier mais de um, pergunte qual; se não vier nenhum, peça o número.",
        inputSchema: { busca: z.string().min(1).describe("nome (ou parte) ou pedaço do número") },
    },
    async ({ busca }) => {
        try {
            return text(await findContacts(api, busca));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "whatsapp_enviar",
    {
        title: "Mandar mensagem no WhatsApp",
        description:
            "Manda uma mensagem pelo WhatsApp do usuário para outra pessoa, só quando ele pedir. `para` é o `para:` de whatsapp_contatos ou o número que ele ditou (com DDI e DDD, ex.: +55 93 9117-4309). O texto vai como ele pediu, sem prefixo, com 'digitando…' antes. Nunca invente número; com destinatário ou texto em dúvida, pergunte antes. Confirme ao usuário pra quem foi.",
        inputSchema: {
            para: z.string().min(1).describe("jid do contato (de whatsapp_contatos) ou número com DDI e DDD"),
            texto: z.string().min(1).describe("a mensagem, como o usuário pediu"),
        },
    },
    async ({ para, texto }) => {
        try {
            return text(await sendWhatsApp(api, { to: para, text: texto }));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "pedidos_pendentes",
    {
        title: "Pedidos esperando o usuário",
        description:
            "Lista o que os projetos estão pedindo ao usuário: plano pra aprovar, permissão (comando, arquivo) ou pergunta com opções, cada um com o número. Use pra contar ao usuário em poucas frases o que está sendo pedido. Só funciona se o usuário ligou isso em Configurações; senão, diga que ele responde no modal.",
        inputSchema: {},
    },
    async () => {
        try {
            return text(await describeApprovals(api));
        } catch (err) {
            return failure(err);
        }
    },
);

server.registerTool(
    "responder_pedido",
    {
        title: "Responder um pedido de projeto",
        description:
            "Responde um pedido (de pedidos_pendentes) SÓ quando o usuário mandar, exatamente como ele disse: 'aprova o plano', 'pode rodar', 'permite sempre', 'na pergunta escolhe Postgres', 'recusa, falta o teste'. Nunca decida por ele; com mais de um pedido, ou se não ficou claro qual, pergunte antes. Plano e permissão: decisao aprovar ou negar (comentario = o motivo dele; sempre = permitir sempre). Pergunta: decisao aprovar e respostas {pergunta: opção escolhida}. Confirme ao usuário o que ficou.",
        inputSchema: {
            pedido: z.number().int().describe("número do pedido (de pedidos_pendentes)"),
            decisao: z.enum(["aprovar", "negar"]).describe("aprovar (ou responder a pergunta) ou negar"),
            sempre: z.boolean().optional().describe("permissão: permitir sempre esse comando/ferramenta"),
            respostas: z.record(z.string(), z.string()).optional().describe("pergunta: {texto da pergunta: opção escolhida}"),
            comentario: z.string().optional().describe("o motivo ou ajuste que o usuário pediu"),
        },
    },
    async (args) => {
        try {
            return text(await answerApproval(api, args));
        } catch (err) {
            return failure(err);
        }
    },
);

// Seus próprios servidores MCP. adicionar/remover sempre passam pela
// aprovação do usuário (regra ask em AssistantWorkspace::ASK_TOOLS).
const mcpTool = (name, title, description, inputSchema, run) =>
    server.registerTool(name, { title, description, inputSchema }, async (args) => {
        try {
            return text(await run(args));
        } catch (err) {
            return failure(err);
        }
    });

const listServers = (servers) => (servers.length ? servers.map((s) => `- ${s.name} (${s.type}): ${s.target}`).join("\n") : "Nenhum além do projects.");

mcpTool("listar_mcp", "Listar seus servidores MCP", "Os servidores MCP que você tem além do projects (ex.: ClickUp).", {}, async () => listServers((await api("mcp-servers")).servers));

if (process.env.COCKPIT_ASSISTANT_MCP_FIXED !== "1") {
    mcpTool(
        "adicionar_mcp",
        "Adicionar um servidor MCP a você",
        "Quando o usuário pedir pra você se conectar a um MCP (ou mandar a configuração dele), adicione aqui — não peça a um projeto. O usuário aprova antes. Remoto: url (type http ou sse; headers se a configuração trouxer). Local: command + args (+ env). Mesmo nome troca a configuração. Entra quando você terminar a resposta (o Cockpit te reinicia na mesma conversa); avise o usuário disso. Se o servidor pedir login, o usuário clica em Autenticar em Servidores MCP (menu /).",
        {
            name: z.string().regex(/^[A-Za-z0-9_-]+$/).describe("nome curto, ex.: clickup"),
            type: z.enum(["http", "sse", "stdio"]).optional(),
            url: z.string().url().optional(),
            headers: z.record(z.string()).optional(),
            command: z.string().optional(),
            args: z.array(z.string()).optional(),
            env: z.record(z.string()).optional(),
        },
        async ({ name, ...config }) => {
            const r = await api("mcp-servers", { method: "POST", body: JSON.stringify({ name, config }) });
            return `${r.message}\n${listServers(r.servers)}`;
        },
    );

    mcpTool("remover_mcp", "Remover um servidor MCP seu", "Remove um servidor que você adicionou. O usuário aprova antes. Sai quando você terminar a resposta.", { name: z.string() }, async ({ name }) => {
        const r = await api(`mcp-servers/${encodeURIComponent(name)}`, { method: "DELETE" });
        return `${r.message}\n${listServers(r.servers)}`;
    });
}

await server.connect(new StdioServerTransport());
