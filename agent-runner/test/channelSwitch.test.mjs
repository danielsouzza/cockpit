import assert from "node:assert/strict";
import { test } from "node:test";
import { switchChannel } from "../src/mcp/channelSwitch.mjs";

function fakeApi(status) {
    const calls = [];
    const api = async (path, options) => {
        calls.push({ path, method: options.method, body: JSON.parse(options.body) });
        return status;
    };
    return { api, calls };
}

const connected = (over) => ({ label: "Telegram", connected: true, conversation: true, notices: true, ...over });

test("desliga só os avisos: manda só o que mudou e conta o que ficou", async () => {
    const { api, calls } = fakeApi(connected({ notices: false }));

    const reply = await switchChannel(api, { channel: "telegram", notices: false });

    assert.deepEqual(calls, [{ path: "channels/telegram", method: "POST", body: { notices: false } }]);
    assert.equal(reply, "Telegram: conversa ligada, avisos dos projetos desligados.");
});

test("desliga a conversa do WhatsApp", async () => {
    const { api, calls } = fakeApi(connected({ label: "WhatsApp", conversation: false }));

    const reply = await switchChannel(api, { channel: "whatsapp", conversation: false });

    assert.deepEqual(calls[0], { path: "channels/whatsapp", method: "POST", body: { conversation: false } });
    assert.equal(reply, "WhatsApp: conversa desligada, avisos dos projetos ligados.");
});

test("os dois de uma vez", async () => {
    const { api, calls } = fakeApi(connected());
    await switchChannel(api, { channel: "telegram", conversation: true, notices: true });
    assert.deepEqual(calls[0].body, { conversation: true, notices: true });
});

test("sem nada pra mudar ou canal desconhecido: erro, sem chamar o Cockpit", async () => {
    const { api, calls } = fakeApi({});
    await assert.rejects(switchChannel(api, { channel: "telegram" }), /conversation e\/ou notices/);
    await assert.rejects(switchChannel(api, { channel: "sms", notices: true }), /Canal desconhecido/);
    assert.equal(calls.length, 0);
});

test("canal desconectado: diz, em vez de fingir que ligou", async () => {
    const { api } = fakeApi(connected({ connected: false }));
    assert.equal(
        await switchChannel(api, { channel: "telegram", notices: true }),
        "Telegram: conversa ligada, avisos dos projetos ligados. Não está conectado: conecte em Configurações.",
    );
});
