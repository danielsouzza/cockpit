// Ferramenta `modo` do MCP do assistente: ler e trocar o modo de um
// projeto (no chat não há rodapé pra conferir). O Cockpit (api) é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { MODE_NAMES, sessionMode } from "../src/mcp/sessionMode.mjs";

const fakeApi = (reply) => {
    const calls = [];
    const api = async (path, options = {}) => {
        calls.push({ path, method: options.method ?? "GET", body: options.body ? JSON.parse(options.body) : undefined });
        if (reply instanceof Error) throw reply;
        return reply;
    };
    return { api, calls };
};
const project = { id: 3, name: "Mentor Front" };

test("nomes que o assistente usa", () => {
    assert.deepEqual(MODE_NAMES, { padrao: "default", editar: "acceptEdits", plano: "plan", auto: "auto" });
});

test("sem modo: diz o modo atual", async () => {
    const { api, calls } = fakeApi({ mode: "plan", live: true });

    assert.equal(await sessionMode(api, project, {}), "Mentor Front está no modo plano.");
    assert.deepEqual(calls, [{ path: "projects/3/mode", method: "GET", body: undefined }]);
});

test("sem processo aberto: diz o modo em que ele vai abrir", async () => {
    const { api } = fakeApi({ mode: "auto", live: false });

    assert.equal(await sessionMode(api, project, {}), "Mentor Front está fechado; abre no modo auto.");
});

test("troca e confirma o que ficou", async () => {
    const { api, calls } = fakeApi({ mode: "auto", restarted: false });

    assert.equal(await sessionMode(api, project, { modo: "auto" }), "Pronto: Mentor Front agora está no modo auto.");
    assert.deepEqual(calls, [{ path: "projects/3/mode", method: "POST", body: { mode: "auto", force: false } }]);
});

test("forcar vai junto; terminal reaberto é dito", async () => {
    const { api, calls } = fakeApi({ mode: "acceptEdits", restarted: true });

    assert.equal(
        await sessionMode(api, project, { modo: "editar", forcar: true }),
        "Pronto: Mentor Front agora está no modo editar arquivos sem perguntar (o terminal foi reaberto, continuando a conversa).",
    );
    assert.deepEqual(calls[0].body, { mode: "acceptEdits", force: true });
});

test("o CLI aplicou outro modo: diz o que de fato ficou", async () => {
    const { api } = fakeApi({ mode: "default", restarted: false });

    assert.equal(await sessionMode(api, project, { modo: "auto" }), "Pedi o modo auto, mas Mentor Front ficou no modo padrão (pergunta antes de editar).");
});

test("erro do Cockpit sobe (pedido pendente, trabalhando)", async () => {
    const { api } = fakeApi(new Error("O Mentor Front está esperando uma decisão do usuário."));

    await assert.rejects(sessionMode(api, project, { modo: "plano" }), /esperando uma decisão/);
});
