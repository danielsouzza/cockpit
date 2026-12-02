/**
 * Ditado pelo reconhecimento do Claude: o dock grava o microfone no
 * navegador (PCM 16 kHz mono, s16le) e manda pra cá; daqui vai pro
 * mesmo `voice_stream` que o /voice do CLI e a extensão do VS Code usam,
 * com o login OAuth do Claude da conta. O texto parcial volta ao vivo.
 *
 * Navegador → runner: binário = áudio; {"type":"stop"} = terminei
 * (CloseStream, espera o final); {"type":"cancel"} = descarta.
 * Runner → navegador: {"type":"ready"}, {"type":"interim", text} (fixado
 * + parcial), {"type":"done", text} (texto final) e {"type":"error",
 * code, message}.
 *
 * O endpoint não é documentado (é interno do Claude Code): se mudar, o
 * dock mostra o erro e cai no reconhecimento do navegador.
 */
import fs from "node:fs";
import path from "node:path";
import WebSocket from "ws";

export const VOICE_STREAM_URL = "wss://api.anthropic.com/api/ws/speech_to_text/voice_stream";
const KEEPALIVE_MS = 8000;
// Depois do CloseStream o serviço manda o último trecho e fecha; se não
// fechar, encerra assim mesmo (o mesmo prazo da extensão).
const FINALIZE_MS = 3000;
// Margem pra não usar um token que vence no meio da fala.
const EXPIRY_MARGIN_MS = 30_000;

/** Token OAuth do Claude da conta (pasta CLAUDE_CONFIG_DIR); null se faltar ou vencer. */
export function readAccessToken(configDir) {
    try {
        const oauth = JSON.parse(fs.readFileSync(path.join(configDir, ".credentials.json"), "utf8")).claudeAiOauth;
        if (!oauth?.accessToken) return null;
        if (oauth.expiresAt && oauth.expiresAt < Date.now() + EXPIRY_MARGIN_MS) return null;
        return oauth.accessToken;
    } catch {
        return null;
    }
}

export function attachDictation(client, { token, url = VOICE_STREAM_URL, language = "pt", finalizeMs = FINALIZE_MS }) {
    const reply = (message) => {
        if (client.readyState === client.OPEN) client.send(JSON.stringify(message));
    };

    if (!token) {
        reply({ type: "error", code: "no_token", message: "Sem login do Claude válido pra transcrever (o terminal do assistente renova ao rodar)." });
        client.close();
        return;
    }

    const params = new URLSearchParams({
        encoding: "linear16",
        sample_rate: "16000",
        channels: "1",
        endpointing_ms: "300",
        utterance_end_ms: "1000",
        language,
        use_conversation_engine: "true",
    });
    const upstream = new WebSocket(`${url}?${params}`, {
        headers: { Authorization: `Bearer ${token}`, "x-app": "cli" },
    });

    let committed = "";
    let interim = "";
    let pending = []; // áudio que chegou antes do voice_stream abrir
    let keepAlive = null;
    let finalizeTimer = null;
    let finished = false;

    const text = () => [committed, interim].filter(Boolean).join(" ");

    const finish = (message) => {
        if (finished) return;
        finished = true;
        clearInterval(keepAlive);
        clearTimeout(finalizeTimer);
        if (message) reply(message);
        if (upstream.readyState === WebSocket.OPEN || upstream.readyState === WebSocket.CONNECTING) upstream.terminate();
        client.close();
    };

    upstream.on("open", () => {
        upstream.send(JSON.stringify({ type: "KeepAlive" }));
        keepAlive = setInterval(() => upstream.readyState === WebSocket.OPEN && upstream.send(JSON.stringify({ type: "KeepAlive" })), KEEPALIVE_MS);
        // Como a extensão: o que juntou vai em blocos de até 1 s (32 KB).
        let batch = [];
        let size = 0;
        for (const chunk of pending) {
            if (size > 0 && size + chunk.length > 32000) {
                upstream.send(Buffer.concat(batch));
                batch = [];
                size = 0;
            }
            batch.push(chunk);
            size += chunk.length;
        }
        if (size > 0) upstream.send(Buffer.concat(batch));
        pending = [];
        reply({ type: "ready" });
    });

    upstream.on("message", (raw) => {
        let msg;
        try {
            msg = JSON.parse(raw.toString());
        } catch {
            return;
        }
        switch (msg.type) {
            case "TranscriptInterim":
            case "TranscriptText":
                if (msg.data) {
                    interim = msg.data;
                    reply({ type: "interim", text: text() });
                }
                break;
            case "TranscriptEndpoint":
                if (interim) {
                    committed = text();
                    interim = "";
                }
                break;
            case "TranscriptError":
                finish({ type: "error", code: "transcript_error", message: msg.description ?? "Erro na transcrição." });
                break;
            case "error":
                finish({ type: "error", code: "server_error", message: msg.message ?? "Erro no serviço de voz." });
                break;
            default:
                break;
        }
    });

    upstream.on("unexpected-response", (_req, res) => {
        finish({ type: "error", code: `http_${res.statusCode}`, message: `O serviço de voz recusou a conexão (HTTP ${res.statusCode}).` });
    });

    upstream.on("error", (err) => {
        finish({ type: "error", code: "socket_error", message: `Serviço de voz: ${err.message}` });
    });

    // Cancelar já encerrou antes (finish ignora a segunda vez).
    upstream.on("close", () => finish({ type: "done", text: text() }));

    client.on("message", (data, isBinary) => {
        if (finished) return;
        if (isBinary) {
            if (upstream.readyState === WebSocket.OPEN) upstream.send(data);
            else pending.push(data);
            return;
        }
        let msg;
        try {
            msg = JSON.parse(data.toString());
        } catch {
            return;
        }
        if (msg.type === "stop") {
            if (upstream.readyState === WebSocket.OPEN) upstream.send(JSON.stringify({ type: "CloseStream" }));
            else return finish({ type: "done", text: text() });
            finalizeTimer = setTimeout(() => finish({ type: "done", text: text() }), finalizeMs);
        } else if (msg.type === "cancel") {
            finish(null);
        }
    });

    client.on("close", () => finish(null));
}
