// Ferramentas `tarefas_abertas` e `fechar_tarefas` do MCP do assistente:
// listar o que ele mandou aos projetos e fechar o que o usuário mandar.
// O Cockpit (api) aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { closeTasks, listTasks } from "../src/mcp/tasks.mjs";

const fakeApi = (reply) => {
    const calls = [];
    const api = async (path, options = {}) => {
        calls.push({ path, method: options.method ?? "GET", body: options.body ? JSON.parse(options.body) : undefined });
        if (reply instanceof Error) throw reply;
        return reply;
    };
    return { api, calls };
};

const NOW = new Date("2026-12-03T15:00:00Z");

test("lista uma linha por tarefa, com projeto, status, idade e a instrução", async () => {
    const { api, calls } = fakeApi({
        tasks: [
            { id: 12, project: "Mentor Front", status: "pending", mode: null, created_at: "2026-12-01T15:00:00Z", instruction: "corrige o login\ne o cadastro" },
            { id: 35, project: "TechRios", status: "planning", mode: "plan", created_at: "2026-12-03T12:00:00Z", instruction: "planeja o PIX" },
            { id: 70, project: "CRM", status: "queued", mode: "plan", created_at: "2026-12-03T14:59:30Z", instruction: "x" },
        ],
    });

    const text = await listTasks(api, {}, NOW);

    assert.deepEqual(calls, [{ path: "tasks", method: "GET", body: undefined }]);
    assert.equal(
        text,
        [
            "3 tarefas abertas:",
            '#12 · Mentor Front · pendente · há 2 dias · "corrige o login e o cadastro"',
            '#35 · TechRios · planejando · há 3 horas · "planeja o PIX"',
            '#70 · CRM · na fila (plano) · agora há pouco · "x"',
        ].join("\n"),
    );
});

test("os outros status e o singular", async () => {
    const { api } = fakeApi({
        tasks: [{ id: 5, project: "A", status: "approved", mode: "plan", created_at: "2026-12-03T14:00:00Z", instruction: "y" }],
    });
    assert.equal(await listTasks(api, {}, NOW), '1 tarefa aberta:\n#5 · A · plano aprovado · há 1 hora · "y"');

    const { api: api2 } = fakeApi({
        tasks: [{ id: 6, project: "A", status: "executing", mode: "plan", created_at: "2026-12-03T14:58:00Z", instruction: "z" }],
    });
    assert.equal(await listTasks(api2, {}, NOW), '1 tarefa aberta:\n#6 · A · executando · há 2 minutos · "z"');
});

test("bordas da idade: 24h é 1 dia, 60 min é 1 hora", async () => {
    const { api } = fakeApi({
        tasks: [
            { id: 1, project: "A", status: "pending", created_at: "2026-12-02T15:00:00Z", instruction: "a" },
            { id: 2, project: "A", status: "pending", created_at: "2026-12-03T14:00:00Z", instruction: "b" },
        ],
    });
    assert.equal(await listTasks(api, {}, NOW), '2 tarefas abertas:\n#1 · A · pendente · há 1 dia · "a"\n#2 · A · pendente · há 1 hora · "b"');
});

test("filtro por projeto e nenhuma aberta", async () => {
    const { api, calls } = fakeApi({ tasks: [] });

    assert.equal(await listTasks(api, { id: 4, name: "Mentor Front" }, NOW), "Nenhuma tarefa aberta de Mentor Front.");
    assert.equal(calls[0].path, "tasks?project=4");
    assert.equal(await listTasks(api, {}, NOW), "Nenhuma tarefa aberta.");
});

test("fechar: diz o que fechou, o que já estava fechado e o que não existe", async () => {
    const { api, calls } = fakeApi({ closed: [12, 13], already: [5], missing: [99] });

    assert.equal(await closeTasks(api, [12, 13, 5, 99]), "Fechei #12, #13. Já estavam fechadas: #5. Não existem: #99.");
    assert.deepEqual(calls, [{ path: "tasks/close", method: "POST", body: { ids: [12, 13, 5, 99] } }]);
});

test("fechar: só o que aconteceu entra na frase", async () => {
    assert.equal(await closeTasks(fakeApi({ closed: [1], already: [], missing: [] }).api, [1]), "Fechei #1.");
    assert.equal(await closeTasks(fakeApi({ closed: [], already: [2], missing: [] }).api, [2]), "Nenhuma fechada agora. Já estavam fechadas: #2.");
    assert.equal(await closeTasks(fakeApi({ closed: [], already: [], missing: [3] }).api, [3]), "Nenhuma fechada agora. Não existem: #3.");
});

test("erro do Cockpit sobe", async () => {
    await assert.rejects(listTasks(fakeApi(new Error("Cockpit respondeu HTTP 500")).api, {}, NOW), /HTTP 500/);
    await assert.rejects(closeTasks(fakeApi(new Error("ids: 1 a 100")).api, [1]), /1 a 100/);
});
