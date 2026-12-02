// O bridge entre a sessão do WhatsApp e o Cockpit: liga/desliga a
// conversa, repassa o que a pessoa escreve e devolve a resposta com o
// prefixo. A sessão do Baileys aqui é falsa.
import assert from "node:assert/strict";
import { test } from "node:test";
import { createBridge } from "../src/bridge.mjs";

const ME = "5511999990000:12@s.whatsapp.net";
const OWN = "5511999990000@s.whatsapp.net";

function setup({ saved = {}, forward = async () => {} } = {}) {
    const sessions = [];
    const forwarded = [];
    const store = { data: { ...saved }, load() { return this.data; }, save(d) { this.data = { ...d }; } };
    const bridge = createBridge({
        prefix: "*Cockpit:*",
        store,
        forward: async (text) => {
            forwarded.push(text);
            await forward(text);
        },
        openSession(events) {
            const session = {
                events,
                sent: [],
                loggedOut: false,
                async send(jid, text) {
                    session.sent.push({ jid, text });
                    return `OUT${session.sent.length}`;
                },
                async logout() {
                    session.loggedOut = true;
                },
            };
            sessions.push(session);
            return session;
        },
    });
    const connected = async () => {
        await bridge.connect();
        sessions.at(-1).events.onState({ state: "connected", me: ME, lid: null });
        return sessions.at(-1);
    };
    const incoming = (text, id = "IN1") =>
        sessions.at(-1).events.onMessages("notify", [{ key: { id, fromMe: true, remoteJid: OWN }, message: { conversation: text } }]);
    return { bridge, sessions, forwarded, store, connected, incoming };
}

test("começa desconectado; a conversa ligada sobrevive a um restart", () => {
    assert.deepEqual(setup().bridge.status(), { state: "disconnected", qr: null, number: null, active: false });
    assert.equal(setup({ saved: { active: true } }).bridge.status().active, true);
});

test("conectar abre uma sessão só; o QR e o número aparecem no status", async () => {
    const { bridge, sessions } = setup();
    await bridge.connect();
    await bridge.connect();
    assert.equal(sessions.length, 1);

    sessions[0].events.onState({ state: "qr", qr: "2@abc" });
    assert.deepEqual(bridge.status(), { state: "qr", qr: "2@abc", number: null, active: false });

    sessions[0].events.onState({ state: "connected", me: ME, lid: null });
    assert.deepEqual(bridge.status(), { state: "connected", qr: null, number: "5511999990000", active: false });
});

test("sessão encerrada (deslogou, QR esgotou): conectar abre outra", async () => {
    const { bridge, sessions } = setup();
    await bridge.connect();
    sessions[0].events.onState({ state: "disconnected" });
    await bridge.connect();
    assert.equal(sessions.length, 2);
});

test("resposta do assistente com a conversa desligada: não manda nada", async () => {
    const { bridge, connected } = setup();
    const session = await connected();
    assert.deepEqual(await bridge.reply("feito"), { sent: false });
    assert.equal(session.sent.length, 0);
});

test("resposta com a conversa ligada: vai pro próprio número, com o prefixo, e não volta como pergunta", async () => {
    const { bridge, connected, forwarded } = setup({ saved: { active: true } });
    const session = await connected();

    assert.deepEqual(await bridge.reply("feito"), { sent: true });
    assert.deepEqual(session.sent, [{ jid: OWN, text: "*Cockpit:* feito" }]);

    // o WhatsApp devolve a própria mensagem enviada; sem o prefixo (editada) ainda é pelo id
    await session.events.onMessages("notify", [{ key: { id: "OUT1", fromMe: true, remoteJid: OWN }, message: { conversation: "feito" } }]);
    assert.deepEqual(forwarded, []);
});

test("resposta sem WhatsApp conectado: não manda", async () => {
    const { bridge } = setup({ saved: { active: true } });
    assert.deepEqual(await bridge.reply("feito"), { sent: false });
});

test("conexão caiu (reconectando): não manda, e o número some do status", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    session.events.onState({ state: "connecting" });

    assert.equal(bridge.status().number, null);
    assert.deepEqual(await bridge.reply("feito"), { sent: false });
    assert.equal(session.sent.length, 0);
});

test("conversa ligada: o que a pessoa escreve vai pro assistente", async () => {
    const { connected, incoming, forwarded } = setup({ saved: { active: true } });
    await connected();
    await incoming("como está o Mentor?");
    assert.deepEqual(forwarded, ["como está o Mentor?"]);
});

test("/cockpit-start liga e confirma; /cockpit-stop desliga e confirma; nada repassado", async () => {
    const { bridge, connected, incoming, forwarded, store } = setup();
    const session = await connected();

    await incoming("/cockpit-start", "A");
    assert.equal(bridge.status().active, true);
    assert.deepEqual(store.data, { active: true });

    await incoming("/cockpit-stop", "B");
    assert.equal(bridge.status().active, false);
    assert.deepEqual(store.data, { active: false });

    assert.deepEqual(forwarded, []);
    assert.equal(session.sent.length, 2);
    assert.ok(session.sent.every((m) => m.jid === OWN && m.text.startsWith("*Cockpit:* ")));
    assert.match(session.sent[0].text, /iniciada/);
    assert.match(session.sent[1].text, /encerrada/);
});

test("ligar/desligar pelo Cockpit também guarda e avisa no WhatsApp", async () => {
    const { bridge, connected, store } = setup();
    const session = await connected();
    await bridge.setActive(true);
    assert.deepEqual(store.data, { active: true });
    assert.match(session.sent[0].text, /iniciada/);
});

test("assistente fora do ar: a pessoa fica sabendo no WhatsApp", async () => {
    const { connected, incoming } = setup({
        saved: { active: true },
        forward: async () => {
            throw new Error("HTTP 502");
        },
    });
    const session = await connected();
    await incoming("oi");
    assert.equal(session.sent.length, 1);
    assert.match(session.sent[0].text, /^\*Cockpit:\* .*HTTP 502/);
});

test("desconectar desloga e zera o status", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    await bridge.logout();
    assert.equal(session.loggedOut, true);
    assert.equal(bridge.status().state, "disconnected");
    assert.equal(bridge.status().number, null);
});
