// Ferramenta `keep_awake` do MCP do assistente: "mantém a tela acesa",
// "pode deixar dormir". O Cockpit (api) aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { keepAwake } from "../src/mcp/keepAwake.mjs";

const fakeApi = (status) => {
    const calls = [];
    return { calls, api: async (path, options) => (calls.push({ path, method: options.method, body: JSON.parse(options.body) }), status) };
};

test("liga: manda o pedido e confirma com o comando do sistema", async () => {
    const { api, calls } = fakeApi({ helper: "running", wanted: true, active: true, supported: true, os: "macos", command: "caffeinate -dims" });

    const reply = await keepAwake(api, { on: true });

    assert.deepEqual(calls, [{ path: "keep-awake", method: "POST", body: { on: true } }]);
    assert.equal(reply, "Computador e tela vão ficar acordados (caffeinate -dims, macos).");
});

test("desliga", async () => {
    const { api } = fakeApi({ helper: "running", wanted: false, active: false, supported: true, os: "macos", command: "caffeinate -dims" });
    assert.equal(await keepAwake(api, { on: false }), "Pronto: o computador pode dormir de novo.");
});

test("ajudante do host fora: diz como instalar, sem fingir que ligou", async () => {
    const { api } = fakeApi({ helper: "offline", wanted: true, active: false });
    assert.equal(
        await keepAwake(api, { on: true }),
        "Pedido guardado, mas o ajudante do host não está rodando: no terminal do computador, rode bin/cockpit awake install (na pasta do Cockpit).",
    );
});

test("sistema sem comando suportado: avisa", async () => {
    const { api } = fakeApi({ helper: "running", wanted: true, active: false, supported: false, os: "linux", command: "" });
    assert.equal(await keepAwake(api, { on: true }), "Este sistema (linux) não tem como manter acordado pelo Cockpit: falta o systemd-inhibit.");
});
