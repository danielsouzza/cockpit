// Ditado pelo reconhecimento do Claude (dictate.mjs): o runner repassa o
// áudio do navegador pro voice_stream e devolve o texto parcial ao vivo.
// Um servidor WS falso faz o papel do voice_stream.
import assert from "node:assert/strict";
import { EventEmitter } from "node:events";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { WebSocketServer } from "ws";
import { attachDictation, readAccessToken } from "../src/dictate.mjs";

/** O lado do navegador: o que o runner manda fica em `sent`. */
function fakeClient() {
    const client = new EventEmitter();
    client.OPEN = 1;
    client.readyState = 1;
    client.sent = [];
    client.send = (data) => client.sent.push(JSON.parse(data));
    client.close = () => {
        client.readyState = 3;
        client.emit("close");
    };
    return client;
}

/** voice_stream falso: guarda o que chegou e deixa responder. */
async function fakeVoiceStream() {
    const wss = new WebSocketServer({ port: 0 });
    await new Promise((resolve) => wss.once("listening", resolve));
    const upstream = { received: [], headers: null, url: null, socket: null };
    const connected = new Promise((resolve) =>
        wss.on("connection", (socket, req) => {
            upstream.socket = socket;
            upstream.headers = req.headers;
            upstream.url = new URL(req.url, "http://x");
            socket.on("message", (data, isBinary) => upstream.received.push(isBinary ? data.length : JSON.parse(data)));
            resolve();
        }),
    );
    upstream.connected = connected;
    upstream.url_ = `ws://127.0.0.1:${wss.address().port}/api/ws/speech_to_text/voice_stream`;
    upstream.close = () => new Promise((resolve) => wss.close(resolve));
    return upstream;
}

const until = async (check, ms = 2000) => {
    const end = Date.now() + ms;
    while (Date.now() < end) {
        if (check()) return;
        await new Promise((r) => setTimeout(r, 10));
    }
    assert.fail("condição não aconteceu a tempo");
};

test("repassa o áudio com o token e devolve o parcial ao vivo e o final somado", async () => {
    const voice = await fakeVoiceStream();
    const client = fakeClient();
    attachDictation(client, { token: "tok-123", url: voice.url_, language: "pt" });

    // áudio antes do voice_stream abrir não se perde, e vai num bloco só
    // (em rajada de pedacinhos o serviço descarta o começo da fala)
    client.emit("message", Buffer.alloc(320), true);
    client.emit("message", Buffer.alloc(320), true);
    await voice.connected;
    await until(() => client.sent.some((m) => m.type === "ready"));

    assert.equal(voice.headers.authorization, "Bearer tok-123");
    assert.equal(voice.url.searchParams.get("language"), "pt");
    assert.equal(voice.url.searchParams.get("encoding"), "linear16");
    assert.equal(voice.url.searchParams.get("sample_rate"), "16000");

    client.emit("message", Buffer.alloc(640), true);
    await until(() => voice.received.filter((r) => typeof r === "number").length === 2);
    assert.deepEqual(voice.received[0], { type: "KeepAlive" });
    assert.deepEqual(voice.received.filter((r) => typeof r === "number"), [640, 640]);

    voice.socket.send(JSON.stringify({ type: "TranscriptInterim", data: "abre o" }));
    voice.socket.send(JSON.stringify({ type: "TranscriptText", data: "abre o terminal" }));
    voice.socket.send(JSON.stringify({ type: "TranscriptEndpoint" }));
    voice.socket.send(JSON.stringify({ type: "TranscriptInterim", data: "do Mentor" }));
    await until(() => client.sent.filter((m) => m.type === "interim").length === 3);

    assert.deepEqual(
        client.sent.filter((m) => m.type === "interim").map((m) => m.text),
        ["abre o", "abre o terminal", "abre o terminal do Mentor"],
    );

    // parar: CloseStream, e o que estava parcial entra no final
    client.emit("message", Buffer.from(JSON.stringify({ type: "stop" })), false);
    await until(() => voice.received.some((r) => r?.type === "CloseStream"));
    voice.socket.close();
    await until(() => client.sent.some((m) => m.type === "done"));

    assert.equal(client.sent.find((m) => m.type === "done").text, "abre o terminal do Mentor");
    await voice.close();
});

