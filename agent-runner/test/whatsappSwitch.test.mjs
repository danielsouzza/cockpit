// Ferramenta `whatsapp` do MCP do assistente: liga e desliga o canal
// quando o usuário pede ("para de me mandar no WhatsApp", "desliga os
// avisos"). O Cockpit (api) aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { switchWhatsApp } from "../src/mcp/whatsappSwitch.mjs";

function fakeApi(status) {
    const calls = [];
    const api = async (path, options) => {
        calls.push({ path, method: options.method, body: JSON.parse(options.body) });
        return status;
    };
    return { api, calls };
}

test("desliga só os avisos: manda só o que mudou e conta o que ficou", async () => {
    const { api, calls } = fakeApi({ state: "connected", active: true, notices: false });

    const reply = await switchWhatsApp(api, { notices: false });

    assert.deepEqual(calls, [{ path: "whatsapp", method: "POST", body: { notices: false } }]);
    assert.equal(reply, "WhatsApp: conversa ligada, avisos dos projetos desligados.");
});

test("desliga a conversa toda", async () => {
    const { api, calls } = fakeApi({ state: "connected", active: false, notices: true });

    const reply = await switchWhatsApp(api, { conversation: false });

    assert.deepEqual(calls[0].body, { conversation: false });
    assert.equal(reply, "WhatsApp: conversa desligada, avisos dos projetos ligados.");
});

test("os dois de uma vez", async () => {
    const { api, calls } = fakeApi({ state: "connected", active: true, notices: true });
    await switchWhatsApp(api, { conversation: true, notices: true });
    assert.deepEqual(calls[0].body, { conversation: true, notices: true });
});

test("sem nada pra mudar: erro, sem chamar o Cockpit", async () => {
    const { api, calls } = fakeApi({});
    await assert.rejects(switchWhatsApp(api, {}), /conversation e\/ou notices/);
    assert.equal(calls.length, 0);
});

test("WhatsApp desconectado: diz, em vez de fingir que ligou", async () => {
    const { api } = fakeApi({ state: "disconnected", active: true, notices: true });
    assert.equal(await switchWhatsApp(api, { notices: true }), "WhatsApp: conversa ligada, avisos dos projetos ligados. O número não está conectado: conecte em Configurações.");
});
