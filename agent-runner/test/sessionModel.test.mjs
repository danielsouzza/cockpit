// Modelo da sessão (o do assistente vem de Configurações): no terminal vai
// como --model; no chat troca na hora pelo SDK e o rewind mantém.
import assert from "node:assert/strict";
import { test } from "node:test";
import { changeModel, listModels } from "../src/chatModel.mjs";
import { claudeArgs } from "../src/ptyRegistry.mjs";

test("terminal: --model quando vier; sem modelo, o padrão da conta", () => {
    const base = { initialPrompt: "oi", resumeSessionId: "s1", permissionMode: "plan", cockpitMcp: "{}" };

    assert.deepEqual(claudeArgs({ ...base, model: "sonnet" }), ["oi", "--resume", "s1", "--permission-mode", "plan", "--model", "sonnet", "--mcp-config", "{}", "--allowedTools", "mcp__cockpit"]);
    assert.deepEqual(claudeArgs({ ...base, model: null }), ["oi", "--resume", "s1", "--permission-mode", "plan", "--mcp-config", "{}", "--allowedTools", "mcp__cockpit"]);
    assert.deepEqual(claudeArgs({ model: "haiku" }), ["--model", "haiku"]);
});

function fakeEntry() {
    const calls = [];
    const entry = { state: { model: "claude-opus-5-5" }, spawnArgs: { model: undefined }, query: { setModel: async (m) => calls.push(m) } };
    const patchState = (e, patch) => Object.assign(e.state, patch);
    return { entry, calls, patchState };
}

test("chat: troca pelo SDK, guarda no state e no spawnArgs (rewind/resume)", async () => {
    const { entry, calls, patchState } = fakeEntry();

    assert.equal(await changeModel(entry, "sonnet", patchState), "sonnet");

    assert.deepEqual(calls, ["sonnet"]);
    assert.equal(entry.state.model, "sonnet");
    assert.equal(entry.spawnArgs.model, "sonnet");
});

test("chat: vazio volta pro padrão da conta", async () => {
    const { entry, calls, patchState } = fakeEntry();
    entry.spawnArgs.model = "opus";

    assert.equal(await changeModel(entry, "", patchState), null);

    assert.deepEqual(calls, [undefined]);
    assert.equal(entry.state.model, null);
    assert.equal(entry.spawnArgs.model, undefined);
});

test("chat: SDK recusou, nada muda", async () => {
    const { entry, patchState } = fakeEntry();
    entry.query.setModel = async () => {
        throw new Error("modelo desconhecido");
    };

    await assert.rejects(changeModel(entry, "xpto", patchState), /desconhecido/);
    assert.equal(entry.state.model, "claude-opus-5-5");
    assert.equal(entry.spawnArgs.model, undefined);
});

test("lista de modelos que o Claude Code ofereceu à conta (init.models)", () => {
    const models = [{ value: "sonnet", resolvedModel: "claude-sonnet-5-5", displayName: "Sonnet 5.5", description: "x", supportsEffort: true }];

    assert.deepEqual(listModels({ state: { ready: true, models } }), [{ value: "sonnet", resolvedModel: "claude-sonnet-5-5", displayName: "Sonnet 5.5", description: "x" }]);
    assert.equal(listModels({ state: { ready: false, models: [] } }), null);
    assert.equal(listModels({ state: { ready: true, models: [] } }), null);
    assert.equal(listModels(undefined), null);
});
