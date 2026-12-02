// Áudio gravado → texto pelo reconhecimento do Claude (o mesmo
// voice_stream do ditado, dictate.mjs). Usado pelo canal WhatsApp do
// assistente: a nota de voz chega como OGG/Opus, vira PCM 16 kHz mono e
// passa pelo attachDictation com um cliente falso, sem duplicar o
// protocolo.
//
// Diferenças do ditado ao vivo: o áudio vai inteiro de uma vez, mas só
// depois do serviço abrir (antes disso o "stop" fecharia vazio), e o
// prazo do final cresce com a duração (o serviço transcreve uns 4x mais
// rápido que o tempo real e fecha sozinho quando termina).
import { EventEmitter } from "node:events";
import express from "express";
import { OggOpusDecoder } from "ogg-opus-decoder";
import { attachDictation, readAccessToken, VOICE_STREAM_URL } from "./dictate.mjs";

const RATE = 16000;
const CHUNK = 32_000; // 1 s de PCM por mensagem
export const MAX_SECONDS = 300;
const MAX_BYTES = "5mb";

/** Float32 numa taxa qualquer → Int16 LE a 16 kHz (média por janela). */
function toPcm16(samples, fromRate) {
    const ratio = fromRate / RATE;
    const out = Buffer.alloc(Math.floor(samples.length / ratio) * 2);
    for (let i = 0; i < out.length / 2; i++) {
        const start = Math.floor(i * ratio);
        const end = Math.min(samples.length, Math.floor((i + 1) * ratio));
        let sum = 0;
        for (let j = start; j < end; j++) sum += samples[j];
        const v = Math.max(-1, Math.min(1, sum / Math.max(1, end - start)));
        out.writeInt16LE(Math.round(v < 0 ? v * 0x8000 : v * 0x7fff), i * 2);
    }
    return out;
}

/** OGG/Opus (nota de voz do WhatsApp) → PCM 16 kHz mono. */
export async function decodeOggOpus(buffer) {
    const decoder = new OggOpusDecoder();
    await decoder.ready;
    try {
        const { channelData, sampleRate } = await decoder.decodeFile(new Uint8Array(buffer));
        return toPcm16(channelData[0], sampleRate);
    } finally {
        decoder.free();
    }
}

/** Primeiro token válido entre as pastas de conta, na ordem dada. */
export function findAccessToken(configDirs) {
    for (const dir of configDirs) {
        const token = readAccessToken(dir);
        if (token) return token;
    }
    return null;
}

/** PCM 16 kHz mono → texto. Rejeita com `code` (no_token, transcript_error…). */
export function transcribePcm(pcm, { token, url = VOICE_STREAM_URL, language = "pt" }) {
    return new Promise((resolve, reject) => {
        const client = new EventEmitter();
        client.OPEN = 1;
        client.readyState = 1;
        client.close = () => {
            client.readyState = 3;
        };
        client.send = (data) => {
            const msg = JSON.parse(data);
            if (msg.type === "ready") {
                for (let i = 0; i < pcm.length; i += CHUNK) client.emit("message", pcm.subarray(i, i + CHUNK), true);
                client.emit("message", Buffer.from(JSON.stringify({ type: "stop" })), false);
            } else if (msg.type === "done") {
                resolve(msg.text.trim());
            } else if (msg.type === "error") {
                reject(Object.assign(new Error(msg.message), { code: msg.code }));
            }
        };
        const seconds = pcm.length / 2 / RATE;
        attachDictation(client, { token, url, language, finalizeMs: 15_000 + seconds * 500 });
    });
}

/**
 * POST /transcribe?session=&language= com o OGG no corpo → {text}.
 * `tokenFor(session)`: o token da conta da sessão (ou outra válida).
 */
export function transcribeRoute({ tokenFor, decode = decodeOggOpus, transcribe = transcribePcm }) {
    return [
        express.raw({ type: () => true, limit: MAX_BYTES }),
        async (req, res) => {
            if (!/^audio\/ogg\b/.test(req.get("content-type") ?? "")) {
                return res.status(415).json({ message: "Só nota de voz (audio/ogg)." });
            }
            if (!Buffer.isBuffer(req.body) || req.body.length === 0) {
                return res.status(422).json({ message: "Áudio vazio." });
            }

            let pcm;
            try {
                pcm = await decode(req.body);
            } catch (e) {
                return res.status(422).json({ message: e.message });
            }
            if (pcm.length / 2 / RATE > MAX_SECONDS) {
                return res.status(413).json({ message: `Áudio longo demais (até ${MAX_SECONDS / 60} min).` });
            }

            const token = tokenFor(req.query.session);
            if (!token) {
                return res.status(503).json({ message: "Sem login do Claude válido pra transcrever.", code: "no_token" });
            }

            try {
                res.json({ text: await transcribe(pcm, { token, language: req.query.language || "pt" }) });
            } catch (e) {
                res.status(502).json({ message: e.message, code: e.code });
            }
        },
    ];
}
