// A regra do canal: só o chat da pessoa consigo mesma conta, só com a
// conversa ligada (ou o comando que liga), e nada do que o próprio
// assistente mandou volta pra ele.
import assert from "node:assert/strict";
import { test } from "node:test";
import { decide, messageText } from "../src/selfChat.mjs";

const ME = "5511999990000:12@s.whatsapp.net"; // sock.user.id vem com o aparelho
const LID = "123456789012345:12@lid";
const PREFIX = "*Cockpit:*";

function ctx(over = {}) {
    return { me: ME, lid: LID, active: true, prefix: PREFIX, sentIds: new Set(), ...over };
}

function msg(text, key = {}) {
    return { key: { id: "M1", fromMe: true, remoteJid: "5511999990000@s.whatsapp.net", ...key }, message: { conversation: text } };
}

test("chat consigo mesmo, conversa ligada: vai pro assistente", () => {
    assert.deepEqual(decide("notify", msg("como está o Mentor?"), ctx()), { action: "forward", text: "como está o Mentor?" });
});

test("o chat consigo mesmo pelo LID também vale", () => {
    assert.deepEqual(decide("notify", msg("oi", { remoteJid: "123456789012345@lid" }), ctx()), { action: "forward", text: "oi" });
});

test("LID no remoteJid e o número no remoteJidAlt também vale", () => {
    const m = msg("oi", { remoteJid: "999@lid", remoteJidAlt: "5511999990000@s.whatsapp.net" });
    assert.deepEqual(decide("notify", m, ctx({ lid: null })), { action: "forward", text: "oi" });
});

test("conversa com outra pessoa: ignora, mesmo mandada por mim", () => {
    assert.equal(decide("notify", msg("oi", { remoteJid: "5511888880000@s.whatsapp.net" }), ctx()).action, "ignore");
});

test("mensagem que outra pessoa mandou: ignora", () => {
    assert.equal(decide("notify", msg("oi", { fromMe: false }), ctx()).action, "ignore");
});

test("conversa desligada: ignora o texto comum", () => {
    assert.equal(decide("notify", msg("oi"), ctx({ active: false })).action, "ignore");
});

test("/cockpit-start liga, mesmo desligada; /cockpit-stop desliga", () => {
    assert.deepEqual(decide("notify", msg("/cockpit-start"), ctx({ active: false })), { action: "start" });
    assert.deepEqual(decide("notify", msg("  /Cockpit-Start "), ctx({ active: false })), { action: "start" });
    assert.deepEqual(decide("notify", msg("/cockpit-stop"), ctx()), { action: "stop" });
});

test("o que o assistente mandou não volta pra ele: nem pelo prefixo, nem pelo id", () => {
    assert.equal(decide("notify", msg(`${PREFIX} feito`), ctx()).action, "ignore");
    assert.equal(decide("notify", msg("feito", { id: "ENVIADA" }), ctx({ sentIds: new Set(["ENVIADA"]) })).action, "ignore");
});

const NOW = 1_800_000_000;
const at = (m, seconds) => ({ ...m, messageTimestamp: seconds });

test("mensagem nova vale chegando como notify ou como append (o WhatsApp manda das duas formas)", () => {
    assert.deepEqual(decide("append", at(msg("oi"), NOW - 5), ctx({ now: NOW })), { action: "forward", text: "oi" });
    assert.deepEqual(decide("notify", at(msg("oi"), NOW - 5), ctx({ now: NOW })), { action: "forward", text: "oi" });
});

test("histórico sincronizado (mensagem com mais de 2 min) não conta, em nenhum tipo", () => {
    assert.equal(decide("append", at(msg("oi"), NOW - 600), ctx({ now: NOW })).action, "ignore");
    assert.equal(decide("notify", at(msg("oi"), NOW - 121), ctx({ now: NOW })).action, "ignore");
    assert.equal(decide("append", at(msg("oi"), NOW - 120), ctx({ now: NOW })).action, "forward");
});

test("tipo que não é de mensagem nova nem de histórico: ignora", () => {
    assert.equal(decide("other", at(msg("oi"), NOW), ctx({ now: NOW })).action, "ignore");
});

test("sem texto (foto, áudio, figurinha): ignora", () => {
    const foto = { key: msg("").key, message: { imageMessage: { mimetype: "image/jpeg" } } };
    assert.equal(decide("notify", foto, ctx()).action, "ignore");
    assert.equal(decide("notify", msg("   "), ctx()).action, "ignore");
    assert.equal(decide("notify", { key: msg("").key }, ctx()).action, "ignore");
});

test("antes de conectar (sem o próprio número): ignora", () => {
    assert.equal(decide("notify", msg("oi"), ctx({ me: null, lid: null })).action, "ignore");
});

test("texto: simples, com link/resposta, e dentro de mensagem temporária", () => {
    assert.equal(messageText({ conversation: "a" }), "a");
    assert.equal(messageText({ extendedTextMessage: { text: "b" } }), "b");
    assert.equal(messageText({ ephemeralMessage: { message: { extendedTextMessage: { text: "c" } } } }), "c");
    assert.equal(messageText({ imageMessage: {} }), null);
    assert.equal(messageText(null), null);
});

function audio(seconds, key = {}) {
    return { key: { id: "A1", fromMe: true, remoteJid: "5511999990000@s.whatsapp.net", ...key }, message: { audioMessage: { ptt: true, seconds, mimetype: "audio/ogg; codecs=opus" } } };
}

test("nota de voz com a conversa ligada: vai pra transcrição", () => {
    const m = audio(12);
    assert.deepEqual(decide("notify", m, ctx()), { action: "audio", msg: m });
});

test("nota de voz dentro de mensagem temporária também vale", () => {
    const m = { key: audio(3).key, message: { ephemeralMessage: { message: { audioMessage: { seconds: 3 } } } } };
    assert.equal(decide("notify", m, ctx()).action, "audio");
});

test("nota de voz: desligada, de outro chat, já enviada ou do histórico é ignorada", () => {
    assert.equal(decide("notify", audio(5), ctx({ active: false })).action, "ignore");
    assert.equal(decide("notify", audio(5, { remoteJid: "5511888880000@s.whatsapp.net" }), ctx()).action, "ignore");
    assert.equal(decide("notify", audio(5, { id: "X" }), ctx({ sentIds: new Set(["X"]) })).action, "ignore");
    assert.equal(decide("append", { ...audio(5), messageTimestamp: 1_800_000_000 - 600 }, ctx({ now: 1_800_000_000 })).action, "ignore");
});

test("nota de voz acima de 5 min: avisa em vez de transcrever", () => {
    assert.deepEqual(decide("notify", audio(300), ctx()), { action: "audio", msg: audio(300) });
    assert.deepEqual(decide("notify", audio(301), ctx()), { action: "too_long" });
});