test("vários trechos fixados (pausas na fala) se somam no texto", async () => {
    const voice = await fakeVoiceStream();
    const client = fakeClient();
    attachDictation(client, { token: "t", url: voice.url_ });
    await voice.connected;
    for (const part of ["abre o terminal", "do Mentor", "e roda os testes"]) {
        voice.socket.send(JSON.stringify({ type: "TranscriptText", data: part }));
        voice.socket.send(JSON.stringify({ type: "TranscriptEndpoint" }));
    }
    await until(() => client.sent.filter((m) => m.type === "interim").length === 3);
    voice.socket.close();
    await until(() => client.sent.some((m) => m.type === "done"));

    assert.equal(client.sent.at(-2).text, "abre o terminal do Mentor e roda os testes");
    assert.equal(client.sent.find((m) => m.type === "done").text, "abre o terminal do Mentor e roda os testes");
    await voice.close();
});

test("cancelar fecha sem devolver texto", async () => {
    const voice = await fakeVoiceStream();
    const client = fakeClient();
    attachDictation(client, { token: "t", url: voice.url_ });
    await voice.connected;
    voice.socket.send(JSON.stringify({ type: "TranscriptInterim", data: "esquece" }));
    await until(() => client.sent.some((m) => m.type === "interim"));

    const closed = new Promise((resolve) => voice.socket.once("close", resolve));
    client.emit("message", Buffer.from(JSON.stringify({ type: "cancel" })), false);
    await closed;

    assert.equal(client.sent.some((m) => m.type === "done"), false);
    await voice.close();
});

test("navegador fecha (aba fechada): fecha o voice_stream junto", async () => {
    const voice = await fakeVoiceStream();
    const client = fakeClient();
    attachDictation(client, { token: "t", url: voice.url_ });
    await voice.connected;
    await until(() => client.sent.some((m) => m.type === "ready"));

    const closed = new Promise((resolve) => voice.socket.once("close", resolve));
    client.close();
    await closed;
    await voice.close();
});

test("erro do voice_stream chega no navegador", async () => {
    const voice = await fakeVoiceStream();
    const client = fakeClient();
    attachDictation(client, { token: "t", url: voice.url_ });
    await voice.connected;
    voice.socket.send(JSON.stringify({ type: "TranscriptError", description: "audio inválido" }));
    await until(() => client.sent.some((m) => m.type === "error"));

    assert.deepEqual(client.sent.find((m) => m.type === "error"), { type: "error", code: "transcript_error", message: "audio inválido" });
    await voice.close();
});

test("sem token: avisa e fecha, sem abrir o voice_stream", () => {
    const client = fakeClient();
    attachDictation(client, { token: null, url: "ws://127.0.0.1:1/nunca" });

    assert.equal(client.sent[0].type, "error");
    assert.equal(client.sent[0].code, "no_token");
    assert.equal(client.readyState, 3);
});

test("token: lê o OAuth da conta e recusa o vencido", () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), "dictate-"));
    const write = (oauth) => fs.writeFileSync(path.join(dir, ".credentials.json"), JSON.stringify({ claudeAiOauth: oauth }));

    assert.equal(readAccessToken(dir), null);
    write({ accessToken: "ok", expiresAt: Date.now() + 3_600_000 });
    assert.equal(readAccessToken(dir), "ok");
    write({ accessToken: "velho", expiresAt: Date.now() - 1000 });
    assert.equal(readAccessToken(dir), null);
    fs.rmSync(dir, { recursive: true });
});
