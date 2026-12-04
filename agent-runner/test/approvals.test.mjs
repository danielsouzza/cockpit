// Ferramentas pedidos_pendentes e responder_pedido do MCP do assistente:
// ele conta o pedido ao usuário e responde quando o usuário manda.
// O Cockpit (api) aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { answerApproval, describeApprovals } from "../src/mcp/approvals.mjs";

const plan = { id: 7, kind: "plan", project: { name: "Mentor" }, payload: { tool_input: { plan: "# Login social\n- passo 1" } } };
const permission = {
    id: 8,
    kind: "permission",
    tool_name: "Bash",
    project: { name: "Mentor" },
    payload: { tool_input: { command: "composer test" }, permission_suggestions: [{ type: "addRules", rules: [{ toolName: "Bash", ruleContent: "composer test" }] }] },
};
const question = {
    id: 9,
    kind: "question",
    project: { name: "Rios" },
    payload: { tool_input: { questions: [{ question: "Qual banco?", options: [{ label: "Postgres" }, { label: "MySQL" }], multiSelect: false }] } },
};

const fakeApi = (reply) => {
    const calls = [];
    const api = async (path, options = {}) => {
        calls.push({ path, method: options.method ?? "GET", body: options.body ? JSON.parse(options.body) : null });
        if (reply instanceof Error) throw reply;
        return reply;
    };
    return { api, calls };
};

test("lista cada tipo de um jeito que dá pra contar ao usuário", async () => {
    const { api, calls } = fakeApi({ approvals: [plan, permission, question] });

    const text = await describeApprovals(api);

    assert.deepEqual(calls, [{ path: "approvals", method: "GET", body: null }]);
    assert.equal(
        text,
        [
            "Pedido #7 · Mentor · plano pra aprovar:\n# Login social\n- passo 1",
            "Pedido #8 · Mentor · permissão: Bash: composer test (dá pra permitir sempre: Bash(composer test))",
            "Pedido #9 · Rios · pergunta:\n- Qual banco? Opções: Postgres | MySQL",
        ].join("\n\n"),
    );
});

test("nenhum pendente", async () => {
    const { api } = fakeApi({ approvals: [] });
    assert.equal(await describeApprovals(api), "Nenhum pedido esperando o usuário.");
});

test("permissão de arquivo e de ferramenta sem detalhe", async () => {
    const { api } = fakeApi({ approvals: [
        { id: 1, kind: "permission", tool_name: "Edit", project: { name: "A" }, payload: { tool_input: { file_path: "/x/app.php" } } },
        { id: 2, kind: "permission", tool_name: "WebFetch", project: { name: "A" }, payload: { tool_input: {} } },
    ] });
    assert.equal(await describeApprovals(api), "Pedido #1 · A · permissão: Edit: /x/app.php\n\nPedido #2 · A · permissão: WebFetch");
});

test("responder: aprovar, negar com comentário, permitir sempre e responder pergunta", async () => {
    const { api, calls } = fakeApi({ result: "Plano aprovado: o projeto Mentor vai reabrir no modo auto e executar." });

    assert.equal(await answerApproval(api, { pedido: 7, decisao: "aprovar" }), "Plano aprovado: o projeto Mentor vai reabrir no modo auto e executar.");
    await answerApproval(api, { pedido: 7, decisao: "negar", comentario: "falta o teste" });
    await answerApproval(api, { pedido: 8, decisao: "aprovar", sempre: true });
    await answerApproval(api, { pedido: 9, decisao: "aprovar", respostas: { "Qual banco?": "Postgres" } });

    assert.deepEqual(calls, [
        { path: "approvals/7/answer", method: "POST", body: { decision: "allow" } },
        { path: "approvals/7/answer", method: "POST", body: { decision: "deny", message: "falta o teste" } },
        { path: "approvals/8/answer", method: "POST", body: { decision: "allow", suggestion: 0 } },
        { path: "approvals/9/answer", method: "POST", body: { decision: "allow", answers: { "Qual banco?": "Postgres" } } },
    ]);
});

test("chave desligada (o Cockpit recusa): o erro sobe", async () => {
    const { api } = fakeApi(new Error("Responder pedidos pelo assistente está desligado em Configurações → Assistente."));
    await assert.rejects(answerApproval(api, { pedido: 7, decisao: "aprovar" }), /desligado em Configurações/);
});

test("pergunta de múltipla escolha avisa que pode mais de uma", async () => {
    const { api } = fakeApi({ approvals: [{ id: 3, kind: "question", project: { name: "A" }, payload: { tool_input: { questions: [{ question: "Quais testes?", options: [{ label: "Unit" }, { label: "E2E" }], multiSelect: true }] } } }] });
    assert.equal(await describeApprovals(api), "Pedido #3 · A · pergunta:\n- Quais testes? Opções: Unit | E2E (pode mais de uma)");
});
