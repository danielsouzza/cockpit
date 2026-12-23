// O login do WhatsApp em disco: gravação atômica (um kill no meio nunca
// deixa arquivo cortado) e credencial ilegível nunca vira login novo em
// silêncio (que pede QR e, sem leitura, apagava tudo).
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import wa from "libzapitu-rf";
import { useAtomicAuthState } from "../src/authState.mjs";

const { BufferJSON, initAuthCreds, useMultiFileAuthState } = wa;
const quiet = { warn: () => {} };

function tmpDir() {
    return fs.mkdtempSync(path.join(os.tmpdir(), "wa-auth-"));
}

function loggedIn() {
    return { ...initAuthCreds(), me: { id: "5511999990000:12@s.whatsapp.net" }, registered: true };
}

test("pasta nova: credencial nova e sem login anterior", async () => {
    const dir = path.join(tmpDir(), "auth");
    const { state, hadLogin } = await useAtomicAuthState(dir, { log: quiet });
    assert.equal(hadLogin, false);
    assert.ok(state.creds.noiseKey);
    assert.ok(fs.statSync(dir).isDirectory());
});

test("grava e lê de volta credencial e chaves (com Buffer), e chave nula apaga o arquivo", async () => {
    const dir = tmpDir();
    const first = await useAtomicAuthState(dir, { log: quiet });
    Object.assign(first.state.creds, loggedIn());
    await first.saveCreds();
    await first.state.keys.set({ session: { "5511:12.0": { record: Buffer.from([1, 2, 3]) } }, "pre-key": { 7: { public: Buffer.from([9]) } } });

    const again = await useAtomicAuthState(dir, { log: quiet });
    assert.equal(again.hadLogin, true);
    assert.deepEqual(again.state.creds.me, first.state.creds.me);
    assert.ok(Buffer.from(again.state.creds.noiseKey.private).equals(Buffer.from(first.state.creds.noiseKey.private)));
    const keys = await again.state.keys.get("session", ["5511:12.0", "nao-existe"]);
    assert.ok(Buffer.from(keys["5511:12.0"].record).equals(Buffer.from([1, 2, 3])));
    assert.equal(keys["nao-existe"], null);

    await again.state.keys.set({ "pre-key": { 7: null } });
    assert.deepEqual(await again.state.keys.get("pre-key", ["7"]), { 7: null });
    assert.equal(fs.existsSync(path.join(dir, "pre-key-7.json")), false);
    assert.deepEqual(fs.readdirSync(dir).filter((f) => f.endsWith(".tmp")), []);
});

test("lê o login gravado pelo formato antigo (useMultiFileAuthState): o pareamento atual continua valendo", async () => {
    const dir = tmpDir();
    const old = await useMultiFileAuthState(dir);
    Object.assign(old.state.creds, loggedIn());
    await old.saveCreds();
    await old.state.keys.set({ session: { "5511:12.0": { record: Buffer.from([4, 5]) } } });

    const { state, hadLogin } = await useAtomicAuthState(dir, { log: quiet });
    assert.equal(hadLogin, true);
    assert.deepEqual(state.creds.me, old.state.creds.me);
    const keys = await state.keys.get("session", ["5511:12.0"]);
    assert.ok(Buffer.from(keys["5511:12.0"].record).equals(Buffer.from([4, 5])));
});

test("gravação atômica: o arquivo final nunca fica pela metade, mesmo com o processo morto no meio", async () => {
    const dir = tmpDir();
    const { state, saveCreds } = await useAtomicAuthState(dir, { log: quiet });
    Object.assign(state.creds, loggedIn());
    await saveCreds();
    const before = fs.readFileSync(path.join(dir, "creds.json"), "utf8");

    // Simula o kill entre abrir e terminar de escrever: só o .tmp fica cortado.
    fs.writeFileSync(path.join(dir, "creds.json.123.tmp"), before.slice(0, 20));

    const again = await useAtomicAuthState(dir, { log: quiet });
    assert.equal(again.hadLogin, true);
    assert.equal(fs.readFileSync(path.join(dir, "creds.json"), "utf8"), before);
    // o resto de gravação interrompida é limpo ao abrir
    assert.deepEqual(fs.readdirSync(dir).filter((f) => f.endsWith(".tmp")), []);
});

