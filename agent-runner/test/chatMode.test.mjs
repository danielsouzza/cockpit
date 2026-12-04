// Modo da sessão em chat: sem o rodapé do terminal, o modo em vigor fica
// no state, aparece na "tela" do assistente, sobrevive ao rewind e é
// avisado ao Cockpit. O `query` do SDK aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { CHAT_MODES, changeMode, handOverClients, modeLine, nextMode, planApprovedToAuto, recordMode } from "../src/chatMode.mjs";

function fakeEntry({ mode = "default", applied } = {}) {
    const calls = { set: [], patches: [], reported: [] };
    const entry = {
        key: "7",
        state: { permissionMode: mode },
        spawnArgs: { permissionMode: mode, onMode: (id, m) => calls.reported.push([id, m]) },
        clients: new Set(["ws1"]),
        query: {
            setPermissionMode: async (m) => (calls.set.push(m), applied === undefined ? { mode: m } : applied),
        },
    };
    const patchState = (e, patch) => (calls.patches.push(patch), Object.assign(e.state, patch));
    return { entry, calls, patchState };
}

test("os modos que se trocam no chat, na ordem do shift-tab", () => {
    assert.deepEqual(CHAT_MODES, ["default", "acceptEdits", "plan", "auto"]);
    assert.equal(nextMode("default"), "acceptEdits");
    assert.equal(nextMode("plan"), "auto");
    assert.equal(nextMode("auto"), "default");
    assert.equal(nextMode("bypassPermissions"), "default");
});

test("troca: pede ao CLI, guarda no state e no spawnArgs (rewind) e avisa o Cockpit", async () => {
    const { entry, calls, patchState } = fakeEntry();

    assert.equal(await changeMode(entry, "plan", patchState), "plan");

    assert.deepEqual(calls.set, ["plan"]);
    assert.equal(entry.state.permissionMode, "plan");
    assert.equal(entry.spawnArgs.permissionMode, "plan");
    assert.deepEqual(calls.reported, [["7", "plan"]]);
});

test("guarda o modo que o CLI aplicou, não o pedido", async () => {
    const { entry, calls, patchState } = fakeEntry({ applied: { mode: "default" } });

    assert.equal(await changeMode(entry, "auto", patchState), "default");
    assert.equal(entry.state.permissionMode, "default");
    assert.deepEqual(calls.reported, []);
});

test("CLI que não diz o modo: fica o pedido", async () => {
    const { entry, patchState } = fakeEntry({ applied: null });

    assert.equal(await changeMode(entry, "auto", patchState), "auto");
    assert.equal(entry.spawnArgs.permissionMode, "auto");
});

test("modo desconhecido é recusado sem falar com o CLI", async () => {
    const { entry, calls, patchState } = fakeEntry();

    await assert.rejects(changeMode(entry, "bypassPermissions", patchState), (err) => err.status === 422 && /Modo inválido/.test(err.message));
    assert.deepEqual(calls.set, []);
});

test("CLI que recusa a troca: o erro sobe e nada muda", async () => {
    const { entry, calls, patchState } = fakeEntry();
    entry.query.setPermissionMode = async () => {
        throw new Error("refused");
    };

    await assert.rejects(changeMode(entry, "plan", patchState), /refused/);
    assert.equal(entry.state.permissionMode, "default");
    assert.deepEqual(calls.reported, []);
});

test("o CLI mudou de modo sozinho (ex.: saiu do plano): registra e avisa só se mudou", () => {
    const { entry, calls, patchState } = fakeEntry({ mode: "plan" });

    recordMode(entry, "plan", patchState);
    recordMode(entry, undefined, patchState);
    assert.deepEqual(calls.reported, []);
    assert.deepEqual(calls.patches, []);

    recordMode(entry, "default", patchState);
    assert.equal(entry.state.permissionMode, "default");
    assert.equal(entry.spawnArgs.permissionMode, "default");
    assert.deepEqual(calls.reported, [["7", "default"]]);
});

test("linha do modo na tela do assistente", () => {
    assert.equal(modeLine("auto"), "Modo: auto");
    assert.equal(modeLine("plan"), "Modo: plano");
    assert.equal(modeLine("acceptEdits"), "Modo: editar arquivos sem perguntar");
    assert.equal(modeLine("default"), "Modo: padrão (pergunta antes de editar)");
    assert.equal(modeLine("dontAsk"), "Modo: dontAsk");
});

test("plano aprovado na tela do chat: quando o ExitPlanMode termina, a sessão vai pro auto", async () => {
    const { entry, calls, patchState } = fakeEntry({ mode: "plan" });
    entry.planToAuto = "toolu_1";
    const result = (id) => ({ type: "user", message: { content: [{ type: "tool_result", tool_use_id: id }] } });

    assert.equal(await planApprovedToAuto(entry, result("toolu_outro"), patchState), false);
    assert.equal(await planApprovedToAuto(entry, { type: "assistant", message: { content: [] } }, patchState), false);
    assert.deepEqual(calls.set, []);

    assert.equal(await planApprovedToAuto(entry, result("toolu_1"), patchState), true);
    assert.deepEqual(calls.set, ["auto"]);
    assert.equal(entry.planToAuto, null);
    assert.equal(entry.state.permissionMode, "auto");

    assert.equal(await planApprovedToAuto(entry, result("toolu_1"), patchState), false);
    // sem plano aprovado esperando, nem um tool_result sem id troca o modo
    delete entry.planToAuto;
    assert.equal(await planApprovedToAuto(entry, { type: "user", message: { content: [{ type: "tool_result" }] } }, patchState), false);
    assert.deepEqual(calls.set, ["auto"]);
});

test("reabrir por fora (plano/auto do assistente): os clientes passam pro processo novo, sem 'encerrado'", () => {
    const { entry } = fakeEntry();

    const clients = handOverClients(entry);

    assert.equal(entry.restarting, true);
    assert.equal(clients, entry.clients);
    assert.equal(handOverClients(undefined), undefined);
});
