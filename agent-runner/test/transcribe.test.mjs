// Áudio gravado (nota de voz do WhatsApp) → texto, pelo mesmo
// reconhecimento do Claude do ditado (dictate.mjs). Um voice_stream
// falso faz o papel do serviço.
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import express from "express";
import { WebSocketServer } from "ws";
import { decodeOggOpus, findAccessToken, transcribePcm, transcribeRoute } from "../src/transcribe.mjs";

const FIXTURE = fs.readFileSync(new URL("./fixtures/nota-de-voz.ogg", import.meta.url)); // 5,75 s de fala

/** voice_stream falso: guarda o que chegou; `onClose` decide o que responder ao CloseStream. */
async function fakeVoiceStream(onCloseStream) {
    const wss = new WebSocketServer({ port: 0 });
    await new Promise((resolve) => wss.once("listening", resolve));
    const voice = { bytes: 0, events: [], connections: 0 };
    wss.on("connection", (socket) => {
        voice.connections += 1;
        socket.on("message", (data, isBinary) => {
            if (isBinary) {
                voice.bytes += data.length;
                return voice.events.push("audio");
            }
            const msg = JSON.parse(data);
            voice.events.push(msg.type);
            if (msg.type === "CloseStream") onCloseStream(socket, voice);
        });
    });
    voice.url = `ws://127.0.0.1:${wss.address().port}/voice_stream`;
    voice.close = () => new Promise((resolve) => wss.close(resolve));
    return voice;
}

test("decodifica a nota de voz (OGG/Opus) em PCM 16 kHz mono com a duração certa", async () => {
    const pcm = await decodeOggOpus(FIXTURE);
    const seconds = pcm.length / 2 / 16000;
    assert.ok(Buffer.isBuffer(pcm));
    assert.ok(Math.abs(seconds - 5.75) < 0.1, `duração ${seconds}`);
    // a fala tem volume, sem estourar: a reamostragem tira a média da janela, não soma
    let clipped = 0;
    let sumsq = 0;
    for (let i = 0; i < pcm.length; i += 2) {
        const v = pcm.readInt16LE(i);
        if (Math.abs(v) >= 32767) clipped++;
        sumsq += v * v;
    }
    assert.equal(clipped, 0);
    assert.ok(Math.sqrt(sumsq / (pcm.length / 2)) > 1000, "PCM quase mudo");
});

test("OGG quebrado: rejeita", async () => {
    await assert.rejects(decodeOggOpus(Buffer.from("isto não é áudio")));
});

test("manda o áudio inteiro só depois do serviço abrir, e devolve os trechos somados", async () => {
    const voice = await fakeVoiceStream((socket) => {
        socket.send(JSON.stringify({ type: "TranscriptText", data: "abre o terminal" }));
        socket.send(JSON.stringify({ type: "TranscriptEndpoint" }));
        socket.send(JSON.stringify({ type: "TranscriptText", data: "do Mentor " }));
        socket.close();
    });
    const pcm = Buffer.alloc(100_000, 1);

    const text = await transcribePcm(pcm, { token: "t", url: voice.url });

    assert.equal(text, "abre o terminal do Mentor");
    assert.equal(voice.bytes, pcm.length);
    assert.equal(voice.events.at(-1), "CloseStream");
    await voice.close();
});

test("áudio longo: espera o fim da transcrição além dos 3 s do ditado ao vivo", async () => {
    const voice = await fakeVoiceStream((socket) => {
        setTimeout(() => {
            socket.send(JSON.stringify({ type: "TranscriptText", data: "trecho que demorou" }));
            socket.close();
        }, 3500);
    });

    const text = await transcribePcm(Buffer.alloc(32_000 * 60), { token: "t", url: voice.url });

    assert.equal(text, "trecho que demorou");
    await voice.close();
});

test("erro do serviço: rejeita com a causa", async () => {
    const voice = await fakeVoiceStream((socket) => socket.send(JSON.stringify({ type: "TranscriptError", description: "audio inválido" })));

    await assert.rejects(transcribePcm(Buffer.alloc(3200), { token: "t", url: voice.url }), { message: "audio inválido", code: "transcript_error" });
    await voice.close();
});

test("sem token: rejeita sem abrir conexão", async () => {
    await assert.rejects(transcribePcm(Buffer.alloc(3200), { token: null, url: "ws://127.0.0.1:1/nunca" }), { code: "no_token" });
});

test("token: o primeiro válido na ordem (sessão, default, outras contas)", () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), "tokens-"));
    const dir = (name, oauth) => {
        const d = path.join(root, name);
        fs.mkdirSync(d);
        if (oauth) fs.writeFileSync(path.join(d, ".credentials.json"), JSON.stringify({ claudeAiOauth: oauth }));
        return d;
    };
    const vencida = dir("vencida", { accessToken: "velho", expiresAt: Date.now() - 1000 });
    const semLogin = dir("sem-login", null);
    const boa = dir("boa", { accessToken: "bom", expiresAt: Date.now() + 3_600_000 });
    const outra = dir("outra", { accessToken: "outro", expiresAt: Date.now() + 3_600_000 });

    assert.equal(findAccessToken([vencida, semLogin, boa, outra]), "bom");
    assert.equal(findAccessToken([vencida, semLogin]), null);
    fs.rmSync(root, { recursive: true });
});

describeRoute();

function describeRoute() {
    async function serve(deps) {
        const app = express();
        app.post("/transcribe", ...transcribeRoute(deps));
        const server = await new Promise((resolve) => {
            const s = app.listen(0, "127.0.0.1", () => resolve(s));
        });
        const post = (body, type = "audio/ogg; codecs=opus", query = "?session=7&language=en") =>
            fetch(`http://127.0.0.1:${server.address().port}/transcribe${query}`, { method: "POST", headers: { "Content-Type": type }, body });
        return { post, close: () => new Promise((resolve) => server.close(resolve)) };
    }

    const ok = {
        tokenFor: (session) => `tok-${session}`,
        decode: async () => Buffer.alloc(32_000),
        transcribe: async (pcm, opts) => `ouvi ${pcm.length} com ${opts.token} em ${opts.language}`,
    };

    test("rota: decodifica, usa o token da sessão e devolve o texto", async () => {
        const { post, close } = await serve(ok);
        const res = await post(FIXTURE);
        assert.equal(res.status, 200);
        assert.deepEqual(await res.json(), { text: "ouvi 32000 com tok-7 em en" });
        await close();
    });

    test("rota: recusa o que não é nota de voz, áudio ilegível, longo demais e sem login", async () => {
        const cases = [
            [{}, "audio/mpeg", 415],
            [{}, "audio/ogg", 422, Buffer.alloc(0)],
            [{ decode: async () => Promise.reject(new Error("ruim")) }, "audio/ogg", 422],
            [{ decode: async () => Buffer.alloc(16_000 * 2 * 301) }, "audio/ogg", 413],
            [{ tokenFor: () => null }, "audio/ogg", 503],
            [{ transcribe: async () => Promise.reject(new Error("caiu")) }, "audio/ogg", 502],
        ];
        for (const [over, type, status, body = FIXTURE] of cases) {
            const { post, close } = await serve({ ...ok, ...over });
            const res = await post(body, type);
            assert.equal(res.status, status, `${type} ${JSON.stringify(Object.keys(over))}`);
            assert.ok((await res.json()).message);
            await close();
        }
    });
}
