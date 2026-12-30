// O bridge entre a sessão do WhatsApp e o Cockpit: liga/desliga a
// conversa, repassa o que a pessoa escreve e devolve a resposta com o
// prefixo. A sessão do Baileys aqui é falsa.
import assert from "node:assert/strict";
import { mock, test } from "node:test";
import { createBridge, typingDelay } from "../src/bridge.mjs";
import { createContacts } from "../src/contacts.mjs";

const ME = "5511999990000:12@s.whatsapp.net";
const OWN = "5511999990000@s.whatsapp.net";

const clockNow = { value: 1_800_000_000_000 };

function setup({ saved = {}, forward = async () => {}, deliverAudio = async () => "abre o terminal", delay = async () => {}, typing = async () => {}, onWhatsApp = ["559391174309"] } = {}) {
    const sessions = [];
    const forwarded = [];
    const store = { data: { ...saved }, load() { return this.data; }, save(d) { this.data = { ...d }; } };
    const bridge = createBridge({
        prefix: "*Cockpit:*",
        store,
        delay,
        random: () => 0.5,
        now: () => clockNow.value,
        contacts: createContacts({ data: [], load() { return this.data; }, save(list) { this.data = list; } }),
        forward: async (text) => {
            forwarded.push(text);
            await forward(text);
        },
        deliverAudio: async (buffer) => {
            forwarded.push(`audio:${buffer}`);
            return deliverAudio(buffer);
        },
        openSession(events) {
            const session = {
                events,
                sent: [],
                log: [],
                loggedOut: false,
                async send(jid, text) {
                    session.sent.push({ jid, text });
                    session.log.push(`send ${text}`);
                    return `OUT${session.sent.length}`;
                },
                looked: [],
                resynced: 0,
                async resyncContacts() {
                    session.resynced += 1;
                },
                /** Primeira forma do número que existe no WhatsApp (onWhatsApp). */
                async lookup(numbers) {
                    session.looked.push(...numbers);
                    const hit = numbers.find((n) => onWhatsApp.includes(n));
                    return hit ? `${hit}@s.whatsapp.net` : null;
                },
                async typing(jid, on) {
                    session.log.push(`typing ${on} ${jid}`);
                    await typing(jid, on);
                },
                async logout() {
                    session.loggedOut = true;
                },
                async download(msg) {
                    return Buffer.from(`ogg-${msg.key.id}`);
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
    const voiceNote = (id = "V1", seconds = 4) =>
        sessions.at(-1).events.onMessages("notify", [{ key: { id, fromMe: true, remoteJid: OWN }, message: { audioMessage: { ptt: true, seconds } } }]);
    return { bridge, sessions, forwarded, store, connected, incoming, voiceNote };
}

test("começa desconectado; a conversa ligada sobrevive a um restart", () => {
    assert.deepEqual(setup().bridge.status(), { state: "disconnected", qr: null, number: null, active: false, notices: true, decryptFailures: 0 });
    assert.equal(setup({ saved: { active: true } }).bridge.status().active, true);
});

test("conectar abre uma sessão só; o QR e o número aparecem no status", async () => {
    const { bridge, sessions } = setup();
    await bridge.connect();
    await bridge.connect();
    assert.equal(sessions.length, 1);

    sessions[0].events.onState({ state: "qr", qr: "2@abc" });
    assert.deepEqual(bridge.status(), { state: "qr", qr: "2@abc", number: null, active: false, notices: true, decryptFailures: 0 });

    sessions[0].events.onState({ state: "connected", me: ME, lid: null });
    assert.deepEqual(bridge.status(), { state: "connected", qr: null, number: "5511999990000", active: false, notices: true, decryptFailures: 0 });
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
    await bridge.idle();
    assert.equal(session.sent.length, 0);
});

test("resposta com a conversa ligada: vai pro próprio número, com o prefixo, e não volta como pergunta", async () => {
    const { bridge, connected, forwarded } = setup({ saved: { active: true } });
    const session = await connected();

    assert.deepEqual(await bridge.reply("feito"), { sent: true });
    await bridge.idle();
    assert.deepEqual(session.sent, [{ jid: OWN, text: "*Cockpit:* feito" }]);

    // o WhatsApp devolve a própria mensagem enviada; sem o prefixo (editada) ainda é pelo id
    await session.events.onMessages("notify", [{ key: { id: "OUT1", fromMe: true, remoteJid: OWN }, message: { conversation: "feito" } }]);
    assert.deepEqual(forwarded, []);
});

test("resposta sem WhatsApp conectado: não manda", async () => {
    const { bridge } = setup({ saved: { active: true } });
    assert.deepEqual(await bridge.reply("feito"), { sent: false });
    await bridge.idle();
});

test("conexão caiu (reconectando): não manda, e o número some do status", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    session.events.onState({ state: "connecting" });

    assert.equal(bridge.status().number, null);
    assert.deepEqual(await bridge.reply("feito"), { sent: false });
    await bridge.idle();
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
    await bridge.idle();
    assert.equal(bridge.status().active, true);
    assert.deepEqual(store.data, { active: true, notices: true });

    await incoming("/cockpit-stop", "B");
    await bridge.idle();
    assert.equal(bridge.status().active, false);
    assert.deepEqual(store.data, { active: false, notices: true });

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
    await bridge.idle();
    assert.deepEqual(store.data, { active: true, notices: true });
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

test("nota de voz: baixa, entrega a transcrição, e a resposta vem com o Ouvi literal na frente", async () => {
    const { bridge, connected, voiceNote, forwarded } = setup({ saved: { active: true }, deliverAudio: async () => "abre o terminal do Mentor" });
    const session = await connected();

    await voiceNote("V1");
    assert.deepEqual(forwarded, ["audio:ogg-V1"]);
    assert.equal(session.sent.length, 0); // o Ouvi espera a resposta

    await bridge.reply("Abri.");
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ['*Cockpit:* Ouvi: "abre o terminal do Mentor"\n\nAbri.']);

    await bridge.reply("Mais uma coisa.");
    await bridge.idle();
    assert.equal(session.sent[1].text, "*Cockpit:* Mais uma coisa.");
});

test("duas notas antes da resposta: os dois Ouvi, na ordem", async () => {
    const texts = ["primeiro", "segundo"];
    const { bridge, connected, voiceNote } = setup({ saved: { active: true }, deliverAudio: async () => texts.shift() });
    const session = await connected();
    await voiceNote("V1");
    await voiceNote("V2");
    await bridge.reply("ok");
    await bridge.idle();
    assert.equal(session.sent[0].text, '*Cockpit:* Ouvi: "primeiro" / "segundo"\n\nok');
});

test("sem resposta em 3 min: o Ouvi sai sozinho, uma vez", async () => {
    mock.timers.enable({ apis: ["setTimeout"] });
    try {
        const { bridge, connected, voiceNote } = setup({ saved: { active: true } });
        const session = await connected();
        await voiceNote();
        mock.timers.tick(179_000);
        await new Promise(setImmediate);
        assert.equal(session.sent.length, 0);
        mock.timers.tick(1_000);
        await new Promise(setImmediate);
        assert.deepEqual(session.sent.map((m) => m.text), ['*Cockpit:* Ouvi: "abre o terminal"']);

        await bridge.reply("feito");
        await bridge.idle();
        assert.equal(session.sent[1].text, "*Cockpit:* feito");
    } finally {
        mock.timers.reset();
    }
});

test("resposta antes dos 3 min: o Ouvi não sai de novo depois", async () => {
    mock.timers.enable({ apis: ["setTimeout"] });
    try {
        const { bridge, connected, voiceNote } = setup({ saved: { active: true } });
        const session = await connected();
        await voiceNote();
        await bridge.reply("feito");
        await bridge.idle();
        mock.timers.tick(200_000);
        await new Promise(setImmediate);
        assert.equal(session.sent.length, 1);
    } finally {
        mock.timers.reset();
    }
});

test("transcrição falhou: avisa no WhatsApp com a causa, sem Ouvi", async () => {
    const { bridge, connected, voiceNote } = setup({
        saved: { active: true },
        deliverAudio: async () => {
            throw new Error("Sem login do Claude válido pra transcrever.");
        },
    });
    const session = await connected();
    await voiceNote();
    assert.match(session.sent[0].text, /^\*Cockpit:\* não consegui transcrever o áudio \(Sem login/);
    await bridge.reply("x");
    await bridge.idle();
    assert.equal(session.sent[1].text, "*Cockpit:* x");
});

test("nota de voz longa demais: avisa e não baixa", async () => {
    const { connected, voiceNote, forwarded } = setup({ saved: { active: true } });
    const session = await connected();
    await voiceNote("V9", 400);
    assert.deepEqual(forwarded, []);
    assert.match(session.sent[0].text, /longo demais/);
});

test("resposta com o WhatsApp caído: o Ouvi fica guardado pra quando voltar", async () => {
    const { bridge, connected, voiceNote, sessions } = setup({ saved: { active: true } });
    await connected();
    await voiceNote();
    sessions.at(-1).events.onState({ state: "connecting" });
    assert.deepEqual(await bridge.reply("perdida"), { sent: false });
    await bridge.idle();

    sessions.at(-1).events.onState({ state: "connected", me: ME, lid: null });
    await bridge.reply("feito");
    await bridge.idle();
    assert.equal(sessions.at(-1).sent[0].text, '*Cockpit:* Ouvi: "abre o terminal"\n\nfeito');
});

// — "digitando…" antes de cada mensagem —

/** Espera controlável: cada chamada fica pendente até `release()`. */
function controlledDelay() {
    const pending = [];
    const delay = (ms) => new Promise((resolve) => pending.push({ ms, resolve }));
    return { delay, pending, release: async () => { pending.shift().resolve(); await new Promise(setImmediate); } };
}

test("tempo de digitação: proporcional ao texto, com mínimo, máximo e variação", () => {
    assert.equal(typingDelay("x".repeat(10), () => 0.5), 800);
    assert.equal(typingDelay("x".repeat(100), () => 0.5), 2500);
    assert.equal(typingDelay("x".repeat(1000), () => 0.5), 4000);
    assert.equal(typingDelay("x".repeat(100), () => 0), 2125);
    assert.equal(typingDelay("x".repeat(100), () => 1), 2875);
});

test("cada mensagem: digitando, espera, envia e para de digitar", async () => {
    const clock = controlledDelay();
    const { bridge, connected } = setup({ saved: { active: true }, delay: clock.delay });
    const session = await connected();

    assert.deepEqual(await bridge.reply("feito"), { sent: true }); // volta antes de enviar
    await new Promise(setImmediate);
    assert.deepEqual(session.log, [`typing true ${OWN}`]);
    assert.equal(clock.pending[0].ms, 800);

    await clock.release();
    assert.deepEqual(session.log, [`typing true ${OWN}`, "send *Cockpit:* feito", `typing false ${OWN}`]);
});

test("duas mensagens seguidas saem na ordem, uma digitação de cada vez", async () => {
    const clock = controlledDelay();
    const { bridge, connected } = setup({ saved: { active: true }, delay: clock.delay });
    const session = await connected();

    await bridge.reply("primeira");
    await bridge.reply("segunda");
    await new Promise(setImmediate);
    assert.equal(clock.pending.length, 1);

    await clock.release();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* primeira"]);
    await clock.release();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* primeira", "*Cockpit:* segunda"]);
});

test("presença falhando não impede o envio", async () => {
    const { bridge, connected } = setup({
        saved: { active: true },
        typing: async () => {
            throw new Error("presence");
        },
    });
    const session = await connected();
    await bridge.reply("feito");
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* feito"]);
});

test("caiu enquanto digitava: não envia", async () => {
    const clock = controlledDelay();
    const { bridge, connected } = setup({ saved: { active: true }, delay: clock.delay });
    const session = await connected();
    await bridge.reply("feito");
    await new Promise(setImmediate);
    session.events.onState({ state: "connecting" });
    await clock.release();
    assert.equal(session.sent.length, 0);
});

test("envio falhando não derruba a fila", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    const send = session.send;
    session.send = async () => {
        throw new Error("rede");
    };
    await bridge.reply("perdida");
    await bridge.idle();
    session.send = send;
    await bridge.reply("feito");
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* feito"]);
});

test("desconectado: nem começa a digitar", async () => {
    const clock = controlledDelay();
    const { bridge } = setup({ delay: clock.delay });
    await bridge.setActive(true);
    await bridge.idle();
    assert.equal(clock.pending.length, 0);
});

// — avisos dos projetos: vão com a conversa ligada, e têm interruptor próprio —

test("aviso de projeto: vai com a conversa ligada, como as respostas", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    assert.deepEqual(await bridge.reply("O Mentor terminou.", "notice"), { sent: true });
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* O Mentor terminou."]);
});

test("avisos desligados: aviso não vai, resposta vai", async () => {
    const { bridge, connected } = setup({ saved: { active: true, notices: false } });
    const session = await connected();
    assert.deepEqual(await bridge.reply("O Mentor terminou.", "notice"), { sent: false });
    assert.deepEqual(await bridge.reply("Abri.", "reply"), { sent: true });
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* Abri."]);
});

test("conversa desligada: nem aviso vai", async () => {
    const { bridge, connected } = setup({ saved: { active: false, notices: true } });
    const session = await connected();
    assert.deepEqual(await bridge.reply("O Mentor terminou.", "notice"), { sent: false });
    await bridge.idle();
    assert.equal(session.sent.length, 0);
});

test("o Ouvi vai só com a resposta, não com um aviso que chegou antes", async () => {
    const { bridge, connected, voiceNote } = setup({ saved: { active: true } });
    const session = await connected();
    await voiceNote();
    await bridge.reply("O Navegante terminou.", "notice");
    await bridge.reply("Abri.", "reply");
    await bridge.idle();
    assert.deepEqual(session.sent.map((m) => m.text), ["*Cockpit:* O Navegante terminou.", '*Cockpit:* Ouvi: "abre o terminal"\n\nAbri.']);
});

test("desligar e ligar os avisos: guarda, sobrevive ao restart e confirma no WhatsApp", async () => {
    const { bridge, connected, store } = setup({ saved: { active: true } });
    const session = await connected();
    await bridge.setNotices(false);
    await bridge.idle();
    assert.deepEqual(store.data, { active: true, notices: false });
    assert.equal(bridge.status().notices, false);
    assert.match(session.sent[0].text, /avisos dos projetos desligados/);

    assert.equal(setup({ saved: store.data }).bridge.status().notices, false);

    await bridge.setNotices(true);
    await bridge.idle();
    assert.deepEqual(store.data, { active: true, notices: true });
    assert.match(session.sent[1].text, /avisos dos projetos ligados/);
});

// — mandar mensagem pra outra pessoa, quando o usuário pede ao assistente —

test("manda pra outro número: digitando no chat dele, espera, envia o texto como está (sem prefixo)", async () => {
    const clock = controlledDelay();
    const { bridge, connected } = setup({ delay: clock.delay });
    const session = await connected();

    const sending = bridge.sendTo("+55 93 9117-4309", "  Oi, tudo bem? Te ligo mais tarde.  ");
    await new Promise(setImmediate);
    assert.deepEqual(session.log, ["typing true 559391174309@s.whatsapp.net"]);

    await clock.release();
    assert.deepEqual(await sending, { sent: true, jid: "559391174309@s.whatsapp.net", number: "559391174309", name: null });
    assert.deepEqual(session.sent, [{ jid: "559391174309@s.whatsapp.net", text: "Oi, tudo bem? Te ligo mais tarde." }]);
    assert.equal(session.log.at(-1), "typing false 559391174309@s.whatsapp.net");
});

test("o número que está no WhatsApp é o com o nono dígito: tenta as duas formas e usa a que existe", async () => {
    const { bridge, connected } = setup({ onWhatsApp: ["5593991174309"] });
    const session = await connected();

    const result = await bridge.sendTo("+55 93 9117-4309", "oi");

    assert.deepEqual(session.looked, ["559391174309", "5593991174309"]);
    assert.equal(result.jid, "5593991174309@s.whatsapp.net");
    assert.equal(session.sent[0].jid, "5593991174309@s.whatsapp.net");
});

test("número fora do WhatsApp, inválido ou texto vazio: não envia e diz por quê", async () => {
    const { bridge, connected } = setup({ onWhatsApp: [] });
    const session = await connected();

    assert.deepEqual(await bridge.sendTo("+55 93 9117-4309", "oi"), { sent: false, error: "Esse número não está no WhatsApp: +55 93 9117-4309." });
    assert.deepEqual(await bridge.sendTo("abc", "oi"), { sent: false, error: "Número inválido: abc." });
    assert.deepEqual(await bridge.sendTo("559391174309@s.whatsapp.net", "   "), { sent: false, error: "Texto vazio." });
    assert.equal(session.sent.length, 0);
});

test("desconectado: não envia", async () => {
    const { bridge } = setup();
    assert.deepEqual(await bridge.sendTo("+55 93 9117-4309", "oi"), { sent: false, error: "WhatsApp não conectado." });
});

test("contato salvo: manda pelo jid dele, com o nome no retorno", async () => {
    const { bridge, connected } = setup();
    const session = await connected();
    session.events.onContacts([{ id: "559391174309@s.whatsapp.net", name: "José da Silva" }]);

    assert.deepEqual(bridge.contacts("jose"), [{ name: "José da Silva", number: "559391174309", jid: "559391174309@s.whatsapp.net" }]);
    const result = await bridge.sendTo("559391174309@s.whatsapp.net", "oi");
    assert.equal(result.name, "José da Silva");
    assert.deepEqual(session.looked, []);
});

test("a mensagem pra outra pessoa entra na fila: espera a anterior terminar", async () => {
    const clock = controlledDelay();
    const { bridge, connected } = setup({ saved: { active: true }, delay: clock.delay });
    const session = await connected();

    await bridge.reply("resposta");
    const sending = bridge.sendTo("+55 93 9117-4309", "oi");
    await new Promise(setImmediate);
    assert.equal(clock.pending.length, 1);
    await clock.release();
    await clock.release();
    await sending;
    assert.deepEqual(session.sent.map((m) => m.jid), ["5511999990000@s.whatsapp.net", "559391174309@s.whatsapp.net"]);
});

test("conectou sem nenhum contato guardado: pede a sincronização dos contatos; com contatos, não", async () => {
    const { connected, sessions } = setup();
    const session = await connected();
    assert.equal(session.resynced, 1);

    session.events.onContacts([{ id: "559391174309@s.whatsapp.net", name: "José" }]);
    session.events.onState({ state: "connecting" });
    session.events.onState({ state: "connected", me: ME, lid: null });
    assert.equal(sessions.at(-1).resynced, 1);
});

test("desligar: fecha a sessão (pra ela gravar o que falta)", async () => {
    const { bridge, connected } = setup();
    const session = await connected();
    let closed = 0;
    session.close = async () => closed++;
    await bridge.close();
    assert.equal(closed, 1);
    await setup().bridge.close(); // sem sessão: não quebra
});

test("mensagem do próprio celular que não deu pra decifrar: conta no status por 10 min (a tela avisa)", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    const cipher = (id, fromMe = true) => ({ key: { id, fromMe, remoteJid: OWN }, messageStubType: 2 });

    await session.events.onMessages("append", [cipher("C1"), cipher("C2"), cipher("C3", false)]);
    assert.equal(bridge.status().decryptFailures, 2);

    clockNow.value += 9 * 60_000;
    assert.equal(bridge.status().decryptFailures, 2);
    clockNow.value += 61_000;
    assert.equal(bridge.status().decryptFailures, 0);
});

test("falha de decifrar em grupo não conta (o chat com o assistente não foi afetado); no próprio LID conta", async () => {
    const { bridge, sessions } = setup({ saved: { active: true } });
    await bridge.connect();
    const session = sessions.at(-1);
    session.events.onState({ state: "connected", me: ME, lid: "151595367018632:27@lid" });

    await session.events.onMessages("append", [
        { key: { id: "G1", fromMe: true, remoteJid: "120363401408686936@g.us", participant: "151595367018632@lid" }, messageStubType: 2 },
        { key: { id: "O1", fromMe: true, remoteJid: "5511888887777@s.whatsapp.net" }, messageStubType: 2 },
    ]);
    assert.equal(bridge.status().decryptFailures, 0);

    await session.events.onMessages("append", [{ key: { id: "L1", fromMe: true, remoteJid: "151595367018632@lid" }, messageStubType: 2 }]);
    assert.equal(bridge.status().decryptFailures, 1);
});

test("desconectar zera as falhas de decifrar (eram do aparelho anterior)", async () => {
    const { bridge, connected } = setup({ saved: { active: true } });
    const session = await connected();
    await session.events.onMessages("append", [{ key: { id: "C1", fromMe: true, remoteJid: OWN }, messageStubType: 2 }]);
    assert.equal(bridge.status().decryptFailures, 1);

    await bridge.logout();

    assert.equal(bridge.status().decryptFailures, 0);
});
