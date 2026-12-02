// Ditado nativo do `claude` (/voice, modo "tap" — ver AssistantWorkspace)
// no terminal escondido do assistente. Uma conexão própria no mesmo WS do
// terminal: um espaço começa a gravar, outro para; quem transcreve é o
// próprio Claude Code. Fala com 3+ palavras ele já envia; pra frases
// curtas, um Enter depois que a transcrição termina.
import { useCallback, useEffect, useRef, useState } from 'react';

const ANSI = /\x1b\[[0-9;?]*[ -/]*[@-~]|\x1b\][^\x07]*\x07|\x1b[()][0-9A-B]/g;

export function useNativeVoice(wsUrl) {
    const [listening, setListening] = useState(false);
    const [ready, setReady] = useState(false);
    const wsRef = useRef(null);
    const flushRef = useRef(null);

    useEffect(() => {
        if (!wsUrl) return undefined;
        const ws = new WebSocket(wsUrl);
        wsRef.current = ws;
        ws.onopen = () => setReady(true);
        ws.onclose = () => {
            setReady(false);
            setListening(false);
        };
        ws.onmessage = (event) => {
            const pending = flushRef.current;
            if (!pending) return;
            let msg;
            try {
                msg = JSON.parse(event.data);
            } catch {
                return;
            }
            if (typeof msg.data === 'string' && /Transcrib/i.test(msg.data.replace(ANSI, ''))) pending.arm(800);
        };
        return () => {
            ws.close();
            wsRef.current = null;
            flushRef.current?.cancel();
            flushRef.current = null;
        };
    }, [wsUrl]);

    const write = useCallback((data) => {
        const ws = wsRef.current;
        if (ws?.readyState !== WebSocket.OPEN) return false;
        ws.send(JSON.stringify({ type: 'input', data }));
        return true;
    }, []);

    const start = useCallback(() => {
        flushRef.current?.cancel();
        flushRef.current = null;
        if (write(' ')) setListening(true);
    }, [write]);

    // Enter só quando a tela parar de mostrar "Transcribing…" (ou logo, se
    // nem apareceu). Com 3+ palavras o prompt já foi e o Enter cai vazio.
    const stop = useCallback(() => {
        if (!write(' ')) return;
        setListening(false);
        let timer;
        const pending = {
            arm: (ms) => {
                window.clearTimeout(timer);
                timer = window.setTimeout(() => {
                    flushRef.current = null;
                    write('\r');
                }, ms);
            },
            cancel: () => window.clearTimeout(timer),
        };
        flushRef.current = pending;
        pending.arm(3000);
    }, [write]);

    const cancel = useCallback(() => {
        flushRef.current?.cancel();
        flushRef.current = null;
        write('\x1b');
        setListening(false);
    }, [write]);

    return { ready, listening, start, stop, cancel };
}
