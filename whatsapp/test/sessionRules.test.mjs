// As decisões da sessão, sem Baileys: o que ignorar, o que fazer quando a
// conexão cai e quando o QR se repete, e a memória do que foi enviado (pro
// celular pedir de novo).
import assert from "node:assert/strict";
import { test } from "node:test";
import { afterClose, afterQr, createRetryCounter, createSentMessages, ignoreJid, MAX_QR, WA_VERSION, waVersion } from "../src/sessionRules.mjs";

test("versão do WhatsApp Web (igual ao Ticketz): a maior entre a publicada e a fixa; publicada ruim ou fora do ar fica a fixa", async () => {
    const newer = [WA_VERSION[0], WA_VERSION[1], WA_VERSION[2] + 1];
    const older = [WA_VERSION[0], WA_VERSION[1], WA_VERSION[2] - 1];
    assert.deepEqual(await waVersion(async () => newer), newer);
    assert.deepEqual(await waVersion(async () => [WA_VERSION[0], WA_VERSION[1] + 1, 0]), [WA_VERSION[0], WA_VERSION[1] + 1, 0]);
    assert.deepEqual(await waVersion(async () => older), WA_VERSION);
    assert.deepEqual(await waVersion(async () => [WA_VERSION[0], WA_VERSION[1] - 1, WA_VERSION[2] + 9]), WA_VERSION);
    assert.deepEqual(await waVersion(async () => { throw new Error("fora do ar"); }), WA_VERSION);
    const major = WA_VERSION[0] + 1;
    for (const bad of [null, "2.3000.1", [2, 3000], [major, 0], [major, 0, 0, 0], [major, "0", 0], [major, 0, 1.5], { version: newer }]) {
        assert.deepEqual(await waVersion(async () => bad), WA_VERSION, JSON.stringify(bad));
    }
});

test("status, transmissão e canal são ignorados (igual ao Ticketz); grupo e conversa não", () => {
    assert.equal(ignoreJid("status@broadcast"), true);
    assert.equal(ignoreJid("123456@broadcast"), true);
    assert.equal(ignoreJid("120363401408686936@g.us"), false);
    assert.equal(ignoreJid("5511999990000@s.whatsapp.net"), false);
    assert.equal(ignoreJid("120363000000000000@newsletter"), true);
    assert.equal(ignoreJid(undefined), false);
});

test("queda: deslogado pelo celular (401) ou proibido (403) apaga o login; qualquer outra reconecta", () => {
    assert.equal(afterClose(401), "forget");
    assert.equal(afterClose(403), "forget");
    for (const code of [408, 428, 440, 500, 503, 515, undefined]) {
        assert.equal(afterClose(code), "reconnect", `código ${code}`);
    }
});

test("QR repetido: mostra até o limite; depois apaga só se nunca houve login", () => {
    for (let count = 1; count <= MAX_QR; count += 1) {
        assert.equal(afterQr(count, { hadLogin: false }), "show");
        assert.equal(afterQr(count, { hadLogin: true }), "show");
    }
    assert.equal(afterQr(MAX_QR + 1, { hadLogin: false }), "forget");
    assert.equal(afterQr(MAX_QR + 1, { hadLogin: true }), "stop");
});

test("o que foi enviado fica guardado pelo id, até o limite (o mais antigo sai)", () => {
    const sent = createSentMessages(2);
    sent.add({ key: { id: "A" }, message: { conversation: "um" } });
    sent.add({ key: { id: "B" }, message: { conversation: "dois" } });

    assert.deepEqual(sent.get({ id: "A" }), { conversation: "um" });
    assert.deepEqual(sent.get({ id: "B" }), { conversation: "dois" });
    assert.equal(sent.get({ id: "X" }), undefined);

    sent.add({ key: { id: "C" }, message: { conversation: "três" } });
    assert.equal(sent.get({ id: "A" }), undefined);
    assert.deepEqual(sent.get({ id: "C" }), { conversation: "três" });

    sent.add(undefined); // envio sem retorno: não quebra
    sent.add({ key: {} });
    assert.deepEqual(sent.get({ id: "B" }), { conversation: "dois" });
});

test("contador de reenvios (formato de cache do Baileys) sobrevive entre conexões e tem limite", () => {
    const counter = createRetryCounter(2);
    assert.equal(counter.get("m1"), undefined);
    counter.set("m1", 1);
    counter.set("m2", 2);
    assert.equal(counter.get("m1"), 1);
    counter.del("m1");
    assert.equal(counter.get("m1"), undefined);
    counter.set("m3", 1);
    counter.set("m4", 1);
    assert.equal(counter.get("m2"), undefined);
    assert.equal(counter.get("m4"), 1);
    counter.flushAll();
    assert.equal(counter.get("m4"), undefined);
});
