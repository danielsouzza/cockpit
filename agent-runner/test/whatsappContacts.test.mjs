// Ferramentas whatsapp_contatos e whatsapp_enviar do MCP do assistente.
// O Cockpit (api) aqui é falso.
import assert from "node:assert/strict";
import { test } from "node:test";
import { findContacts, sendWhatsApp } from "../src/mcp/whatsappContacts.mjs";

const fakeApi = (reply) => {
    const calls = [];
    const api = async (path, options = {}) => {
        calls.push({ path, method: options.method ?? "GET", body: options.body ? JSON.parse(options.body) : null });
        if (reply instanceof Error) throw reply;
        return reply;
    };
    return { api, calls };
};

test("procura: lista nome e número", async () => {
    const { api, calls } = fakeApi({ contacts: [{ name: "José da Silva", number: "559391174309", jid: "559391174309@s.whatsapp.net" }, { name: null, number: "5511988887777", jid: "5511988887777@s.whatsapp.net" }] });

    const reply = await findContacts(api, "josé");

    assert.deepEqual(calls, [{ path: "whatsapp/contacts?q=jos%C3%A9", method: "GET", body: null }]);
    assert.equal(reply, "José da Silva: +559391174309 (para: 559391174309@s.whatsapp.net)\n(sem nome): +5511988887777 (para: 5511988887777@s.whatsapp.net)");
});

test("procura sem resultado: diz pra pedir o número", async () => {
    const { api } = fakeApi({ contacts: [] });
    assert.equal(await findContacts(api, "Fulano"), 'Nenhum contato com "Fulano". Peça o número ao usuário.');
});

test("envia: manda pra quem e o texto, e confirma com nome e número", async () => {
    const { api, calls } = fakeApi({ sent: true, jid: "559391174309@s.whatsapp.net", number: "559391174309", name: "José da Silva" });

    const reply = await sendWhatsApp(api, { to: "+55 93 9117-4309", text: "Oi, tudo bem?" });

    assert.deepEqual(calls, [{ path: "whatsapp/send", method: "POST", body: { to: "+55 93 9117-4309", text: "Oi, tudo bem?" } }]);
    assert.equal(reply, "Mensagem enviada para José da Silva (+559391174309).");
});

test("envia pra número sem nome salvo", async () => {
    const { api } = fakeApi({ sent: true, jid: "559391174309@s.whatsapp.net", number: "559391174309", name: null });
    assert.equal(await sendWhatsApp(api, { to: "+55 93 9117-4309", text: "oi" }), "Mensagem enviada para +559391174309.");
});

test("o Cockpit recusou (número fora do WhatsApp): o erro sobe", async () => {
    const { api } = fakeApi(new Error("Esse número não está no WhatsApp: +55 93 9117-4309."));
    await assert.rejects(sendWhatsApp(api, { to: "+55 93 9117-4309", text: "oi" }), /não está no WhatsApp/);
});