test("gravações seguidas do mesmo arquivo terminam com a última, mesmo a anterior sendo mais lenta", async () => {
    const dir = tmpDir();
    const { state } = await useAtomicAuthState(dir, { log: quiet });
    const big = Buffer.alloc(256 * 1024, 1);
    await Promise.all([state.keys.set({ "sender-key": { g: { n: 1, big } } }), state.keys.set({ "sender-key": { g: { n: 2 } } })]);
    assert.deepEqual((await state.keys.get("sender-key", ["g"])).g, { n: 2 });
});

test("credencial gravada antes de parear (QR mostrado, não lido) não conta como login", async () => {
    const dir = tmpDir();
    const first = await useAtomicAuthState(dir, { log: quiet });
    await first.saveCreds();
    assert.equal((await useAtomicAuthState(dir, { log: quiet })).hadLogin, false);
});

test("creds.json cortado (formato antigo, kill no meio): usa a cópia da última gravação boa", async () => {
    const dir = tmpDir();
    const first = await useAtomicAuthState(dir, { log: quiet });
    Object.assign(first.state.creds, loggedIn());
    await first.saveCreds();
    fs.writeFileSync(path.join(dir, "creds.json"), '{"noiseKey":{"priv');

    const warnings = [];
    const again = await useAtomicAuthState(dir, { log: { warn: (m) => warnings.push(m) } });
    assert.equal(again.hadLogin, true);
    assert.deepEqual(again.state.creds.me, first.state.creds.me);
    assert.equal(warnings.length, 1);
});

test("creds.json sumido mas com a cópia: usa a cópia", async () => {
    const dir = tmpDir();
    const first = await useAtomicAuthState(dir, { log: quiet });
    Object.assign(first.state.creds, loggedIn());
    await first.saveCreds();
    fs.rmSync(path.join(dir, "creds.json"));

    const again = await useAtomicAuthState(dir, { log: quiet });
    assert.deepEqual(again.state.creds.me, first.state.creds.me);
});

test("creds.json ilegível e sem cópia boa: erro, nunca login novo em silêncio", async () => {
    const dir = tmpDir();
    fs.writeFileSync(path.join(dir, "creds.json"), "");
    await assert.rejects(useAtomicAuthState(dir, { log: quiet }), /ilegível/);

    fs.writeFileSync(path.join(dir, "creds.json.bak"), "{corrompido");
    await assert.rejects(useAtomicAuthState(dir, { log: quiet }), /ilegível/);
    assert.equal(fs.readFileSync(path.join(dir, "creds.json"), "utf8"), "");
});

test("chave ilegível: vale como ausente (o WhatsApp renegocia) e deixa aviso", async () => {
    const dir = tmpDir();
    const { state } = await useAtomicAuthState(dir, { log: quiet });
    fs.writeFileSync(path.join(dir, "session-5511_12.0.json"), '{"rec');
    const warnings = [];
    const again = await useAtomicAuthState(dir, { log: { warn: (m) => warnings.push(m) } });

    assert.deepEqual(await again.state.keys.get("session", ["5511_12.0"]), { "5511_12.0": null });
    assert.equal(warnings.length, 1);
    void state;
});

test("nome de arquivo igual ao do formato antigo (/ vira __, : vira -)", async () => {
    const dir = tmpDir();
    const { state } = await useAtomicAuthState(dir, { log: quiet });
    await state.keys.set({ session: { "5511:12.0/x": { n: 1 } } });
    assert.ok(fs.existsSync(path.join(dir, "session-5511-12.0__x.json")));
    assert.deepEqual(JSON.parse(fs.readFileSync(path.join(dir, "session-5511-12.0__x.json"), "utf8"), BufferJSON.reviver), { n: 1 });
});
