// Ditado pelo reconhecimento do Claude, como na extensão do VS Code: o
// microfone é o do navegador, o áudio (PCM 16 kHz mono) vai pelo
// agent-runner (dictate.mjs) pro voice_stream do Claude e o texto parcial
// volta enquanto você fala. Mesma interface do useSpeechInput (sem pausa).
import { useCallback, useEffect, useRef, useState } from 'react';

const TARGET_RATE = 16000;
// Depois do stop, o runner espera o último trecho (até 3 s); isto é a
// rede de segurança se nem o "done" chegar.
const DONE_TIMEOUT_MS = 6000;

// Worklet inline: repassa os quadros do microfone pra thread principal.
const WORKLET = `
class Tap extends AudioWorkletProcessor {
    process(inputs) {
        const ch = inputs[0]?.[0];
        if (ch) this.port.postMessage(ch.slice(0));
        return true;
    }
}
registerProcessor('cockpit-dictation-tap', Tap);
`;

/** Float32 na taxa do AudioContext → Int16 a 16 kHz (média por janela). */
function toPcm16(samples, fromRate) {
    const ratio = fromRate / TARGET_RATE;
    const out = new Int16Array(Math.floor(samples.length / ratio));
    for (let i = 0; i < out.length; i++) {
        const start = Math.floor(i * ratio);
        const end = Math.min(samples.length, Math.floor((i + 1) * ratio));
        let sum = 0;
        for (let j = start; j < end; j++) sum += samples[j];
        const v = Math.max(-1, Math.min(1, sum / Math.max(1, end - start)));
        out[i] = v < 0 ? v * 0x8000 : v * 0x7fff;
    }
    return out.buffer;
}

export const claudeDictationSupported = typeof window !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia && window.AudioWorkletNode);

export function useClaudeDictation({ url, onFinal, onError }) {
    const [listening, setListening] = useState(false);
    const [finalizing, setFinalizing] = useState(false);
    const [transcript, setTranscript] = useState('');
    const run = useRef(null); // { ws, stream, ctx, node, doneTimer }
    const callbacks = useRef({ onFinal, onError });
    callbacks.current = { onFinal, onError };

    const release = useCallback((r) => {
        if (!r) return;
        r.node?.port && (r.node.port.onmessage = null);
        r.node?.disconnect();
        r.stream?.getTracks().forEach((t) => t.stop());
        r.ctx?.close().catch(() => {});
        r.node = r.stream = r.ctx = null;
    }, []);

    const end = useCallback(
        (r) => {
            release(r);
            window.clearTimeout(r?.doneTimer);
            if (r?.ws && r.ws.readyState <= WebSocket.OPEN) r.ws.close();
            if (run.current === r) run.current = null;
            setListening(false);
            setFinalizing(false);
        },
        [release],
    );

    const start = useCallback(async () => {
        if (!url || run.current) return;
        const r = { ws: null, stream: null, ctx: null, node: null, doneTimer: null, text: '', queue: [] };
        run.current = r;
        setTranscript('');
        setListening(true);

        const ws = new WebSocket(url);
        ws.binaryType = 'arraybuffer';
        r.ws = ws;
        ws.onopen = () => {
            r.queue.forEach((chunk) => ws.send(chunk));
            r.queue = [];
        };
        ws.onmessage = (event) => {
            let msg;
            try {
                msg = JSON.parse(event.data);
            } catch {
                return;
            }
            if (run.current !== r) return;
            if (msg.type === 'interim') {
                r.text = msg.text;
                setTranscript(msg.text);
            } else if (msg.type === 'done') {
                const text = (msg.text || r.text).trim();
                end(r);
                // "done" sem você ter parado = o serviço fechou no meio da
                // fala: não envia meia frase; devolve o que entendeu.
                if (!r.stopped) callbacks.current.onError?.('cut', 'O ditado caiu no meio.', text);
                else if (text) callbacks.current.onFinal?.(text);
            } else if (msg.type === 'error') {
                end(r);
                callbacks.current.onError?.(msg.code, msg.message, r.text.trim());
            }
        };
        ws.onclose = () => {
            if (run.current === r && !r.stopped) {
                end(r);
                callbacks.current.onError?.('closed', 'A conexão do ditado caiu.', r.text.trim());
            }
        };

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } });
            if (run.current !== r) return stream.getTracks().forEach((t) => t.stop());
            r.stream = stream;
            const ctx = new AudioContext();
            r.ctx = ctx;
            const module = URL.createObjectURL(new Blob([WORKLET], { type: 'application/javascript' }));
            await ctx.audioWorklet.addModule(module);
            URL.revokeObjectURL(module);
            if (run.current !== r) return release(r);
            const node = new AudioWorkletNode(ctx, 'cockpit-dictation-tap');
            r.node = node;
            // ~100 ms por envio, como o CLI manda.
            let pending = [];
            let size = 0;
            const flushAt = ctx.sampleRate / 10;
            node.port.onmessage = ({ data }) => {
                pending.push(data);
                size += data.length;
                if (size < flushAt) return;
                const joined = new Float32Array(size);
                let offset = 0;
                for (const part of pending) {
                    joined.set(part, offset);
                    offset += part.length;
                }
                pending = [];
                size = 0;
                const chunk = toPcm16(joined, ctx.sampleRate);
                if (ws.readyState === WebSocket.OPEN) ws.send(chunk);
                else r.queue.push(chunk);
            };
            ctx.createMediaStreamSource(stream).connect(node);
        } catch (e) {
            end(r);
            callbacks.current.onError?.(e?.name === 'NotAllowedError' ? 'not-allowed' : 'mic', e?.message ?? 'Microfone indisponível.');
        }
    }, [url, end, release]);

    // Parar = acabou de falar: o runner fecha o stream e manda o texto final.
    const stop = useCallback(() => {
        const r = run.current;
        if (!r) return;
        r.stopped = true;
        release(r);
        setListening(false);
        setFinalizing(true);
        const send = () => r.ws?.readyState === WebSocket.OPEN && r.ws.send(JSON.stringify({ type: 'stop' }));
        if (r.ws?.readyState === WebSocket.CONNECTING) r.ws.addEventListener('open', send, { once: true });
        else send();
        r.doneTimer = window.setTimeout(() => {
            if (run.current !== r) return;
            const text = r.text.trim();
            end(r);
            if (text) callbacks.current.onFinal?.(text);
        }, DONE_TIMEOUT_MS);
    }, [end, release]);

    const cancel = useCallback(() => {
        const r = run.current;
        if (!r) return;
        r.stopped = true;
        if (r.ws?.readyState === WebSocket.OPEN) r.ws.send(JSON.stringify({ type: 'cancel' }));
        end(r);
        setTranscript('');
    }, [end]);

    useEffect(() => () => run.current && end(run.current), [end]);

    return { listening, finalizing, transcript, start, stop, cancel };
}
